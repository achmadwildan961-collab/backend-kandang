# Poultriq coordinated lighting REST contract

8 Desember 2026. Implemented HTTP contract: `poultriq_lighting_control_v1`.
Classification **NO_FIRMWARE_CHANGE** for the original REST projection; **FIRMWARE_SYNC_REQUIRED** for the
opt-in local lighting extension documented at the end. No existing wire lock/schema was edited.
The current real ESP32 local AUTO firmware is maintained separately and has not been inspected or changed.
Physical manual control remains **unsupported/safety-gated**, even when local AUTO works.

## Audit and compatibility decision

CURRENT: legacy GET lighting schema 2 exposes BH1750 and blocked settings; legacy POST lighting/commands
returns 409. Existing V2 Configuration, Lighting, Monitor, transactional outbox and V2.1 ACK/session/HMAC
can exercise remote control in isolated staging. Its lighting authority is `backend_light`, not the owner's
working ESP32 local AUTO implementation. TARGET: Admin mode/ON/OFF with reliable status, User read-only.
GAP at the original baseline: no accepted physical local-AUTO override protocol/firmware or verified physical feedback path.
RISK: enabling an unimplemented command, replacing thermal/gas settings, treating HTTP 202 as relay ON.
DEPENDENCY: latest working firmware, hardware approval and versioned local-AUTO handoff below.
ACTION: project the existing pipeline through an additive API, preserve all gates, and implement Flutter
requests/status/error handling now. No second outbox, arbitrary MQTT endpoint, DB migration or live binding.

## Endpoints under `/api/v1`

All require existing Sanctum authentication, active account, coop access. Writes additionally require Admin.
The existing `LoadStagingProfile` middleware also applies: no request flag activates transport. Production
has no accepted physical capability. The same URI prefix and registered device identifiers are used by Flutter.

### GET `/coops/{coop}/integration/v2/light`

Optional `device_identifier` query selects an ESP32 registered in this coop (otherwise 404).
Without it, exactly one registered Indoor ESP32 is required; zero/multiple devices produces an unavailable
projection with null identifier. Never guesses the first device or changes identifiers. Response 200 `{data: ...}`;
`Cache-Control: no-store`. The exact isolated test response is in `contracts/http/lighting-control-v1.json`.
An identical fixture is in Flutter `test/fixtures/lighting_control_v1.json` and decoded by its tests.

Fields:

| Field | Meaning |
|---|---|
| contract / coop_id / device_identifier | Exact contract marker, numeric coop ID, registered identifier or null |
| as_of / valid_until | UTC ISO timestamps; capability lease no longer than 10 seconds, bounded by config/session/feedback expiry |
| capabilities.mode_selection | Existing isolated transport + current V2.1 feedback/session/config + no bench-policy block |
| capabilities.manual_commands | Above + mode manual and configuration applied on current boot |
| capabilities.manual_physical_control | **Always false in this implementation** |
| capabilities.local_auto_resume_supported | **Always false for existing V2 wire** |
| capabilities.control_scope | isolated_staging or unavailable; Flutter also understands future physical only with explicit physical capability |
| unavailable_reason | Machine reason, nullable; never a fabricated hardware capability |
| telemetry_online / online | Legacy device connectivity / current V2 feedback availability, separately |
| authority | backend_light (existing V2 semantics only) |
| requested_mode / applied_mode | auto/manual/null; applied requires config applied ACK for current boot and fresh session |
| configuration | version integer/null, persisted delivery status, applied bool |
| command | Null or request_id, requested bool, status, reason, expires_at, acknowledged bool/null, acknowledged_at/null |
| gpio_reported / reported_at | Current valid GPIO report or null; not inferred from command acceptance |
| physical_verified | Always false |

The command is latest **history**, so `requested` can remain visible after expiry; status must be read with it.
Status queued means existing outbox pending; published means broker send returned; acknowledged means a distinct
command ACK was recorded. Rejected/failed retain their reason; otherwise elapsed TTL derives expired immediately
without waiting for a sweeper. GPIO remains a separate field, never relabels a command as physically applied.
Historical ACK status is not a claim that the session is currently online; live acknowledged bool is freshness-gated.

### PUT `/coops/{coop}/integration/v2/light/mode`

```json
{"device_identifier":"ESP32_DEVICE_A","lighting_mode":"manual","expected_config_version":1}
```

Mode is exactly `auto` or `manual`; integer expected version 1..2147483646; unknown fields rejected.
Admin/coop/device validated again under existing coop/device locks. Missing capabilities return 409.
CAS mismatch returns 409. Save uses existing Configuration service/outbox, changes **only lighting_mode**,
copies all other current fields unchanged, and does not extend the current config expiration. Same-mode/same-version
is a no-op. It never manufactures a config from defaults. 202 returns `{data: same GET projection}`;
requested_mode may change, but applied_mode is null until the new configuration is ACKed on that boot.
HTTP 202 is storage/queue acceptance, not physical application. CAS prevents retry creating a second revision.

### POST `/coops/{coop}/integration/v2/light/commands` (existing endpoint)

```json
{"device_identifier":"ESP32_DEVICE_A","request_id":"00000000-0000-4000-8000-000000000005","config_version":1,"desired_state":true,"ttl_seconds":30}
```

desired_state must be JSON boolean; false = OFF. UUID per intent; ttl_seconds integer 1..30. Flutter sends 30.
Mode is validated from the applied configuration; client cannot command heater/fan. Existing service enforces
current boot, fresh feedback, applied config/version/manual mode, channel gate and authorization. Duplicate UUID
with identical actor/scope/payload/TTL returns original history without extending expiry; collision is rejected.
At most one new request per second (429). Bench policy still blocks dispatcher publication.

202 existing `{data:{id,device_id,kind:"light-command",message_id,config_version,status,reason,expired,attempts,
payload,published_at,acknowledged_at,applied_at,physical_verified:false}}` remains unchanged.
Flutter verifies matching message_id/kind, then refreshes the GET projection; it never sets ON optimistically.
No automated resend after timeout; refresh current history first. A new user intent creates a new UUID.

Errors: 401 session revoked/expired, 403 role/scope, 404 target absent/wrong coop/type, 409 unsupported or mode-CAS,
422 validation or existing command version/mode/session rejection, 429 rate limit, timeout/5xx unavailable.
Flutter retains HTTP status and response details, prevents taps during HTTP work, discards late responses after
coop/token changes, and expires cached capabilities. Existing APIs/auth/IP/calibration unchanged.

## Flutter behavior

New status requests run on an independent in-flight lane at the existing foreground five-second poll; they do not
block sensor or alarm updates. Auxiliary initialization also loads this projection. Missing 404/501 endpoint falls
back to the legacy read-only adapter. Expired/malformed status cannot authorize writes. No new MQTT connection,
API_BASE_URL, token storage, Firebase, network setting or dart-define was introduced.

Configuration shows BH1750 reading/time, mode selection, device-applied mode, command progress, requested state
and GPIO report with an explicit physical-verification distinction. Supported isolated staging is labelled as such;
it is never green physical success. User controls remain disabled. Genuine future physical capability is understood
by the parser, but **no backend path in this release advertises it**. Local AUTO is not inferred from V1 Online.

## Remaining physical activation work

See `POULTRIQ_LIGHTING_FIRMWARE_HANDOFF.md`. Updating firmware alone is insufficient: approved versioned
local-AUTO firmware and physical transport/capability acceptance are also required. Do not change a boolean
to bypass current gates. Current mode command uses full existing V2 demo config only in isolated staging; never
feed its old thermal/gas calibration into the separately maintained working AUTO firmware.

## Additive local lighting extension (8 December 2026)

The backend now implements `poultriq_local_lighting_v1`, separately from the old V2 demo configuration.
Existing three URIs, Sanctum/RBAC, responses for old V2 devices, and the original fixture remain unchanged.
No Flutter files were changed. Local-protocol devices require an **additive Flutter adapter** before controls work:
the existing parser correctly disables controls when configuration.version is null. Do not relabel a lighting
revision as config_version to bypass that guard.

GET selects the local projection only for an explicitly reserved/local-protocol device. Existing top-level fields
are retained with these exact changes/additions:

| Field | Local protocol semantics |
|---|---|
| protocol | poultriq_local_lighting_v1 |
| version_domain | lighting_revision |
| lighting_revision | Lighting-only server CAS integer, initially 1 after authenticated AUTO report; otherwise null |
| configuration | `{version:null,status:"not_applicable",applied:false}`; old demo config is never reused |
| authority | local_auto / remote_manual only from fresh current-revision report; otherwise unknown |
| requested_mode | Latest Admin request (can remain manual in history after expiry) |
| applied_mode | Fresh current-boot/current-revision reported mode; null without valid feedback |
| mode_request | null or `{request_id,status,reason}` |
| lease_expires_at | Original bounded MANUAL deadline or null; never implicitly extended |
| command | Same shape as before; requested boolean, status/reason/expiry, acknowledged separate from GPIO |
| gpio_reported | Reported GPIO boolean/null; signed physical path accepts null only before acceptance |
| capabilities.mode_selection | Approved isolated local protocol + current enrolled session + fresh local report |
| capabilities.manual_commands | Above + current MANUAL mode accepted/applied ACK + unexpired lease |
| capabilities.manual_physical_control / local_auto_resume_supported | false; simulator tests cannot grant either |
| capabilities.control_scope | isolated_staging or unavailable |
| physical_verified | false |

`valid_until` remains bounded by ten seconds and available session/report/approval/manual deadlines.
A dropped mode request can leave device revision behind. Its fresh AUTO-only diagnostic report permits a new mode
CAS but does not set applied_mode/GPIO or authorize manual commands. Revision never rolls backward.

PUT the existing `/light/mode`, explicit new protocol (all these fields required, all other fields rejected):

```json
{"protocol":"poultriq_local_lighting_v1","device_identifier":"ESP32_DEVICE_A","request_id":"00000000-0000-4000-8000-000000000020","lighting_mode":"manual","expected_lighting_revision":1,"ttl_seconds":30}
```

Returns HTTP 202 `{data:<GET projection>,request_id:<same UUID>}`. The new revision is 2. Use auto to return to local
AUTO and the latest expected_lighting_revision. New mode intents always increment the revision; identical UUID
retries return original history, not another revision. No configuration row or heater/cooling/gas setting is written.

POST the existing `/light/commands`, after mode ACK (all fields required):

```json
{"protocol":"poultriq_local_lighting_v1","device_identifier":"ESP32_DEVICE_A","request_id":"00000000-0000-4000-8000-000000000021","lighting_revision":2,"desired_state":true,"ttl_seconds":30}
```

OFF uses false and a fresh UUID. TTL is 1..30, capped to remaining mode/session/approval validity. Response keeps
the existing delivery shape with `kind:"lighting-command"`, `config_version:null`, new immutable wire payload,
and `physical_verified:false`. The Flutter adapter must accept this kind only for the explicit protocol and use
lighting_revision from GET/payload. It must not send either legacy version field in a local-protocol request.

Flutter delta is limited to protocol/revision parsing and serialization, mode UUID/TTL, new delivery kind and
mode/lease status display. Keep freshness, Admin-only guard, no optimistic GPIO, no silent retries or lease renewal.
Old devices and old requests still use the original contract above. No new API base/IP/dart-define is needed.

Errors: 401 auth, 403 role/scope, 404 wrong registered coop/device/type, 409 approval unavailable or CAS conflict,
422 invalid schema/mode/lease/session/report/reused UUID collision, 429 more than one new device intent/second.
Transport failures remain queued with transport_retry then fail after existing retry budget or expire; rejected
device ACK exposes its reason. A 202/published/acknowledged response is never physical success.

New migration: local state/ACK tables and nullable requested_ttl_seconds on the existing outbox; no old data
backfill and no network changes. Defaults in local_lighting.php are OFF/empty. No production migration was run.
