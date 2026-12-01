# POULTRIQ Phase 8.4 — Checkpoint A

Tanggal: **1 Desember 2026 (Asia/Jakarta)**. Status: **FASE A selesai; berhenti sebelum FASE B**.
Baseline aktual `26cd1f6` (`main`). Tidak ada commit, stage, push, merge, PR, deploy,
migrasi produksi, koneksi broker atau aktivasi output fisik dalam pekerjaan ini.

## Audit dan batas perubahan

- **CURRENT:** telemetry/status MQTT V1 strict; API lama dan lighting schema 1/2;
  `ControlEngine` dengan dua kipas gabungan suhu/gas; command publik 409;
  staging session/ACK/report V1 tersedia pada boundary Phase 8.3; firmware tanpa driver relay.
- **TARGET:** kontrak V2 additive dan empat demand independen memakai ambang/histeresis demo Phase 8.4.
- **GAP:** belum ada parser/driver firmware V2, NVS V2 nyata, transport/outbox V2 atau Flutter V2.
- **RISK:** peran kipas/GPIO berubah, konversi ADC yang salah, data stale, dual authority,
  dan penyamaan demand/publish/GPIO dengan physical feedback.
- **DEPENDENCY:** acceptance firmware/hardware, wiring/polaritas, GPIO, interlock heater/exhaust,
  minimum runtime, authenticated sessions, ACL/TLS, TTL/offline policy dan command delivery ACK.
- **PROPOSED MIGRATION yang dikerjakan:** schema/fixture/lock V2 terpisah, validator offline,
  adapter legacy read-only, evaluator pure PHP dan tes. Tidak ada perubahan DB/API/ingestor/provider.

## Hasil implementasi

Kontrak [V2](docs/firmware/POULTRIQ_FIRMWARE_CONTRACT_V2.md), package
`2.0.0-staging-proposal.1`, wire `schema_version=2`, `contract=phase8_4_demo_v2`.
Lima schema+fixture strict: config, light command, GPIO report, config ACK, LCD display.
Lock V2 menyimpan checksum; 18 artefak tracked V1 (lock+schema+fixture) tetap identik byte-for-byte
dengan HEAD. Dokumen V1 hanya mendapat tautan ke proposal V2; changelog mencatat before/after.

`Contract` menguji shape, tipe/range, kalender, scope, config hash, expiry, version replay,
collision, saved-snapshot integrity, manual command context dan konsistensi nilai display.
`DemoControlPreview` memakai lima DHT koheren dari satu device/coop/batch/timestamp;
menolak partial, invalid, NaN/infinite, future/stale/out-of-order. Model menghitung:

- Heater ON <=27.5, OFF >=28; cooling ON >=28.5, OFF <=28; interlock heater/cooling.
- Exhaust khusus injected simulated NH3 ON >=10, OFF <=8; MQ135 ADC tidak menjadi ppm.
- Light auto <50 ON, >150 OFF, 50..150 hold; manual hanya trusted Admin context,
  boot/scope/version/TTL valid, dengan reset hold ketika mode/config/reboot berubah.
- Unknown saat fault, expiry atau disconnect; version/sample watermarks dipertahankan.
  Output demand selalu terpisah dari reported_states null, tanpa actuator_commands.

`LegacyAdapter` mempertahankan nilai/versi/data legacy utuh. Tidak mengarang empat ambang
dari min/max lama atau mengonversi ADC. Heater/light memakai mapping nama semantik;
kedua fan tetap unknown sampai ada mapping dua peran yang diverifikasi manusia.

Classification: **NO_FIRMWARE_CHANGE** untuk wire/API lama;
**FIRMWARE_DECISION_REQUIRED** untuk proposal V2/roles/GPIO/authority/fallback;
**FIRMWARE_SYNC_REQUIRED** untuk implementasi board setelah keputusan diterima, di fase berikutnya.
GPIO target dokumentasi: heater25/light26/cooling27/exhaust32; tidak ada pin yang ditulis.

## Bukti tes aktual

Lingkungan: PHP **8.3.30**, PHPUnit **12.5.43**. Feature tests menggunakan SQLite **`:memory:`**;
APP_ENV=testing, DB_CONNECTION=sqlite, DB_DATABASE=:memory:, DB_URL kosong dipaksakan
pada process tes. Tidak menjalankan tes MySQL atau mengubah database produksi.

| Pemeriksaan | Hasil |
| --- | --- |
| Baseline `php vendor/bin/phpunit --testsuite Unit` sebelum file baru disalin | PASS, 6 tests / 193 assertions |
| Regresi terarah `--filter 'MqttIngestionTest\|HumidityContractTest\|Bh1750TelemetryTest\|IntegrationControlTest\|FirmwareReadinessTest\|V2'` pada iterasi awal | PASS, 93 tests / 1.329 assertions |
| Unit suite final `php vendor/bin/phpunit --testsuite Unit` | PASS, 21 tests / 1.005 assertions |
| Full suite final `php vendor/bin/phpunit` | **PASS, 222 tests / 2.756 assertions**, 43,790 detik |
| Pint `--test` hanya 7 file PHP baru | PASS |
| `git diff --check` | PASS |
| Perbandingan raw bytes artefak V1 terhadap `git show HEAD:<path>` | PASS, 18 files identik |

Tambahan FASE A: **15 unit tests / 812 assertions**. Full suite meliputi regresi auth/RBAC,
settings/versioning, monitoring/chart/CSV, MQTT/dedup, humidity/BH1750, outbox/delivery,
staging/firmware readiness, serta command tetap blocked. Tes tidak membuktikan hardware/live IoT.

## Daftar lengkap file hasil FASE A (22)

File baru (20):

1. `app/Services/Firmware/V2/Contract.php`
2. `app/Services/Firmware/V2/DemoControlPreview.php`
3. `app/Services/Firmware/V2/LegacyAdapter.php`
4. `contracts/firmware/v2/contract-lock.json`
5. `contracts/firmware/v2/schemas/config.json`
6. `contracts/firmware/v2/schemas/light-command.json`
7. `contracts/firmware/v2/schemas/report.json`
8. `contracts/firmware/v2/schemas/ack.json`
9. `contracts/firmware/v2/schemas/display.json`
10. `contracts/firmware/v2/fixtures/config.json`
11. `contracts/firmware/v2/fixtures/light-command.json`
12. `contracts/firmware/v2/fixtures/report.json`
13. `contracts/firmware/v2/fixtures/ack.json`
14. `contracts/firmware/v2/fixtures/display.json`
15. `tests/Support/V2Fixtures.php`
16. `tests/Unit/V2ContractTest.php`
17. `tests/Unit/V2DemoControlPreviewTest.php`
18. `tests/Unit/V2LegacyAdapterTest.php`
19. `docs/firmware/POULTRIQ_FIRMWARE_CONTRACT_V2.md`
20. `POULTRIQ_PHASE8_4_A_CHECKPOINT.md`

File existing diperbarui (2):

21. `docs/firmware/POULTRIQ_FIRMWARE_CONTRACT_V1.md` — tautan additive V2.
22. `docs/firmware/POULTRIQ_FIRMWARE_CHANGELOG.md` — classification/before-after/acceptance.

`docs/POULTRIQ_PHASE8_4_SPEC.md` dan `docs/POULTRIQ_ASTRA_HIGH_PROMPTS.md` sudah untracked
sebelum pekerjaan dimulai; keduanya dipertahankan dan bukan file hasil perubahan agen.
Pekerjaan disiapkan di detached worktree `D:/FlutterProjects/smart-kandang-backend-phase8_4_a`
dan disalin ke workspace utama untuk tes/review; worktree dibiarkan tersedia, tanpa commit.

## Handoff dan batas bukti

Tidak ada file `firmware/`, Flutter, kredensial, `.env`, `config.local.h`, route, provider,
dispatcher, feature flag produksi, schema DB atau endpoint API yang diubah. Source baru
tidak di-bind ke production dispatcher dan tidak menerbitkan command. Dampak Flutter saat ini: nihil.

FASE B/C belum dikerjakan. Serialisasi snapshot pada unit test bukan NVS ESP32 nyata.
Validator ACK/report bukan receiver V2 dengan session/replay store. Anti-replay request-ID,
delivery ACK light, authenticated provisioning dan transactional outbox V2 tetap perlu implementasi.
Alert suhu/RH/gas, cooldown/recovery, offline notification dan push delivery baru tidak diklaim selesai.
Compile board, MQTT live, LCD fisik, relay/polaritas/beban dan push mobile belum diuji di FASE A.
Jangan mengaktifkan hardware berdasarkan checkpoint ini. Lanjut hanya pada fase yang diminta berikutnya.
