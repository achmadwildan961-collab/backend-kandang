# POULTRIQ PHASE 8.4 — CONTRACT & IMPLEMENTATION SPEC

Status: Proposed v2 / implementation target. NOT a claim of deployed hardware functionality.
Revision 2026-12-02: PCB/I2C mapping below follows V2.1; see
[ChangeSet 1](firmware/POULTRIQ_V2_1_CHANGESET1.md). V1/V2 wire schemas remain unchanged.
Date: 2026-12-01. Owner: Poultriq IoT team.

## Goal & non-negotiables
- Prototype closed-house poultry environment, **NO LIVE ANIMALS**; simulate broiler approximately 100 g. Demo thresholds below are **engineering demonstration constants** not universal biological / safety setpoints. Never represent prototype as suitable for live animal husbandry.
- Preserve existing working sensor monitoring, authentication, API endpoints, chart, CSV, database history, and legacy MQTT telemetry. Avoid rewriting everything.
- No credentials in code, logs, repository, screenshots, or prompt output; existing .env and config.local.h are local-only.
- DO NOT energize physical relays from unverified firmware. Implement simulated logic and safe, default-disabled hardware driver; authorize hardware only after polarity/wiring/power and load bench acceptance. Never test mains loads automatically.
- Do not claim physical actuator feedback from a requested command, MQTT publish, or GPIO write. Mark GPIO-level report as 'gpio', physical verification only with independent sensing.

## Repositories and verified source (historical baseline; re-check HEAD)
- Backend + firmware: achmadwildan961-collab/backend-kandang (main; previously SHA 26cd1f6). Paths: firmware/indoor_esp32/, firmware/outdoor_nodemcu/, firmware/shared/PoultriqProtocol/, app/Services/Integration/, app/Services/Mqtt/, routes/api.php, config/mqtt.php.
- Flutter: achmadwildan961-collab/mobile-kandang (dev; previously SHA 38036278). Paths: lib/pages/config/config_page.dart, lib/data/api/lighting_api.dart, models/, live_monitoring_store.dart and tests.
- Git HEAD / local edits may have advanced: inspect git status and actual code first, preserve all uncommitted edits.
- Current historic identity: coop_id=1; indoor ESP32_DEVICE_A (esp32), outdoor ESP32_DEVICE_B (nodemcu_esp8266). Retain identifiers unless migrations are explicitly planned.
- Legacy telemetry topic: smart-kandang/coops/{coop_id}/devices/{device_identifier}/telemetry; subscriber also reads /status. Do not replace this with generic coop/* topics without a compatibility bridge.
- Historic source gaps: indoor_esp32.ino has no relay GPIO output, no physical controller; MQ135 yields ADC only; outdoor LCD rotates pages; ConfigurationDispatcher only simulated/staging; ControlEngine previews two common ventilation fans; public actuator command endpoint returns HTTP 409; Flutter lighting API read-only preview. Recheck against current HEAD.

## Hardware mapping / confirm actual PCB wiring before any GPIO output
ESP32 Indoor:
- 5x DHT22: GPIO 16,17,18,21,23; 5 temperatures and 5 RH readings; reject NaN independently; for automatic heater/cooling require 5 fresh valid readings from coherent batch, otherwise state UNKNOWN and do not emit new unsafe ON demand.
- MQ135: GPIO34 (ESP32 ADC1), raw adc counts 0..4095; provide filtering (bounded moving average), elapsed warm-up, ADC voltage protection and presence validation. **DO NOT infer NH3 ppm from raw ADC**. Separate injected `simulated_nh3_ppm` in DEMO only; no uncalibrated gas threshold controlling physical relay.
- Relay mapping per V2.1 PCB report: GPIO25 heater; GPIO26 cooling_fan; GPIO27 exhaust_fan; GPIO32 light. Supersedes the original V2 proposal; physical mapping MUST be verified with team before enabling.
- Relay active-low/active-high, default outputs at boot, electrical 3.3V->5V input, ground isolation, supply, and permissible load not yet confirmed. Hardware output default disabled and all outputs safe until acceptance.
- Preferences.h NVS stores last valid configuration + version, checksum if practical, debounce flash writes; reject stale/out-of-order/expired configurations, support recovery on reboot and manual safe/offline strategy.
NodeMCU ESP8266 Outdoor:
- AHT20 temperature/RH @ I2C 0x38; BH1750 light lux @ 0x23; reported SDA=D1(GPIO5), SCL=D2(GPIO4), configurable; shared LCD I2C 16x2 reported address 0x27. Wiring and all addresses remain physically unverified.
- LCD must show indoor mean and outdoor temperature simultaneously, e.g. `IN:28.0 OUT:27.5` (fits 16 chars). Missing/stale server data displays `--`, not last-known values as current. Indoor mean comes from backend/MQTT after verified aggregation.

## Demo control profile: broiler ~100g (no animals)
- Indoor target 28.0 C (ROSS 2025 whole-house reference at 100g under stated humidity assumptions); these ON/OFF points are prototype choices, NOT Ross mandated actuator settings.
- Heater: ON when valid avg temperature <=27.5 C, OFF when >=28.0 C. Preserve previous state between switching thresholds. No simultaneous heater + cooling_fan.
- Cooling fan: ON when valid avg >=28.5 C, OFF when <=28.0 C, preserve state between thresholds.
- Validity: timestamp freshness, coherent sample, all five DHTs valid; no use of outdoor temp as control threshold. Temperature comparisons and alert delta T use outdoor only for chart/reference.
- Exhaust fan demo: injected, clearly labeled simulated NH3 ppm ON >=10 ppm, OFF <=8 ppm. Warning >=10; critical >=15. MQ135 ADC by itself MUST NEVER be labeled as ppm nor used for real gas safety. For real poultry ventilation, minimum ventilation must be separately engineered; do not stop genuine ventilation based solely on this demo rule.
- Lighting: Outdoor BH1750 `lux < 50` => light ON in auto; `lux >150` => OFF; 50..150 => retain previous state. `manual` => authenticated manual lamp command takes priority, with version/timeouts. Lux OUTDOOR is only a demo proxy, not indoor light-level measurement or live animal welfare control.
- Humidity display/alert: monitored RH target roughly 50-60%; warning <45% or >70% sustained 30s. No humidifier present, so DO NOT invent actuator.
- Temperature alert: warning avg <=26.5 C or >=29.5 C sustained 30 seconds; critical <=25.0 C or >=31.0 C (with glitch rejection and fresh sensor data). Clear with recovery hysteresis/cooldown and notify on state transitions, not every sample.
- Offline/sensor invalid/config expired/MQTT disconnect/reboot: visible fault and application notification; no unsafe new actuation. Explicitly document and test fallback behavior; physical relay default-disabled until bench approval.
- Buzzer intentionally absent, PCB already designed. Notifications via existing backend event/notifications and push integration if available; verify actual mobile push delivery before claiming it works when app closed. Avoid spam through dedup, cooldown, recover event.

## CONTRACT V2 design goals — additive and backward compatible
- Preserve telemetry legacy topic and payload as accepted by Laravel `TelemetryIngestor`; add schema fields/version only after validation. No direct breaking rename.
- Adopt canonical actuator names across new v2 contract: heater, light, cooling_fan, exhaust_fan. Define compatibility mapping from heating_lamp, lighting_lamp, ventilation_fan_1, ventilation_fan_2, but do NOT blindly map both existing fans to a single new physical function: previous algorithm joined two fans for both temp/gas, new control separates them. Map by human-verified hardware role.
- Example scoped topic family (verify with repo and ACL; adapt to existing `smart-kandang` prefix):
  smart-kandang/coops/{coop}/devices/{indoor_id}/integration/v2/config/threshold (retained true ONLY validated config snapshot)
  smart-kandang/coops/{coop}/devices/{indoor_id}/integration/v2/actuator/set (retained false, TTL + request ID)
  smart-kandang/coops/{coop}/devices/{indoor_id}/integration/v2/actuator/status (retained false; boot_id, sequence, sent_at, feedback_kind=gpio)
  smart-kandang/coops/{coop}/devices/{outdoor_id}/integration/v2/display (retained false, expires_at, temps)
  ACK topics as existing verified contract / scoped equivalent.
- v2 configuration fields: min_temp, max_temp OR heater_on/off + cooling_on/off explicit hysteresis schema (avoid ambiguous mapping), max_gas_simulated, min_lux, max_lux, lighting_mode, config_version, coop_id, device_identifier, generated_at, expires_at, schema_version; validate typed ranges and min<max. Separate simulated gas schema from measured ADC.
- Legacy settings might use minimum_indoor_temperature, maximum_indoor_temperature, gas_threshold(unit adc), separate lighting_lux config. Supply adapters/migration with no data loss. Persist values through Laravel settings transaction and outbox, publish after commit; provide at-least-once idempotent delivery; ACK applied/published distinction and version check.
- Source of truth for temperature/gas actuator decision must be SINGLE authoritative runtime (prefer ESP32 edge, using approved NVS config); Laravel is publisher of config and reporter of alerts/telemetry, not competing dual controller. Lux manual/auto calculation from backend using outdoor BH1750; backend sends scoped light command to indoor with request ID, TTL and version. Specify offline policy for lux (last command cannot be reused indefinitely).
- Reuse existing API & auth/roles; additive API schema and fields, not breaking mobile compatibility. Explicit statuses: unsupported/blocked/staged/published/acknowledged/applied/failed/expired. Never call 'applied' solely from broker publish.
- Role permission checks (admin settings, manual lamp command), scoped device identity and topic ACL, no anonymous credentials. Use TLS where broker configured; isolated development plaintext only behind explicit flag and network isolation.

## Required tests / exit gates
1. Repo baseline: git status, relevant file list, existing tests. Do not repeat expensive exhaustive review on each phase.
2. Pure tests for 4 independent demands, crossing thresholds and hysteresis, no simultaneous heater/cooling, stale/NaN/partial-batch fail-safe, reboot/NVS, config version/replay/expiration, lux auto and manual transitions.
3. Backend tests: existing legacy telemetry and API unaffected; v2 JSON validators, outbox commit/ack/retry, delivery scope/ACL assumptions, notifications transition dedup, offline faults.
4. Firmware compile ESP32 + ESP8266 for correct library versions; optional host tests; never equate compile to physical acceptance.
5. Flutter analyze + relevant tests; show UI as commanded vs acknowledged vs GPIO-reported, distinguish simulated gas.
6. Manual hardware acceptance: hotspot both nodes, route to broker VM, authenticated MQTT, backend subscriber to MariaDB to app; I2C addresses, DHT fresh values, LCD two temps, relay polarity/load-only with low-voltage test, notifications on device offline and thresholds.
7. Output concise: files changed, contract decisions, test counts actual, blockers & next steps. NO dumping whole files unless needed. Do NOT auto push/merge, destructive migrations, credential changes, or live relay enable.

## Phase sequence / checkpoints (execute only requested phase each call)
A. Baseline + v2 contract (docs, schemas, mapping, tests) with exact legacy compatibility.
B. Firmware implementation: controlled WiFi/MQTT diagnostics, NVS, pure automations, LCD 16x2, GPIO driver flag OFF; compile and tests.
C. Laravel live integration + notifications with scoped MQTT/feedback/ACK/outbox; tests.
D. Flutter config and four actuator status/push UX; tests.
E. End-to-end simulation and bench readiness check; only enable hardware after explicit electrical acceptance.

## Prompting preference
Astra High / Codex: inspect source files selectively; work in git worktree, avoid rewriting test fixtures; perform task rather than reporting plan only; tests targeted then full at milestone; preserve all existing work; write compact factual final. Don't claim deployment absent hardware proof.
