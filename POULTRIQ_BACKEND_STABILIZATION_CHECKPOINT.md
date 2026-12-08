# POULTRIQ backend stabilization checkpoint

Tanggal: 8 Desember 2026. Workspace `D:\FlutterProjects\smart-kandang-backend`, branch
`feat/phase8-4-abc-checkpoint`, baseline HEAD `eb87106`. Status dan diff awal bersih;
implementasi `bench_adc_v1` yang sudah ada dipertahankan. Tidak ada stage, commit,
push, deploy, akses VM, perubahan `.env`/kredensial/identitas, atau edit Flutter/firmware.

## Audit CURRENT / TARGET / GAP / RISK / DEPENDENCY / PROPOSED MIGRATION

| Bagian | Hasil |
|---|---|
| CURRENT | Laravel REST/Sanctum/RBAC, CAS settings, V1 ingest, V2/V2.1 isolated staging, bench ADC preview tersedia. Physical publication tetap terkunci. |
| TARGET | Settings tersimpan, alarm berdasarkan data sah, diagnosis waktu/data lengkap, pembacaan monitoring lebih ringan. |
| GAP terverifikasi | Heartbeat mengevaluasi ulang sensor lama; ADC 0 dianggap normal/LOW dan dapat membuat recovery palsu; GET gas memakai legacy warning walaupun bench aktif; notifikasi umum tidak menyertakan waktu event asal; kueri latest valid diulang. |
| RISK | Menyamakan offline/invalid dengan aman, menafsirkan notification created_at sebagai pengukuran baru, mengendurkan lima DHT, menyamakan ACK dengan GPIO/relay. |
| DEPENDENCY | Bukti request Flutter/VM, paket MQTT aktual, migrasi deployed, scheduler/worker, MariaDB EXPLAIN/latency, firmware authenticated manual acceptance. |
| PROPOSED MIGRATION | Tidak ada migrasi/indeks baru. Migrasi baseline bench/V2 tetap prasyarat; validasi MariaDB dan backup merupakan tugas operator sebelum rollout. |

## Temuan dan perubahan

1. `SettingsController`, Request, model/resource dan CAS sudah mendukung perubahan 500 ke 1500.
   Reproduksi lokal membuktikan PUT sukses, dua GET tetap 1500, token lama dicabut lalu token baru
   tetap membaca 1500, serta DB menyimpan nilai itu. Ini simulasi siklus otorisasi baru, bukan uji UI
   logout/login di HP. Min indoor 17 dan max indoor 31 juga tersimpan; tes existing melindungi merge
   notification preferences. Range threshold existing tetap integer **1..4095**; pembacaan ADC 0..4095
   adalah domain berbeda dan nilai **0 tidak membuktikan kondisi gas aman**. User read-only/outsider
   403, conflict 409, invalid 422, missing version 428 dan atomicity tetap berlaku.
2. Fresh 1041 ADC dengan legacy threshold 1500 menghasilkan normal; 1501 menghasilkan high-gas
   event sekali per transisi. Settings hanya monitoring/alert, tidak mengubah exhaust GPIO27.
   Penyebab save gagal di deployment **belum terverifikasi**: perlukan status/body PUT, GET berikutnya,
   expected/current config version dan migration status. Tidak mengeklaim bug Flutter/VM telah direproduksi.
3. Status MQTT offline/reconnect sekarang tidak memicu transisi sensor legacy. Device disconnect/reconnect
   tetap event tersendiri. Gas dari perangkat offline/unverified, zero, invalid, stale atau missing menjadi
   UNKNOWN; insiden aktif tidak dihapus dan tidak dibuat recovery palsu. Recovery memerlukan data valid.
   Offline berdasarkan status perangkat yang dipelihara ingest/scheduler; uptime scheduler tetap dependency.
4. Bench tetap tiga level berdasarkan baseline ADC tervalidasi, tiga sampel/30 detik konfirmasi,
   hysteresis/interlock/minimum-off/revisions/session/provenance dan physical lock. Zero sekarang UNKNOWN.
   Saat bench aktif, gas `condition=unknown`, `alert_policy=bench_adc_v1`, `legacy_alert_enabled=false`;
   `legacy_condition` hanya diagnostik. Hasil bench resmi tetap pada `bench_control.gas.classification`.
   Riwayat/insiden legacy tidak dihapus atau diberi recovery buatan saat pergantian policy.
5. Notifikasi umum kini menambahkan `occurred_at` dan nested `system_event` asli; `created_at`, IDs,
   pagination dan RBAC tidak berubah. Relasi dimuat eager, bukan kueri per notifikasi; relasi beda coop
   tidak diekspos. Event metadata baru memuat sample_at/evaluated_at/config_version/policy.
   Waktu kejadian event adalah waktu evaluasi server; sample_at adalah waktu sensor. created_at notifikasi
   adalah waktu pencatatan, **bukan bukti push diterima HP**. Histori lama tidak di-backfill.
6. Rantai audit: V1 sent_at -> readings.recorded_at/batch_key + mqtt_receipts.received_at -> evaluasi
   dan event occurred_at -> notification created_at -> REST -> Flutter. Duplicate message ID/payload,
   retained dan konflik timestamp tetap ditolak/didedup sesuai kontrak; sampel historis tidak membuat
   last_seen baru. Diagnosis insiden nyata masih perlu urutan timestamp/log deployment.
7. Agregasi kini memakai hasil newest row yang valid, menghindari lookup valid kedua pada jalur normal.
   Fallback last-valid tetap diagnostik ketika newest invalid/future. Indeks existing readings_sample_unique
   `(coop_id,sensor_identifier,sensor_type,recorded_at)` mendukung filter/latest, dan indeks event/notifikasi
   existing dipertahankan. Tidak menambah indeks berdasarkan dugaan tanpa EXPLAIN MariaDB.
8. Lima DHT tetap finite/range/fresh/satu device/satu timestamp/satu batch. Partial/inconsistent tidak
   menjadi average resmi. Tambahan `source_verified`, `last_sensor_at`, `data_age_seconds`, dan tiap kanal
   `latest_attempt_at`; missing/stale/invalid/valid_count/complete/batch_consistent/unavailable_reason tetap.
   Umur merujuk **attempt terbaru**, bukan jaminan seluruh batch lengkap. Schema 1 mempertahankan
   representasi historis; schema 2 dan evaluator alert mensyaratkan sumber ESP32 terdaftar.
   Serial Monitor lima angka belum membuktikan kelimanya masuk satu envelope MQTT/batch server.

## Latency dan instrumen

Tidak ada pengukuran VM maupun broker nyata. Pada fixture SQLite lokal yang sama, kueri snapshot
turun **30 -> 21** (30%). GET tetap sinkron dan bench preview masih dievaluasi di bawah lock;
tidak menggunakan cache lintas request yang dapat menyembunyikan revision atau freshness.
Event fan-out/queue/backlog dan repeated aggregate pada bench enrollment masih perlu profiling dengan
volume deployment. Tidak ada klaim masalah perceived 15-20 detik seluruhnya disebabkan backend.

Satu pass HTTP lokal, fixture kecil tanpa bench enrollment, full regression 83.93 detik:

| Endpoint setelah `/api/v1/` | Durasi ms | Kueri |
|---|---:|---:|
| coops/1/sensors/latest?schema_version=2 | 41.16 | 27 |
| coops/1/devices | 8.40 | 3 |
| coops/1/events | 10.80 | 2 |
| coops/1/lighting?schema_version=2 | 9.28 | 4 |
| coops/1/integration/v2/monitoring | 16.76 | 7 |
| coops/1/integration/v2/configuration | 4.62 | 3 |
| coops/1/integration/v2/deliveries | 4.95 | 2 |
| coops/1/integration/v2/notifications | 8.45 | 2 |
| notifications | 5.02 | 2 |

`MONITORING_TIMING_DIAGNOSTICS=true` adalah opsi environment proses operator; default OFF,
tidak mengedit `.env`. Respons GET terkait mendapat X-Monitoring-Duration-Ms; log hanya route template,
status, duration_ms dan completed_at. Ukuran ini bukan RTT klien/proxy atau percentile produksi.
MQTT log hanya outcome/duration_ms/received_at/transaction_returned_at/outer_transaction_level.
Pada worker tanpa transaksi luar, return transaksi mengikuti commit; dalam transaksi luar (misalnya
tes), return ini **bukan commit final**. mqtt_receipts.received_at sendiri ditulis sebelum commit.
Tidak mencatat token, body, query string, kredensial, key, payload/topic atau SQL.

## Kompatibilitas dan batas hardware

**Classification: NO_FIRMWARE_CHANGE** untuk perubahan implementasi ini. Wire/lock/schema V1/V2/V2.1
tidak diubah; seluruh host compatibility lulus. HTTP additive dengan koreksi semantik gas:

| Contoh sebelum | Sesudah |
|---|---|
| ADC 0 -> normal/LOW/recovery | raw diagnostik tetap 0, condition UNKNOWN; schema 2 value null/diagnostic_value 0; tidak recovery |
| Bench aktif, legacy GET warning | policy bench eksplisit, legacy alert nonaktif, bench classification terpisah |
| Notification hanya created_at | created_at tetap + original occurred_at/nested event |
| Partial DHT average null tanpa age | average tetap null + last_sensor_at/data_age_seconds |

V1 Online berarti konektivitas terdaftar, bukan V2 sesi siap. V2 masih membutuhkan sesi/boot/enrollment,
config applied dan feedback fresh; requested/acknowledged/gpio_reported terpisah, physical_verified=false.
POST lighting/commands legacy tetap **409**. V2.1 staging tidak mengizinkan broker produksi; manual
fisik memerlukan firmware authenticated compatible, satu otoritas AUTO, ACK/report dan acceptance.
BH1750 tetap lux; MQ135 ADC bukan NH3 ppm dan simulated ppm tetap terpisah.

Mapping referensi tidak diubah: heater25, cooling26, exhaust27, light32. ACTIVE-HIGH/local AUTO yang
dilaporkan pemilik bukan hasil uji sesi ini. Local demo: heater <28.5 / off >=29.5, cooling >=30.5 /
off <=29.5, light <50 / off >150. Backend bench existing: heater <=27 / off >=28.5, cooling >=30 /
off <=29. Keduanya **belum disamakan**; tidak mengubah kalibrasi atau mengklaim preview menerapkan
setpoint lokal. Backend min/max indoor 17/31 hanyalah contoh settings alert tersimpan.

## Hasil tes aktual

| Pemeriksaan | Hasil |
|---|---|
| `php artisan test` final, SQLite `:memory:` | **318 passed, 4591 assertions, 83.93s** |
| Reproduksi awal 8 kasus baru sebelum perbaikan | 3 pass / 5 fail; membuktikan gap, bukan hasil final |
| C++ native_runner/native_v2_runner/native_v21_runner compile Zig 0.14.1 C++17 + ArduinoJson 7.4.3 | Ketiganya exit 0 |
| `test_contract.py` dengan native_runner | 49 pass |
| `test_v2.py` dengan native_v2_runner | 12 pass |
| `test_v21.py` dengan native_v21_runner | 7 pass |
| `test_phase_e.py` HMAC dengan native_v21_runner | 4 pass |
| `php artisan firmware:contract-check` | 9 fixtures, 8 schemas verified; hardware approval=false |
| `php vendor/bin/pint --dirty --test` | passed |
| `git diff --check` | passed, tanpa output/error |

Log lokal ignored: `.runtime/backend-stabilization/full-final.log`, `reproduction.log`,
`targeted-final.log`, dan build-native*.log. Targeted-final merekam kegagalan fixture unik notifikasi
sebelum diperbaiki; acuan hasil akhir adalah full-final. PHP memakai 8.3.30.
Broker acceptance, MariaDB deployment, HP/FCM, ESP board compile/upload dan uji relay: **NOT TESTED**.
Format dan whitespace diverifikasi pada pemeriksaan penutup.

## File berubah (14)

- `app/Http/Controllers/Api/NotificationController.php`
- `app/Http/Resources/NotificationResource.php`
- `app/Http/Middleware/MonitoringTiming.php` (baru)
- `app/Services/AlertEvaluationService.php`
- `app/Services/Calibration/BenchEvaluator.php`
- `app/Services/Mqtt/TelemetryIngestor.php`
- `app/Services/SensorAggregationService.php`
- `bootstrap/app.php`
- `config/monitoring.php`
- `tests/Feature/BackendStabilizationTest.php` (baru, 11 tes)
- `tests/Feature/BenchCalibrationTest.php`
- `tests/Unit/BenchEvaluatorTest.php`
- `POULTRIQ_BACKEND_STABILIZATION_CHECKPOINT.md` (baru)
- `docs/POULTRIQ_BACKEND_STABILIZATION_VM_HANDOFF.md` (baru)

Handoff VM, rancangan lighting dan perintah commit/push manual ada di
[handoff operator](docs/POULTRIQ_BACKEND_STABILIZATION_VM_HANDOFF.md). Semua aktivitas operasional
tersebut belum dijalankan. Tidak diperlukan perubahan firmware untuk memanfaatkan metadata HTTP baru.
