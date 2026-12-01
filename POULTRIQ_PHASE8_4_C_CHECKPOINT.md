# POULTRIQ Phase 8.4 — checkpoint C

Tanggal 1 Desember 2026. **FASE C selesai untuk integrasi simulasi terisolasi; berhenti sebelum D.**
Workspace aktif: `D:\FlutterProjects\smart-kandang-backend`, branch `main`, baseline `26cd1f6`.
Worktree pembanding `D:\FlutterProjects\smart-kandang-backend-phase8_4_a` tetap detached pada SHA sama.
Tidak ada commit, stage, push, merge, deploy, koneksi broker produksi, migrasi DB proyek, atau aktivasi relay.

## Audit / kontinuitas A dan B

CURRENT A/B: kontrak V2 + evaluator + firmware gated, tanpa Laravel persistence V2.
TARGET C: konfigurasi versioned/outbox, trusted ACK/report, status empat aktuator, notifikasi/API additive.
GAP yang ditutup: persistence, job/dispatcher fake, receiver internal terautentikasi, lighting/display,
event transisi, API read/write dan pengujian SQLite nyata. RISK/DEPENDENCY tersisa: session enrollment,
ACL/TLS, ACK command lampu, feedback fisik, compile firmware final dan acceptance wiring.
MIGRATION: enam tabel baru; tidak mengubah arti settings V1, unit ADC, schema telemetry atau database lama.

Baseline hash C disimpan di `.runtime/phase8-4-c/baseline-manifest.json`. Dibanding baseline tersebut,
seluruh file A/B tetap identik; hanya tiga file existing berubah untuk C (routes API/console dan
TelemetryIngestor). 22 file A tidak ditimpa, source firmware B tidak diedit, worktree pembanding tidak
dimodifikasi. `.env`, `config.local.h`, kredensial dan Flutter tidak disentuh.
Checkpoint B yang sebelumnya belum ada direkonstruksi dari source/log dalam
[POULTRIQ_PHASE8_4_B_CHECKPOINT.md](POULTRIQ_PHASE8_4_B_CHECKPOINT.md), termasuk hasil yang masih pending.

## Implementasi dan klasifikasi

- **FIRMWARE_SYNC_REQUIRED:** snapshot V2 tervalidasi, CAS/version independen, transaksi config+outbox,
  publish setelah outer commit, lease/retry/expiry/supersession dan boot resync. Retained hanya config.
- **FIRMWARE_SYNC_REQUIRED:** inbound ACK/report V2 memeriksa authenticated context, scope/topic,
  current boot/version/hash, sequence/time, duplicate UUID, retired boot, retained dan regression.
  Session connect bukan heartbeat. Report harus berkorelasi dengan config delivery pada boot yang sama.
- **FIRMWARE_SYNC_REQUIRED:** manual lampu Admin-only, request UUID, TTL<=30, versi/mode, non-retained,
  current applied config, fresh feedback, idempotency dan batas satu request baru/detik. Auto BH1750
  serta publisher LCD mengikuti kontrak A dan parser B. Backend tidak mengeluarkan perintah termal.
- **NO_FIRMWARE_CHANGE:** V1 telemetry/API/settings/chart/history/CSV/auth tetap; hook notifikasi V2
  hanya opt-in. Before V1: `{message_id,sent_at,readings}`; after: sama persis. MQ135 tetap ADC.
- **FIRMWARE_DECISION_REQUIRED:** V2 session enrollment dan light ACK belum ada wire sah. Before:
  hanya config ACK fixture; after: tetap config ACK, status acknowledged actuator=null/unsupported.
  Tidak membuat payload baru yang mengaku firmware sudah mendukungnya.
- Status requested, acknowledged, GPIO-reported dan unknown/offline/stale terpisah. Publish bukan ON,
  config applied bukan relay applied, physical_verified selalu false. Report heater+cooling ON ditolak.

## API dan wire aktual

Prefix HTTP `/api/v1/coops/{coop}/integration/v2/`:

| Method | Suffix | Hasil |
|---|---|---|
| GET / PUT | `configuration` | Snapshot per ESP32 / save Admin dengan expected_config_version, TTL dan settings lengkap |
| POST | `light/commands` | Manual light; default 409, fake simulation 202; collision/invalid 422, laju baru 429 |
| GET | `monitoring` | Empat status, freshness/offline, version, authority, capability=false |
| GET | `deliveries` | Riwayat status, expiry, publish/ACK/apply dan payload; pagination 50 |
| GET | `notifications` | Riwayat V2 milik user aktif dalam coop; metadata sensor/simulasi dan recovery |

Semua memakai Sanctum + active middleware + coop policy. User assigned read-only; write Admin-only.
Endpoint lama tetap tersedia, termasuk command lama yang tetap 409. Tidak ada endpoint HTTP ingest
ACK/report atau gas simulasi. Detail body/response/error dan handoff Flutter ada di
[panduan integrasi C](docs/firmware/POULTRIQ_PHASE8_4_C_INTEGRATION.md).

Prefix MQTT `smart-kandang/coops/{coop_id}/devices/{device_identifier}/integration/v2/`:
`config/threshold` -> config.json retained=true;
`actuator/set` -> light-command.json retained=false;
`ack` <- ack.json non-retained;
`actuator/status` <- report.json non-retained;
`display` -> display.json retained=false.
Semua memakai schema/fixture V2 A yang tidak diubah. Display tidak memiliki wire message_id;
UUID outbox display hanya internal. Config menyertakan payload_hash canonical, version dan TTL<=3600.

## Migration, gate dan operasi

Migration additive `2026_12_01_000001_create_integration_v2_tables.php` membuat:
`v2_configurations`, `v2_deliveries`, `v2_sessions`, `v2_receipts`, `v2_reports`, `v2_alert_states`.
Tidak ada backfill/rename/konversi ADC. Migration hanya dijalankan pada SQLite `:memory:` selama tes.
`integration:v2-sweep` dijadwalkan tiap 10 detik dengan overlap protection; default gate mengembalikan
tanpa query tabel V2. Job `DrainV2Integrations` hanya dikirim afterCommit.

`integration_v2.simulation=false`, `notifications_enabled=false`; live transport hard-gated:
hanya runningUnitTests + SQLite `:memory:` + FakeMqttTransport yang boleh publish. Mengganti flag saja
tidak membuka broker live dan tidak mendrain row blocked. Binding provider existing tidak diganti.
Default PUT config menyimpan snapshot/outbox blocked; manual command default 409. Tidak menjalankan
scheduler/service baru pada lingkungan proyek. B tetap memblokir output fisik.

## Status notifikasi

Event `phase8_4_v2_abnormal/recovery`, DB Notification, PushQueue existing dan state dedup/cooldown
telah terimplementasi. Warning suhu <=26.5/>=29.5 dan RH <45/>70 memerlukan 30s batch fresh berbeda.
Critical suhu <=25/>=31 memerlukan dua batch koheren berjarak >=1s, bukan glitch tunggal.
Explicit simulated NH3 >=10 warning, >=15 critical; MQ135 ADC tidak masuk jalur PPM.
Recovery demo: suhu 27..29, RH 47..68, gas simulasi <=8 selama 30s; cooldown recurrence 60s,
critical escalation tidak tertahan cooldown. Data invalid/stale/partial tidak memulihkan alarm.
Fault offline, telemetry stale kedua board, config gagal/expired, ACK timeout dan status unknown
memiliki signal tersendiri. Event sensor dan simulasi dipisahkan metadata; simulasi berlabel [SIMULASI].
Preferensi user existing tetap dihormati. Push default blocked; fake provider acceptance teruji.
**Belum ada bukti push sampai HP**, app background, sensor nyata atau konektivitas board live.

## Hasil tes aktual

- Full Laravel SQLite: **246 tests, 2999 assertions PASS**, tanpa skipped; PHP 8.3.30, PHPUnit 12.5.43.
  Log `.runtime/phase8-4-c/phpunit-final.log` (22.318s).
- Final targeted V2 setelah penyempurnaan tes starvation: **40 tests, 1063 assertions PASS** (6.996s),
  `.runtime/phase8-4-c/v2-final.log`. Mencakup 24 tes integration/alerts/boundary baru + tes A existing.
- Test transaksi nyata memverifikasi outer rollback tidak publish, outer commit mengeksekusi job,
  CAS/validation, blocked persistence, immutable retries/lease recovery/budget/expiry/supersession,
  replay/scope/retained/session/hash, ACK vs GPIO, auth/revocation, stale/partial/invalid sensor,
  warning/glitch/recovery/cooldown, source ADC vs simulasi, notification scope dan push fake.
- Native runner B dipakai untuk config/command/display PHP->C++ serta ACK/report C++->PHP.
  Harness B memakai UUID boot/message tetap: tes membuktikan collision report ditolak lalu mengganti
  hanya UUID report pada DTO test untuk mensimulasikan UUID runtime unik. Source B tetap utuh.
- Regression full mencakup telemetry V1, settings/auth/RBAC, humidity/BH1750, chart/history/CSV,
  legacy integration/staging dan push. V1 native runner B digunakan melalui POULTRIQ_NATIVE_RUNNER.
- Pint seluruh file PHP C: PASS. `git diff --check`: PASS; index tetap kosong.
- Tidak mengulang compile board pada C. Bukti B: host49+12 PASS, ESP8266 V2 final PASS, ESP32 V2
  awal PASS; final ESP32 dan default kedua board belum terverifikasi karena log kosong.

## Daftar perubahan C (23 file termasuk checkpoint B rekonstruksi)

Modified (3):
1. `app/Services/Mqtt/TelemetryIngestor.php`
2. `routes/api.php`
3. `routes/console.php`

Added (20):
1. `app/Http/Controllers/Api/IntegrationV2Controller.php`
2. `app/Jobs/DrainV2Integrations.php`
3. `app/Services/Integration/V2/Alerts.php`
4. `app/Services/Integration/V2/Boundary.php`
5. `app/Services/Integration/V2/Configuration.php`
6. `app/Services/Integration/V2/Dispatcher.php`
7. `app/Services/Integration/V2/Display.php`
8. `app/Services/Integration/V2/Feedback.php`
9. `app/Services/Integration/V2/Lighting.php`
10. `app/Services/Integration/V2/Monitor.php`
11. `app/Services/Integration/V2/Sweep.php`
12. `config/integration_v2.php`
13. `database/migrations/2026_12_01_000001_create_integration_v2_tables.php`
14. `tests/V2TestCase.php`
15. `tests/Feature/V2IntegrationTest.php`
16. `tests/Feature/V2AlertsTest.php`
17. `tests/Feature/V2BoundaryTest.php`
18. `docs/firmware/POULTRIQ_PHASE8_4_C_INTEGRATION.md`
19. `POULTRIQ_PHASE8_4_B_CHECKPOINT.md`
20. `POULTRIQ_PHASE8_4_C_CHECKPOINT.md`

Log/hash manifest `.runtime/phase8-4-c/` adalah artefak lokal ignored, bukan perubahan source.

## Blocker dan handoff D

Belum live: transport MQTT/ACL/TLS, V2 boot enrollment terautentikasi ke board nyata, ACK command
light, deploy migration/queue/scheduler, firmware final compile yang pending, wiring/polaritas/
tegangan/minimum runtime/interlock heater-exhaust, kalibrasi gas dan independent physical feedback.
Pengujian SQLite tidak membuktikan concurrency MySQL atau QoS broker fisik. Hardware tetap disabled.

FASE D dapat memakai API additive di atas dengan CAS/version, capability=false, null sebagai
unknown (bukan OFF), requested/ACK/GPIO terpisah, gas simulasi berlabel dan riwayat event V2.
Tidak ada perubahan source Flutter dan **tidak memulai FASE D**.
