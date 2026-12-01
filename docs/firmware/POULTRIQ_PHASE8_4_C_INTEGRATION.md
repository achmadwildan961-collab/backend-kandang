# Phase 8.4 C — Laravel V2 integration / Flutter handoff

Status 2026-12-01: implemented and tested with disposable SQLite, fake MQTT/push and
the existing B native runner. This is a **no-animals demo profile**, not hardware acceptance.
The A wire contract and B firmware sources are unchanged.

## Classification and audit

| Item | Before C | After C | Classification |
|---|---|---|---|
| Configuration | V2 JSON fixture/pure validator | Explicit V2 REST save, independent DB version/CAS, immutable transactional outbox | FIRMWARE_SYNC_REQUIRED |
| ACK/report | Offline shape validator + B generator | Scoped authenticated boundary, persistent boot/sequence/UUID/hash checks | FIRMWARE_SYNC_REQUIRED |
| Light | Offline manual/auto demand | Test-only non-retained expiring command, active Admin check, auto BH1750 | FIRMWARE_SYNC_REQUIRED |
| LCD | B display parser | Test-only V2 publisher with five-sensor mean and verified outdoor source | FIRMWARE_SYNC_REQUIRED |
| Telemetry | V1 envelope, dedup and ingestion | Same wire; opt-in V2 alerts consume existing aggregates | NO_FIRMWARE_CHANGE |
| Session/light ACK | No V2 session enrollment or light ACK schema | Remain unresolved; no invented wire fields | FIRMWARE_DECISION_REQUIRED |

CURRENT: A/B provide validator/runtime; legacy integration and push remain gated.
TARGET: versioned config + safe delivery + verified feedback + abnormal transitions.
GAP resolved: new V2 persistence, APIs, fake dispatcher, feedback, alerts and UI metadata.
RISK: old fan-role ambiguity, stale samples, competing thermal authority, publish mistaken for ON.
DEPENDENCY: authenticated device enrollment, live ACL/TLS, command ACK and hardware acceptance.
MIGRATION: six new `v2_*` tables; no old column rename, backfill or unit conversion.

## HTTP contract

All routes use `/api/v1/coops/{coop}/integration/v2/` with existing Sanctum and active-user middleware.
`view` policy permits active Admin/assigned users; writes require active Admin and coop authorization.
An inactive/revoked command author is rechecked immediately before publish.

| Method / suffix | Behavior |
|---|---|
| GET `configuration` | Per-indoor-device V2 snapshot or null; demo/live capability flags |
| PUT `configuration` | `device_identifier`, `expected_config_version` (0 initially), `ttl_seconds` 1..3600, complete `settings` object from V2 schema |
| POST `light/commands` | `device_identifier`, UUID `request_id`, `config_version`, JSON boolean `desired_state`, `ttl_seconds` 1..30 |
| GET `monitoring` | Four canonical actuators per ESP32, edge authority, requested/acknowledged/GPIO-reported separately, unknown/offline/stale |
| GET `deliveries` | Paginated 50, stored status plus effective `expired`, snapshot, version and publish/ACK/apply timestamps |
| GET `notifications` | Current user's paginated V2 abnormal/recovery notifications, including SystemEvent metadata |

No defaults are copied from V1 settings. Client must explicitly submit all settings in
`contracts/firmware/v2/fixtures/config.json` (replace only desired settings, not wire envelope).
Server generates UUID/time/hash/version. PUT returns `{data:{configuration,delivery_id,physical_commands_enabled:false}}`.
Version conflict returns 409; invalid contract 422; unauthorized 401/403; foreign device 404.
Manual light returns 409 by default, 202 only in test simulation; unknown fields (including
`retained`/`actuator`) and non-boolean desired values are rejected. Max one **new** request per
second per device (429), matching B's whole-second replay watermark. Duplicate UUID with same
intent returns original history, never renews TTL; changed intent is rejected. Light requires
current manual config **applied on the current boot** and recent valid feedback.

`requested` is a current non-expired light request, never a relay report. Backend does not send
heater/cooling/exhaust commands. `acknowledged=null` and `acknowledgement_status=unsupported_by_v2_wire`
are intentional: V2 ACK is configuration-only. `gpio_reported=null` means unknown, not OFF.
Even boolean GPIO reports always carry `physical_verified=false`. Conflicting heater=true and
cooling_fan=true reports are rejected. Thermal/exhaust authority remains ESP32 edge.

## MQTT and lifecycle

Exact prefix: `smart-kandang/coops/{coop_id}/devices/{device_identifier}/integration/v2/`.

| Suffix | Wire schema / retention |
|---|---|
| `config/threshold` | `config.json`, retained true; current, hash-validated, TTL <=3600 |
| `actuator/set` | `light-command.json`, retained false, TTL <=30, light only |
| `ack` | `ack.json`, inbound non-retained configuration ACK |
| `actuator/status` | `report.json`, inbound non-retained GPIO feedback |
| `display` | `display.json`, outbound non-retained TTL <=30; **no wire message_id** |

Example before: V1 `.../telemetry` `{message_id,sent_at,readings}`.
After: identical V1 envelope; V2 uses its separate namespace and exact A fixtures. Display's
outbox UUID is transport-local, never added to strict display JSON. Config embeds its canonical
SHA256 excluding payload_hash; outbox additionally hashes the entire immutable payload.

Save locks coop/device, CAS increments independent version, supersedes queued older config/light,
and inserts outbox in one transaction. Job dispatch is after the outer commit; dispatcher refuses
to publish while a transaction is open. Rollback leaves no snapshot/outbox/publish. Bounded sweep
claims leases, retries immutable snapshots (3 attempts, 5-second failure retry / 30-second ACK
wait), recovers expired leases, rejects expired/superseded/corrupted rows and never drains blocked
drafts after gate changes. Broker publish only yields `published`, not `applied`.

`Feedback::openSession` / `ingest` are internal methods, with no public HTTP or wildcard MQTT
ingress. An authenticated `StagingIdentity` is accepted only through existing isolated virtual
staging safeguards; otherwise a unit-test-only device context is required. Both identity and DB
scope are rechecked under lock. Merely opening a session does not update heartbeat/online state.
ACK/report require a current boot, increasing shared sequence and nondecreasing sample time,
fresh UTC timestamp (<30s), exact topic/device/coop, matching current config and delivery.
Duplicate semantic UUID/hash is harmless and cannot refresh heartbeat. Retired boots, collisions,
retained feedback, stale/future messages and ACK regressions are rejected. A new boot can resend
only the current unexpired config; it invalidates reports and never replays light commands.

Auto light uses verified Outdoor BH1750: below min_lux ON, above max_lux OFF, inclusive middle
holds only a valid same-boot/config auto request. Source stale/missing means no new command;
its TTL never exceeds remaining source freshness. Auto renews at most every 10s. Manual has
priority through config mode and expiring request. No conversion from legacy light ADC.
Display uses complete coherent five-sensor ESP32 batches and registered AHT20 outdoor values;
missing/stale inputs produce null (B renders `--`), never a last-known value as fresh.

## Safe defaults and operation

`config/integration_v2.php`: `simulation=false`, `notifications_enabled=false`.
Even setting simulation=true cannot activate live MQTT: `Boundary::canPublish` requires
running unit tests, SQLite `:memory:`, and the final `FakeMqttTransport` class. Existing production
MqttTransport and PushProvider bindings remain disabled. No staging/production broker was used.
`integration:v2-sweep` is scheduled every 10 seconds with overlap protection. With default gates
it returns without querying V2 tables. An enabled notification sweep uses registered coops having
an explicit V2 configuration. Valid V1 telemetry also triggers the opt-in evaluation in its
existing transaction. Queue/scheduler service startup and database migration deployment are not
performed by this task. A separate live adapter/enrollment acceptance is still required.

## Notifications

Events use `phase8_4_v2_abnormal` / `phase8_4_v2_recovery`, persisted via existing EventRecorder,
Notification and PushQueue. Per-coop/device/signal state is transactional and deduplicated.
Existing user notification preferences are honored, including the existing push_notifications
preference which currently also gates Notification row creation. Existing legacy alerts remain
separate and unchanged; Flutter's V2 history endpoint filters only the V2 event family.

- Temperature warning <=26.5 or >=29.5 requires 30s of coherent fresh distinct batches.
- Critical <=25 or >=31 requires **two distinct coherent batches at least 1s apart**; one glitch is insufficient.
- Humidity warning <45 or >70 requires 30s and independently verified five-DHT humidity.
- Explicit test-only `Alerts::simulatedGas` accepts labeled simulated_nh3_ppm/ppm: >=10 warning,
  >=15 critical. No HTTP injection route. Real MQ135 remains diagnostic ADC and cannot reach this path.
- Offline, missing/stale/invalid telemetry (both boards), failed/expired current configuration,
  ACK timeout, unknown actuator states produce separate device signals.
- Demo recovery choices: temperature 27..29 C, RH 47..68%, simulated gas <=8 ppm, sustained 30s.
  Device faults recover on a valid observation. Warning recurrence cooldown 60s; critical escalation
  bypasses cooldown. These recovery choices are engineering demo parameters, not husbandry limits.
- Re-reading one sample cannot advance timers. Missing/invalid/out-of-order data never recover
  an active environmental alarm; gaps >30s restart the candidate timer. Source metadata explicitly
  separates `measurement_origin=sensor` from `simulation`; simulated messages include `[SIMULASI]`.
- Push uses existing token/provider abstraction. Tests prove blocked default and fake provider
  acceptance only; no claim of mobile delivery or app-background notification success.

## Remaining acceptance / Phase D preparation

Wire-compatible A/B sources were preserved. No legacy fan number is auto-mapped to cooling/exhaust.
Before live: approve V2 session enrollment and exact ACL/TLS, retained config authority, command
ACK extension, authenticated board clocks, firmware final ESP32/default compile evidence,
MQ135 calibration if real ppm desired, GPIO/wiring/polarity/minimum runtime/interlocks and
independent physical feedback. Relay hardware stays disabled in B.

Flutter D can consume the above additive routes, include expected_config_version on saves,
handle 409/422/429, show four states without conflating unknown with OFF, hide live controls while
capability=false, and label simulated events/gas. Keep V1 settings/chart/history/CSV untouched.
Do not claim delivery on HP from provider_accepted. Flutter implementation is outside this phase.
