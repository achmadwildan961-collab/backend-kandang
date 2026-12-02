# Firmware changelog

## Phase E signed staging transport, 2 December 2026

FIRMWARE_SYNC_REQUIRED: raw V2/V2.1 staging topic `P/integration/v2/S` gains an opt-in
transport at `P/integration/v2/signed/S`, with `HMAC-SHA256 + LF + original JSON` framing.
NO_FIRMWARE_CHANGE to existing V1/V2/V2.1 JSON/schema/fixtures/locks. See
[exact signed protocol](../../docs/firmware/POULTRIQ_PHASE_E_SIGNED_TRANSPORT.md) and
[VM handoff](../../docs/POULTRIQ_PHASE_E_VM_HANDOFF.md). Identity requires a separately
provisioned per-device key; unsigned/bad-MAC input fails closed in signed builds.
Flags default OFF, keys empty, physical driver unchanged and locked OFF. Backend permits
only isolated loopback staging, not VM/LAN. Broker/hardware acceptance remains pending.

## Phase 8.4 V2.1 ChangeSet 1, 2 December 2026

See [implementation and limits](../../docs/firmware/POULTRIQ_V2_1_CHANGESET1.md) and root V2.1 checkpoint for actual test evidence.

| Change | Before | After | Classification |
| --- | --- | --- | --- |
| PCB mapping | heater25/light26/cooling27/exhaust32 | heater25/light32/cooling26/exhaust27; JSON names unchanged; physical verification pending | FIRMWARE_SYNC_REQUIRED |
| Outdoor I2C | SDA4/SCL5 | Configurable SDA5(D1)/SCL4(D2); reported AHT20 0x38, BH1750 0x23, LCD 0x27; wiring unverified | FIRMWARE_SYNC_REQUIRED |
| Enrollment | No V2 wire handshake | Opt-in hello/ready challenge, scoped boot/sequence/TTL; separate V2.1 schemas/fixtures/lock | FIRMWARE_SYNC_REQUIRED |
| Light ACK | Config ACK only | Separate actuator/ack; disabled driver reports rejected/physical_outputs_disabled with null GPIO | FIRMWARE_SYNC_REQUIRED |
| Existing contracts | V1 telemetry and strict V2 | Wire/schema/fixtures/locks unchanged | NO_FIRMWARE_CHANGE |
| Live/hardware | Publisher and physical outputs locked | Gates unchanged; no GPIO activation, upload or live broker integration | FIRMWARE_DECISION_REQUIRED |

The entries below preserve historical implementation decisions and are superseded by this PCB revision where noted.

## Phase8.3B, 26 November2026

| Change | Before | After / exact Arduino action | Classification |
| --- | --- | --- | --- |
| Inbound RETAIN metadata | MQTT callback loses retain information | Copy updated PoultriqArduino.h/Defaults.h plus new PoultriqMqttMetadata.h; pin MQTT2.5.2. Unknown/retained display rejected; config retained needs FW_DRAFT_RETAINED_CONFIG=1 only after staging approval | FIRMWARE_SYNC_REQUIRED |
| Backend staging auth/outbox/ACK/session/LCD | Test-only feedback, unbound config adapter, LCD DTO only | Credential-scoped staging capability and strict ingress reuse existing lifecycle. No production subscriber or wire field changes; Arduino sender still absent | NO_FIRMWARE_CHANGE for locked wire; FIRMWARE_DECISION_REQUIRED for live sender/identity bridge |
| LCD reported_at | DB datetime leaked into DTO after report | Backend now emits UTC ISO required by existing schema/parser | NO_FIRMWARE_CHANGE |
| Firmware/Laravel evidence | Pure schema bridge only | Actual C++ generated payloads ingested into SQLite/MySQL and tested against REST/LCD; framing test coverage added | NO_FIRMWARE_CHANGE |

No session/ACK/report live sender or relay driver was activated. Operational/lighting_lux remain separate, ACK acknowledged is not applied, and reported states are never inferred from demand. See current report for counts; the original0.1.0 notes below are historical.

0.1.0,26 November2026. Newly implemented from Phase8.2 baseline; original experimental sketches were not supplied on disk and were not modified. Comparison below uses the user's prototype description, not a line-by-line audit of unavailable source.

| Change | Before (reported prototype) | After / exact action | Classification |
| --- | --- | --- | --- |
| Humidity | Single/legacy humidity or average | ESP32 reads5 individual RH values, identifiers indoor_dht22_1_humidity..5_humidity in same readings batch with5 temperatures; no hum_avg/temp_avg | FIRMWARE_SYNC_REQUIRED / NO_BACKEND_CHANGE |
| Light | LDR A0 analog | NodeMCU BH1750 I2C one-time measurement, outdoor_light_lux numeric0..65535; absent omitted, no ADC-to-lux conversion | FIRMWARE_SYNC_REQUIRED / NO_BACKEND_CHANGE |
| Outdoor environment | Prototype sensor assumptions | AHT20 temp/RH separate, exact identifiers, CRC/busy/timeout recovery | FIRMWARE_SYNC_REQUIRED / NO_BACKEND_CHANGE |
| Gas | Experimental threshold/control | Indoor raw12-bit ADC1 only, explicit warmup/wiring enable, no ppm or operational defaults | FIRMWARE_SYNC_REQUIRED / HARDWARE_DECISION_REQUIRED |
| MQTT | Older dev topics and custom ON/OFF | Existing scoped v1 envelope preserved, QoS1 implementation, UUID/UTC/stable retries, heartbeat, no direct command subscription | FIRMWARE_SYNC_REQUIRED / NO_BACKEND_CHANGE |
| Configuration | Prototype hardcoded thresholds | Strict domain/version/scope/hash/expiry, raw canonical integrity, independent NVS readback/recovery, development-only | FIRMWARE_SYNC_REQUIRED / BACKEND_CHANGE_REQUIRED for live delivery |
| ACK/report | LED/output or publish success | ACK shape generated after validated storage, Serial acknowledged only; report states unknown; no fake sessions/applied/physical claim | FIRMWARE_SYNC_REQUIRED / BACKEND_CHANGE_REQUIRED for authenticated ingress |
| Actuators | LEDs demonstrating independent cooling/exhaust or custom direct ON/OFF | Pure temperature/two-fan gas-priority/lux preview; no GPIO output driver, manual remains unavailable | FIRMWARE_DECISION_REQUIRED / HARDWARE_DECISION_REQUIRED |
| LCD | Experimental fixed16x2/address0x27 | Configurable16x2/20x4, local pages, six-metric draft parser, freshness/null/target checks and reported-state label | FIRMWARE_SYNC_REQUIRED / BACKEND_CHANGE_REQUIRED for feed; hardware geometry decision pending |
| Identity/secrets | Experimental hardcoded values | Ignored config.local.h, empty placeholders, network/pin access OFF; per-device credentials, verified TLS required | FIRMWARE_SYNC_REQUIRED / HARDWARE_DECISION_REQUIRED for provisioning |

Backend/locked wire/package unchanged: **NO_FIRMWARE_CHANGE** to the Phase8.2 schema/fixture contract itself. Firmware synchronization implements that baseline; it does not silently approve draft session/display topics or relays.

## YANG HARUS DIUBAH TIM IOT SEBELUM UPLOAD

- Per board: correct core/profile; registered coop/device identifier; separate MQTT username/password/ACL; numeric approved broker IP, port and CA IP SAN; WiFi credentials; NTP source/holdover; sample/heartbeat/timeouts.
- ESP32: confirm five sensor pins and unique wiring; MQ135 ADC1 pin/voltage/attenuation12-bit, warmup interval and presence method before enabling. Do not carry experimental gas thresholds into firmware defaults.
- NodeMCU: SDA/SCL, AHT20 address/module, BH1750 ADDR/mode/bus voltage/pull-ups. BH1750 absence is expected until arrival; never add a fallback lux number.
- Optional LCD: enable only after backpack address/pin mapping/geometry confirmed; provision numeric NodeMCU/Indoor IDs for draft target/report filtering.
- Confirm sensor-specific backend allowlists/capability mapping separately. Draft flags require development mode; no live session/ACK/display pipeline exists yet.
- Relay pins/polarity/boot states/electrical interlocks/calibration/anti-short-cycle/offline authority/physical feedback require sign-off and another implementation phase. This firmware has no activation switch for physical outputs.
# Phase 8.4 B — 1 Desember 2026

Lihat [implementasi V2 dan gate](PHASE8_4_V2.md) dan checkpoint B di root repository.

| Classification | Before -> after | Acceptance |
| --- | --- | --- |
| NO_FIRMWARE_CHANGE (wire V1) | `P/telemetry` message_id/sent_at/readings dan `P/status` -> identik, identifier tidak diganti | 49 regresi native V1; tidak mengganti parser backend |
| FIRMWARE_SYNC_REQUIRED | Preview dua fan draft V1 -> model empat demand V2 C++ sesuai fixture config FASE A | ESP32 parser/model/NVS hanya development; physical driver locked OFF |
| FIRMWARE_SYNC_REQUIRED | Satu raw gas ADC sample -> moving average <=5 sample diagnostic ADC | Field tetap gas_adc/unit adc, tidak ada konversi ppm; warm-up/presence/wiring harus diverifikasi |
| FIRMWARE_SYNC_REQUIRED | Belum parser config/command V2 -> namespace scoped V2, NVS baru, version/hash/expiry, ACK dan null GPIO report | Before fixture V1 config-operational/report; after fixture `contracts/firmware/v2/fixtures/config.json`, `light-command.json`, `ack.json`, `report.json`; lock A tetap |
| FIRMWARE_SYNC_REQUIRED | LCD rotating -> `IN:28.0 OUT:27.5` satu baris, stale `--` | V2 display fixture A; tetap AHT20/BH1750 dan opsi V1 display |
| FIRMWARE_DECISION_REQUIRED | Mapping/polaritas/authority belum diterima -> target heater25/light26/cooling27/exhaust32 tanpa akses GPIO | Session/ACL/TTL, command issuance satu request/detik, wiring/polaritas/load/min-runtime/interlock belum disahkan |

V2 config member canonical bound 16->24; semua schema/fixture/lock FASE A dipertahankan.
Session enrollment/receiver V2 backend, notifications dan Flutter tidak dikerjakan di FASE B.
Tidak ada credential change, firmware upload, relay energize, commit/push/merge.
