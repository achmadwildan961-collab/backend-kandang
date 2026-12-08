# ESP32 local AUTO + remote lighting handoff

8 Desember 2026. **No firmware changed or uploaded. No relay/broker live acceptance performed.**
This document distinguishes existing exact staging wire from a proposed local-AUTO extension. The extension is
**FIRMWARE_DECISION_REQUIRED**, then **FIRMWARE_SYNC_REQUIRED** after review. It is not an accepted live contract.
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

## Required local-AUTO extension: exact proposed delta, NOT implemented

Current V2 `backend_light` auto sends backend decisions; its fail-safe is not the working local AUTO.
Do not silently change its meaning. Use an explicitly negotiated new contract marker, proposed
`poultriq_local_lighting_v1`, retaining existing signed topic namespace/outbox/identity. Validators must dispatch
by marker without weakening V1/V2/V2.1. No device currently advertises this marker; no acceptance flag is added here.

Proposed **mode-only** JSON (same actuator/set topic, non-retained) has exactly these fields:

```json
{"schema_version":1,"contract":"poultriq_local_lighting_v1","kind":"lighting_mode","coop_id":1,"device_identifier":"ESP32_DEVICE_A","request_id":"00000000-0000-4000-8000-000000000020","boot_id":"00000000-0000-4000-8000-000000000011","lighting_revision":2,"mode":"manual","generated_at":"2026-12-08T10:00:00Z","expires_at":"2026-12-08T10:00:30Z"}
```

Proposed ON/OFF JSON uses same envelope, kind=`lighting_command`, mode=`manual`, adds actuator=`light` and
desired_state JSON boolean. Mode schema forbids desired_state; command schema requires it. Both forbid all other fields.
coop_id/revision positive 32-bit integer; IDs UUID; registered identifier `[A-Za-z0-9_-]{1,100}`; mode auto/manual;
TTL 1..30 seconds. revision is a **lighting-only CAS domain**, never the thermal/gas config revision. Backend must map
the existing REST expected version to that approved domain in a separately versioned REST revision, not reinterpret it now.

Proposed ACK envelope: schema_version=1, contract marker above, kind=lighting_ack, coop_id, device_identifier,
message_id UUID, request_id UUID, boot_id UUID, sequence positive 32-bit integer, lighting_revision, sent_at,
expires_at (original command expiry), status accepted/applied/rejected, reason null or same rejection enum above,
mode auto/manual, gpio_state bool/null. GPIO-only applied requires a verified physical driver; it still does not prove lamp current.
Proposed report on actuator/status: same identity/time/sequence/revision envelope, kind=lighting_report, mode auto/manual,
authority local_auto/remote_manual, last_request_id UUID/null, override_expires_at UTC/null, feedback_kind=gpio,
gpio_state bool/null, physical_verified=false. No thermal fields. Firmware/REST validators/schema fixtures for this proposed
marker remain work for the coordinated firmware acceptance phase; existing schemas will reject it today.

## Proposed state machine for acceptance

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
new version/authority/fault behavior; implement backend validator/outbox dispatch/capability binding for that version;
prove TLS/ACL/HMAC/enrollment, isolated integration, no-load GPIO then load acceptance. Current loopback transport and
physical gates must remain intact until a separate reviewed activation change. Do not flip flags or transplant full demo config.
