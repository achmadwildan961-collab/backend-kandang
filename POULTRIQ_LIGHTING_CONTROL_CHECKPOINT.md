# Coordinated lighting checkpoint — Laravel

8 Desember 2026, Asia/Jakarta. Both requested repositories accessible. Backend started clean on
`feat/phase8-4-abc-checkpoint`, HEAD `e9a7b63`; Flutter started clean on `dev`, HEAD `590d3d3`.
Existing monitoring/Smart Alarm/bench/UI cleanup was preserved. No reset, stage, commit, push, deployment,
VM/broker access, credential/IP/configuration changes, or firmware edits/uploads.

## Implemented and tested

- Additive GET `/api/v1/coops/{coop}/integration/v2/light` exposes scoped, expiring capability/status.
- Additive PUT `.../light/mode` uses Admin/CAS/device locks and existing Configuration/outbox. Only
  lighting_mode changes; other settings and expiration preserved. No replacement system or migration.
- Existing POST `.../light/commands` retains UUID/TTL/version/manual-mode/applied-config/session validation,
  dedup and existing response. Flutter uses it for ON/OFF only when capabilities allow.
- Historical requested/queued/published/ACK/rejected/expired states are separate from fresh GPIO evidence.
- Physical capability and verification remain false; bench policy blocks publication; User read-only.
- Shared exact fixture SHA256: `a0b6bef5a7b33946275ac02f5e2d767303850cbb25d712b9e1ddb6bd2c73a9aa`.
  PHPUnit compares real API output to it; Flutter decodes an identical copy and tests request fields.
  This is local cross-contract evidence, not a deployed app-to-VM or physical end-to-end test.

## Status and blockers

| Feature | Status |
|---|---|
| REST projection, Admin mode/ON/OFF pipeline, status handling | Implemented/tested in isolated simulation |
| Flutter UI/parser/auth/error/freshness integration | Implemented; see Flutter checkpoint for actual tests/build |
| Real manual lamp ON/OFF | Unsupported / safety-gated |
| Local AUTO resume on remote TTL expiration | Requires approved versioned firmware/backend extension; not implemented in current wire |
| Physical GPIO/relay/actual firmware integration | Not tested |
| MariaDB/deployment/broker acceptance | Not tested in this task |

Local AUTO success does not prove authenticated remote command support. Existing V2 config contains demo
thermal/gas fields and `backend_light` authority, so it must not replace the separately maintained working firmware.
The handoff explicitly proposes a lighting-only revision/lease protocol; that proposal is not accepted by current
validators. Activation requires coordinated backend support and firmware acceptance, not flipping a gate.

## Actual verification

- `php artisan test`: **322 passed, 4657 assertions, 94.78 s**, SQLite `:memory:`.
- New `LightControlTest`: Admin ON/OFF, idempotency, expiry/missing ACK, mode AUTO/MANUAL, full settings
  preservation, CAS, regular user/outsider/wrong coop/device, offline/default gate, ACK/reject without GPIO,
  exact shared response fixture. Existing V1/V2/V2.1/signed staging regression remains included.
- `php artisan firmware:contract-check`: 9 fixtures / 8 schemas verified, hardware approval=false.
- PHP Pint --dirty --test and git diff --check pass.
- Flutter full regression **448 passed**, analyze clean, debug APK built (Gradle 535.7 s).
  See the Flutter checkpoint for its file list, tests and manual Git commands.
- Host V1 **49**, V2 **12**, V2.1 **7**, E1/HMAC **4** tests pass; all four process exit codes 0.
  Existing native runners were reused; no board compile/upload or firmware edits in this task.
- Logs: `.runtime/lighting-control-regression.log`, `.runtime/lighting-control-host-*.log` (ignored).

## Files changed (8)

1. `routes/api.php`
2. `app/Http/Controllers/Api/LightControlController.php` (new)
3. `app/Services/Integration/V2/LightControl.php` (new)
4. `tests/Feature/LightControlTest.php` (new)
5. `contracts/http/lighting-control-v1.json` (new)
6. `docs/POULTRIQ_LIGHTING_CONTROL_CONTRACT.md` (new)
7. `docs/POULTRIQ_LIGHTING_FIRMWARE_HANDOFF.md` (new)
8. `POULTRIQ_LIGHTING_CONTROL_CHECKPOINT.md` (new)

HTTP fields/error/status semantics: [REST contract](docs/POULTRIQ_LIGHTING_CONTROL_CONTRACT.md).
Exact signed topics, current command/ACK schemas and proposed local-AUTO state machine:
[firmware handoff](docs/POULTRIQ_LIGHTING_FIRMWARE_HANDOFF.md).

No migration is introduced. Rollout is operator-owned: preserve baseline migrations, review code, refresh
Laravel config/route cache according to the existing release procedure and restart managed long-running
processes to load code. No new env flag is required. Never enable physical/staging publication on a VM as part
of this UI/API rollout. A GitHub push does not deploy any of the three VMs.

## Manual Git commands — not executed

Current branch is a feature branch. HEAD:dev pushes its entire ancestry; review against origin/dev first and
stop if divergence or unrelated history is present. Never force push. From this backend workspace:

```powershell
git status --short
git diff --check
git diff
git add -- routes/api.php app/Http/Controllers/Api/LightControlController.php app/Services/Integration/V2/LightControl.php tests/Feature/LightControlTest.php contracts/http/lighting-control-v1.json docs/POULTRIQ_LIGHTING_CONTROL_CONTRACT.md docs/POULTRIQ_LIGHTING_FIRMWARE_HANDOFF.md POULTRIQ_LIGHTING_CONTROL_CHECKPOINT.md
git diff --cached --check
git diff --cached
git commit -m "Prepare capability-gated lighting control API"
git fetch origin
git log --oneline --left-right origin/dev...HEAD
git merge-base --is-ancestor origin/dev HEAD
# Continue only if ancestry check exits 0 and all history is intended.
git push --dry-run origin HEAD:dev
# Only after manual review:
git push origin HEAD:dev
```
