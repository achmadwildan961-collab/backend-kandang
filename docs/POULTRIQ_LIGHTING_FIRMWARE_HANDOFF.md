# ESP32 local AUTO + remote lighting handoff

8 Desember 2026. **No firmware changed or uploaded. No relay/broker live acceptance performed.**
The local-AUTO extension below now has implemented Laravel validators, transactional outbox dispatch,
session-bound ACK/report ingestion and REST projection. Classification: **FIRMWARE_SYNC_REQUIRED**.
Physical activation and unresolved sensor/clock fault behavior remain **FIRMWARE_DECISION_REQUIRED**.
This is an implementation contract, not hardware acceptance or permission to enable relays.
Do not replace the owner's working local AUTO source with old GitHub firmware.

## Preserve the working installation

Indoor ESP32: heater GPIO25, cooling GPIO26, exhaust GPIO27, lighting GPIO32. ACTIVE-HIGH is owner-reported.
Keep heater ON <28.5 C / OFF >=29.5 C, cooling ON >=30.5 C / OFF <=29.5 C, light ON <50 lux / OFF >150 lux /
hold in-between. Heater and light may coexist as reported by the owner. Do not import backend bench power limits
or old demo thermal settings. Keep physical exhaust AUTO disabled; MQ135 is ADC, never measured NH3 ppm.
Keep NodeMCU AHT20/BH1750/LCD, registered identities and V1 telemetry intact.

## Exact existing staging transport (implemented, locked)

Let `P=smart-kandang/coops/{registered_coop_id}/devices/{registered_ESP32_identifier}`.
Do not provision an identifier from a board label or copy the example ID to another device.

| Purpose | Logical topic | Actual signed wire topic | Retain policy |
|---|---|---|---|
| Light command down | P/integration/v2/actuator/set | P/integration/v2/signed/actuator/set | false |
| Command ACK up | P/integration/v2/actuator/ack | P/integration/v2/signed/actuator/ack | false |
| GPIO report up | P/integration/v2/actuator/status | P/integration/v2/signed/actuator/status | false |
| Configuration down | P/integration/v2/config/threshold | P/integration/v2/signed/config/threshold | true |
| Configuration ACK up | P/integration/v2/ack | P/integration/v2/signed/ack | false |
| Session hello up / ready down | P/integration/v2/session/hello or session/ready | P/integration/v2/signed/session/hello or session/ready | false |

QoS1. Signed payload = 64 lowercase hex MAC characters + one LF byte + original strict JSON bytes; max 2048 bytes.
HMAC-SHA256 key is the provisioned **64 ASCII hex characters**, not hex-decoded, unique per device. MAC input exactly:
`poultriq-e1\n{up|down}\n{logical_topic}\n{retention_policy}\n{raw_json}`. Retention policy is `1` only config, `0` otherwise.
No trailing newline is appended unless part of signed JSON bytes. Constant-time MAC verification before parse/identity.
Binding includes coop/device/type/direction/topic/payload; broker topic alone is not authentication. TLS with CA/hostname
verification and per-device ACL/credentials need separate acceptance; HMAC does not encrypt. Never put keys in this doc.

Existing schemas are normative (additionalProperties=false):
- `contracts/firmware/v2/schemas/light-command.json` and fixture `v2/fixtures/light-command.json`.
- `contracts/firmware/v2_1/schemas/actuator-ack.json` and fixture `v2_1/fixtures/actuator-ack.json`.
- `contracts/firmware/v2/schemas/report.json`, configuration and ACK schemas.
- `contracts/firmware/v2_1/schemas/session-hello.json` and `session-ready.json`.

Exact command example (illustrative historical timestamps; not replayable now):

```json
{"schema_version":2,"contract":"phase8_4_demo_v2","coop_id":1,"device_identifier":"ESP32_DEVICE_A","kind":"command","request_id":"00000000-0000-4000-8000-000000000005","boot_id":"00000000-0000-4000-8000-000000000011","config_version":1,"actuator":"light","mode":"manual","desired_state":true,"retained":false,"generated_at":"2026-12-08T10:00:00Z","expires_at":"2026-12-08T10:00:30Z"}
```

Exact command ACK example (existing disabled driver must reject, not pretend ON):

```json
{"schema_version":2,"contract":"phase8_4_demo_v2_1","kind":"command_ack","coop_id":1,"device_identifier":"ESP32_DEVICE_A","message_id":"00000000-0000-4000-8000-000000000012","boot_id":"00000000-0000-4000-8000-000000000011","sequence":13,"sent_at":"2026-12-08T10:00:01Z","expires_at":"2026-12-08T10:00:30Z","config_version":1,"request_id":"00000000-0000-4000-8000-000000000005","actuator":"light","status":"rejected","reason":"physical_outputs_disabled","gpio_state":null}
```

ACK status enum accepted/applied/rejected, reason null/physical_outputs_disabled/invalid/expired/unauthorized/
mode_mismatch/version_mismatch/replay, gpio_state bool/null. **Backend currently rejects applied ACK and signed
physical bool reports**, despite broad schema types. ACK accepted only proves authentication/acceptance, not output.
Configuration ACK has its own message ID/hash/version and cannot acknowledge a light command.

GPIO report envelope: schema_version=2, contract=phase8_4_demo_v2, kind=report, coop_id/device_identifier,
message_id UUID, boot_id UUID, sequence integer, sent_at UTC seconds, config_version integer, feedback_kind=gpio,
states exactly `{heater:null|bool,light:null|bool,cooling_fan:null|bool,exhaust_fan:null|bool}`. Current unsigned fake
tests permit values; signed physical path remains locked. Do not publish guessed values for other relays.

## TTL, session and replay rules to retain

Use synchronized UTC seconds (`YYYY-MM-DDTHH:mm:ssZ`), never uptime as epoch. Commands require non-future
generated_at, expiry > now and duration 1..30 seconds, current enrolled boot and applied config version. Retained
commands/ACK/reports are rejected. Without trusted clock/session, accept no remote write; local AUTO keeps its existing
authority. Persist latest accepted config/replay watermarks as appropriate; do not persist a live manual override across reboot.
UUID identity + payload hash prevent duplicate execution/collision; duplicate same bytes can re-ACK without extending TTL.
Per-boot feedback sequence is strictly increasing; new boot invalidates old commands/reports and requires hello/ready/config ACK.
Current V2 commands have UUID/time/version (no invented sequence field); ACK/report sequence is separate. Preserve strict schemas.

## Implemented local-AUTO protocol: poultriq_local_lighting_v1

Current V2 `backend_light` auto sends backend decisions; its fail-safe is not the working local AUTO.
Do not silently change its meaning. Use the explicitly versioned contract marker
`poultriq_local_lighting_v1`, retaining existing signed topic namespace/outbox/identity. Validators must dispatch
by marker without weakening V1/V2/V2.1. This backend implementation does not prove any installed ESP32 supports it.
Normative schemas/fixtures: `contracts/firmware/local_lighting_v1/{schemas,fixtures}/lighting_{mode,command,ack,report}.json`.
All fields listed by the schemas are required; unknown fields and duplicate JSON keys are rejected. No nested objects.
This new report includes mandatory `expires_at` to make report freshness explicit. Old schemas are unchanged.

**Mode-only** JSON (same actuator/set topic, non-retained) has exactly these fields:

```json
{"schema_version":1,"contract":"poultriq_local_lighting_v1","kind":"lighting_mode","coop_id":1,"device_identifier":"ESP32_DEVICE_A","request_id":"00000000-0000-4000-8000-000000000020","boot_id":"00000000-0000-4000-8000-000000000011","lighting_revision":2,"mode":"manual","generated_at":"2026-12-08T10:00:00Z","expires_at":"2026-12-08T10:00:30Z"}
```

ON/OFF JSON uses same envelope, kind=`lighting_command`, mode=`manual`, adds actuator=`light` and
desired_state JSON boolean. Mode schema forbids desired_state; command schema requires it. Both forbid all other fields.
coop_id/revision positive 32-bit integer; IDs UUID; registered identifier `[A-Za-z0-9_-]{1,100}`; mode auto/manual;
TTL 1..30 seconds. Revision is a **lighting-only CAS domain**, never the thermal/gas config revision.
REST selects it with `protocol` and explicit `expected_lighting_revision` / `lighting_revision` fields;
`expected_config_version` and `config_version` keep their old V2 meaning and are rejected for local-protocol writes.

ACK envelope: schema_version=1, contract marker above, kind=lighting_ack, coop_id, device_identifier,
message_id UUID, request_id UUID, boot_id UUID, sequence positive 32-bit integer, lighting_revision, sent_at,
expires_at (original command expiry), status accepted/applied/rejected, reason null or same rejection enum above,
mode auto/manual, gpio_state bool/null. GPIO-only applied requires a verified physical driver; it still does not prove lamp current.
Report on actuator/status: same identity/time/sequence/revision envelope including expires_at, kind=lighting_report, mode auto/manual,
authority local_auto/remote_manual, last_request_id UUID/null, override_expires_at UTC/null, feedback_kind=gpio,
gpio_state bool/null, physical_verified=false. No thermal fields. The signed backend accepts null GPIO and accepted/rejected
ACK only until physical acceptance exists. Unit simulators can exercise boolean reports; that is not hardware evidence.

## Required ESP32 state machine (backend coordination implemented; firmware work remains)

| State/event | Required behavior |
|---|---|
| Boot/no trusted backend session | Existing local AUTO remains authoritative. No stored manual override replay. |
| Valid mode MANUAL lease accepted | Temporarily suspend local lighting decisions only; keep current light output until valid ON/OFF. Do not alter heater/cooling/exhaust. |
| Valid ON/OFF under matching manual revision/boot | Set only GPIO32; manual output wins over local lux AUTO for bounded lease. Report ACK then actual GPIO readback. |
| Duplicate | Re-ACK same result, no extra toggle and no lease extension. |
| Mode AUTO accepted | Cancel manual override; resume existing local lux hysteresis with last real light state. ACK mode independently of output. |
| Manual TTL expires | Cancel override automatically; resume local AUTO if lux/freshness valid. If lux invalid, use existing approved local sensor-fault policy, not invented ON/OFF. |
| MQTT disconnect | Never wait indefinitely for backend; run existing local safety tasks, retain override only until its original deadline, then local AUTO as above. No renew on reconnect. |
| Reboot/expired enrollment/clock invalid | Invalidate remote authority; local AUTO and existing fault policy remain. Reject old boot/revision. |

Manual command expiry must never exceed the manual mode lease. Explicit renewable leases must be approved; no hidden
timer in Flutter extends authority. Local lux must arrive with trustworthy freshness; serial values alone are insufficient.
**The working firmware's invalid-lux policy and clock-loss policy need confirmation before approving this state machine.**

## Regression and activation checklist for the firmware team

Test ON/OFF, manual priority at lux 0/80/200, hysteresis boundaries exactly 50/150, mode AUTO, lease expiry,
invalid/stale lux, MQTT disconnect/reconnect, reboot, invalid clock, duplicate/collision, old boot/revision/sequence,
tampered MAC/wrong direction/topic/coop/device/retain, ACK lost/delayed and no replay after reconnect.
Verify five DHT/V1 batches, BH1750/AHT20/LCD, heater/cooling thresholds/interlock, heater+light coexistence and exhaust
AUTO disabled remain unchanged. GPIO32 readback is output-register evidence only; independent lamp sensing is separate.

Before real activation: review the actual working firmware source and board wiring/polarity/boot safety; approve the
new version/authority/fault behavior; implement the compatible ESP32 driver and a reviewed physical acceptance policy/transport;
prove TLS/ACL/HMAC/enrollment, isolated integration, no-load GPIO then load acceptance. Current loopback transport and
physical gates must remain intact until a separate reviewed activation change. Do not flip flags or transplant full demo config.

## Exact local lighting examples

These use illustrative registered identity and historical timestamps. Substitute the actual enrolled identity/boot,
fresh UTC time, unique UUIDs and current revision; never replay these examples against a device.

MANUAL ON after mode revision 2 was accepted (command expires no later than the mode lease):

```json
{"schema_version":1,"contract":"poultriq_local_lighting_v1","kind":"lighting_command","coop_id":1,"device_identifier":"ESP32_DEVICE_A","request_id":"00000000-0000-4000-8000-000000000021","boot_id":"00000000-0000-4000-8000-000000000011","lighting_revision":2,"mode":"manual","actuator":"light","desired_state":true,"generated_at":"2026-12-08T10:00:01Z","expires_at":"2026-12-08T10:00:30Z"}
```

MANUAL OFF, a new intent at the same revision, superseding ON without changing the lease:

```json
{"schema_version":1,"contract":"poultriq_local_lighting_v1","kind":"lighting_command","coop_id":1,"device_identifier":"ESP32_DEVICE_A","request_id":"00000000-0000-4000-8000-000000000023","boot_id":"00000000-0000-4000-8000-000000000011","lighting_revision":2,"mode":"manual","actuator":"light","desired_state":false,"generated_at":"2026-12-08T10:00:02Z","expires_at":"2026-12-08T10:00:30Z"}
```

Accepted OFF ACK; acceptance is not GPIO evidence:

```json
{"schema_version":1,"contract":"poultriq_local_lighting_v1","kind":"lighting_ack","coop_id":1,"device_identifier":"ESP32_DEVICE_A","message_id":"00000000-0000-4000-8000-000000000024","request_id":"00000000-0000-4000-8000-000000000023","boot_id":"00000000-0000-4000-8000-000000000011","sequence":5,"lighting_revision":2,"sent_at":"2026-12-08T10:00:03Z","expires_at":"2026-12-08T10:00:30Z","status":"accepted","reason":null,"mode":"manual","gpio_state":null}
```

Current signed-staging report (no physical GPIO claim):

```json
{"schema_version":1,"contract":"poultriq_local_lighting_v1","kind":"lighting_report","coop_id":1,"device_identifier":"ESP32_DEVICE_A","message_id":"00000000-0000-4000-8000-000000000025","boot_id":"00000000-0000-4000-8000-000000000011","sequence":6,"lighting_revision":2,"sent_at":"2026-12-08T10:00:04Z","expires_at":"2026-12-08T10:00:30Z","mode":"manual","authority":"remote_manual","last_request_id":"00000000-0000-4000-8000-000000000023","override_expires_at":"2026-12-08T10:00:30Z","feedback_kind":"gpio","gpio_state":null,"physical_verified":false}
```

After future physical acceptance only, actual GPIO readback may replace null with false/true. No inference from an ACK.
An `applied` ACK requires boolean gpio_state (matching desired_state for a command); it never writes the report store.
It is currently rejected on the signed path, as are boolean GPIO reports. `physical_verified` can never be true.

RETURN TO AUTO increments the lighting revision, invalidates pending older manual commands and requests local control:

```json
{"schema_version":1,"contract":"poultriq_local_lighting_v1","kind":"lighting_mode","coop_id":1,"device_identifier":"ESP32_DEVICE_A","request_id":"00000000-0000-4000-8000-000000000026","boot_id":"00000000-0000-4000-8000-000000000011","lighting_revision":3,"mode":"auto","generated_at":"2026-12-08T10:00:05Z","expires_at":"2026-12-08T10:00:30Z"}
```

AUTO report after acceptance (or expiry fallback, using the last accepted revision and last request):

```json
{"schema_version":1,"contract":"poultriq_local_lighting_v1","kind":"lighting_report","coop_id":1,"device_identifier":"ESP32_DEVICE_A","message_id":"00000000-0000-4000-8000-000000000027","boot_id":"00000000-0000-4000-8000-000000000011","sequence":8,"lighting_revision":3,"sent_at":"2026-12-08T10:00:07Z","expires_at":"2026-12-08T10:00:30Z","mode":"auto","authority":"local_auto","last_request_id":"00000000-0000-4000-8000-000000000026","override_expires_at":null,"feedback_kind":"gpio","gpio_state":null,"physical_verified":false}
```

REJECTED COMMAND before expiry:

```json
{"schema_version":1,"contract":"poultriq_local_lighting_v1","kind":"lighting_ack","coop_id":1,"device_identifier":"ESP32_DEVICE_A","message_id":"00000000-0000-4000-8000-000000000028","request_id":"00000000-0000-4000-8000-000000000023","boot_id":"00000000-0000-4000-8000-000000000011","sequence":7,"lighting_revision":2,"sent_at":"2026-12-08T10:00:04Z","expires_at":"2026-12-08T10:00:30Z","status":"rejected","reason":"physical_outputs_disabled","mode":"manual","gpio_state":null}
```

EXPIRED COMMAND example: receiving the OFF JSON above at `2026-12-08T10:00:30Z` or later must not change GPIO.
Do not extend its expires_at to make a late ACK valid. Backend derives status `expired` without feedback and rejects
expired ACKs. Firmware logs reason `expired` locally and sends a fresh AUTO report when the mode lease ends.
The ACK reason enum also includes `invalid`, `unauthorized`, `mode_mismatch`, `version_mismatch`, `replay`.
For unauthenticated/tampered frames discard without ACK. Expired frames cannot provide valid live ACK evidence.

## Session, CAS, lease and retry details

- Reuse the existing strict V2.1 hello/ready schemas and signed handshake, not a new MQTT client or credentials.
  Hello/ready carry schema_version=2 and contract=phase8_4_demo_v2_1; all lighting messages use schema_version=1
  and the new marker. Ready has 120-second enrollment. Renew with a fresh hello UUID/time/sequence before expiry;
  the hello sequence and all local/legacy feedback sequences share one monotonically increasing per-boot counter.
  Backend requires a current nonexpired V2.1 enrolled boot, legacy online telemetry, and a fresh local report.
- Start a newly provisioned device at lighting_revision=1, AUTO, last_request_id=null. Send a signed AUTO report
  after ready. The backend does not send demo config. Persist the last lighting revision separately from thermal NVS.
  Do not persist a MANUAL lease across reboot. New boot UUID requires a new handshake and AUTO report.
- Each new REST mode intent performs CAS and increments server lighting_revision by one, even if mode is unchanged.
  Firmware accepts a mode revision strictly greater than its stored revision (gaps allowed after dropped requests);
  same UUID+identical payload is a duplicate, not a renewal. Conflicting bytes/old revisions are rejected.
  An ON/OFF command must match the accepted MANUAL revision exactly; it never increments that revision.
- Mode `expires_at` is the MANUAL authority deadline, capped by 30 seconds, enrollment and approval expiry.
  ON/OFF expires_at is its acceptance deadline, capped by the same mode lease; a shorter command TTL does not
  renew or lengthen authority. Once accepted, its output is held only until the MANUAL lease or a newer valid intent.
  After the command acceptance window, do not cite that expired command as a current manual GPIO report: cite the
  active mode request instead. Physical status remains separate from historic command acceptance.
- Mode accepted/applied ACK is required before backend stages ON/OFF. Firmware sends ACK before a MANUAL report.
  Firmware must reject or simulate writes with outputs disabled; never report fake applied state. Backend accepts
  physical bool/applied only in the in-memory test simulator; signed staging rejects it.
- Manual reports must have exact mode override_expires_at, report expires_at <= lease, and reference a published
  current-boot mode or latest nonexpired command. AUTO reports have override_expires_at=null. Fresh report/ACK
  TTL is 1..30 seconds, sent_at <= server now < expires_at. ACK expiry must exactly equal original request expiry.
- Feedback UUID/hash duplicates return duplicate without refreshing liveness or extending deadlines. Collisions,
  stale timestamps, decreasing/reused sequence, retired boot, wrong topic/device/coop/revision are rejected.
  ACK cannot regress from applied/rejected to accepted. A superseded request cannot acknowledge a newer intent.
- If mode delivery is lost, server CAS may be ahead of the device. Only a fresh AUTO report with a lower revision
  is allowed for diagnostics when no acknowledged manual lease is active and it does not regress the last report
  on that boot. It cannot claim applied mode/GPIO or authorize manual commands. A new CAS mode request catches up
  with a higher revision; no replay or automatic lease renewal. Above-current revisions and old manual ACKs reject.
- Reboot invalidates all queued/published/acknowledged old-boot local requests. Server revision remains monotonic;
  first new-boot report must be AUTO with last_request_id=null. Retired-boot messages never revive a lease.
- Transactional v2_deliveries is reused with lighting-mode / lighting-command kinds, config_version=NULL and
  immutable payload/hash. Existing worker, transport claim token, max three attempts and five-second failure retry
  apply. After successful broker publish, transient commands are not automatically resent while awaiting ACK;
  expiry is visible in REST and the existing sweeper. PUBACK is never device ACK or physical success.
- New intents are limited to one per device per second. Retries with identical REST UUID, actor, scope, TTL and
  content return original history even after expiry; no new delivery/lease. Refresh before issuing another intent.

## Deployment and activation boundary

`config/local_lighting.php` defaults enabled=false with no devices. A separately reviewed isolated setup must
provide registered identifier, coop_id, exact contract marker, reviewed firmware_sha256, review_reference and UTC
expires_at, consistently for HTTP and worker processes. This is an operator attestation, not remote binary attestation.
Actual protocol participation is evidenced by an authenticated local lighting report on the current boot.
The existing signed staging profile, HMAC keys, ACL digest and loopback/isolated DB checks are still mandatory.
No new env variables or network settings are introduced. No production transport is added.

Once an identifier is reserved or has local state, legacy demo configuration and backend-generated lighting are
blocked even if local approval expires. Never remove that reservation to bypass a failed local-protocol handshake.
Schema migration adds only local_lighting_states, local_lighting_acks and nullable v2_deliveries.requested_ttl_seconds;
it does not backfill/reinterpret old configuration. Run migration only under a separately approved deployment process.

Physical capability and local_auto_resume_supported remain false. `Policy::physical()` is an explicit deny seam;
no request/config flag can change it. Future activation must implement a reviewed acceptance provider bound to
registered identity, firmware build/capability, session, wiring and approved transport. That production adapter and
physical acceptance provider are deliberately not implemented or enabled here. Fallback fault policy, real GPIO,
TLS/ACL/broker delivery, installation, no-load/load testing and independent lamp feedback remain unverified.
