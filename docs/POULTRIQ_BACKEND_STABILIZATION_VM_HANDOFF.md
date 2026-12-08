# Handoff stabilisasi backend ke operator VM

8 Desember 2026. Pendamping [checkpoint](../POULTRIQ_BACKEND_STABILIZATION_CHECKPOINT.md),
bukan bukti deployment atau izin mengaktifkan physical control. Arsitektur tetap:
**VM1 Mosquitto -> VM2 Laravel -> VM3 MariaDB**. Tidak ada akses VM pada pekerjaan ini.

## Prasyarat rollout oleh operator

1. Review diff/commit yang dipilih dan bandingkan versi terpasang; jangan menganggap push GitHub
   otomatis men-deploy VM. Simpan artefak release sebelumnya. Jangan mengubah IP, registry device,
   ACL/kredensial atau config transport untuk melewati gate.
2. Ambil backup database VM3 dan pastikan prosedur restore tersedia. Jalankan `php artisan migrate:status`
   di environment operator yang benar. Patch ini **tidak menambah migrasi**. Baseline memerlukan seluruh
   migrasi existing termasuk `2026_12_06_000001_create_bench_calibration_tables.php` dan V2/V2.1/Phase E.
   Jangan menjalankan rollback/fresh/reset untuk mengatasi tabel yang hilang.
3. Jika ada migrasi baseline tertinggal, validasi dahulu pada salinan MariaDB disposable dengan versi,
   SQL mode, timezone UTC, FK/unique/JSON yang sepadan. Terapkan hanya migrasi yang direview dalam
   maintenance window terpisah. Tes sesi ini menggunakan SQLite; MariaDB smoke/EXPLAIN **belum diuji**.
4. Deploy kode backend saja melalui prosedur tim. Source config menambah opsi timing default false.
   Refresh cache release (`php artisan config:clear`, lalu `php artisan config:cache`; refresh route/view
   cache mengikuti prosedur release existing). Jangan menyalin cache lokal yang berisi konfigurasi test.
5. Worker MQTT existing berumur panjang harus memuat kode baru: drain/restart melalui service manager
   existing pada maintenance window setelah memastikan replay/idempotency dan hak akses. Tidak ada
   nama service produksi yang diasumsikan di sini. Restart queue worker terkelola menggunakan
   `php artisan queue:restart` bila dipakai, dan muat ulang scheduler/worker long-running sesuai runtime.
   Jangan memulai worker signed staging atau publisher baru di produksi.
6. Pastikan scheduler existing `mqtt:check-devices` setiap menit berjalan: default offline_after_seconds
   120, sementara sensor stale_after_seconds 300. Perbedaan ini disengaja, tidak diubah. Bench live sample
   freshness 30 detik terpisah dari penyimpanan histori. Status DB Online dapat tertinggal jika scheduler mati.
7. Semua V2/live/physical gates tetap OFF; outbox blocked tetap blocked dan tidak didrain secara manual.
   Bench firmware delivery tetap unsupported. Tidak ada perubahan pada VM1 atau firmware dari patch ini.

## Acceptance API dan diagnosis lapangan

- Dengan Admin authorized, GET settings dan catat config_version. PUT ke
  `/api/v1/coops/{id}/settings` dengan expected_config_version terbaru, maximum_indoor_temperature
  existing dan gas_threshold 1500; pertahankan minimum/preference yang diperlukan. Contoh uji terisolasi:
  `{"expected_config_version":1,"minimum_indoor_temperature":17,"maximum_indoor_temperature":31,"gas_threshold":1500}`.
  Angka 1 adalah contoh revision, bukan nilai yang boleh di-hardcode. Verifikasi respons success, dua GET,
  login baru dan record DB. Range threshold 1..4095 integer. Jangan menampilkan token dalam laporan.
- Jika gagal, lampirkan HTTP status dan response body yang disanitasi. 403 = scope/role; 409 = CAS,
  reload dan reconcile; 422 = field validation; 428 = version belum disertakan. Jangan retry buta atau
  mengembalikan draft ke 500 tanpa menunjukkan error. 5xx perlu log exception/migration, jangan disimpulkan
  sebagai penolakan threshold. Bench active menonaktifkan rule gas legacy, bukan mengganti baseline ADC.
- Fresh 1041 dengan legacy threshold 1500 normal; fresh 1501 memicu satu transisi. Uji pada data disposable,
  jangan injeksi alarm palsu ke kandang live. High -> zero/offline/stale tetap UNKNOWN, bukan recovery;
  recovery hanya dengan bukti fresh valid. Historic event tidak dihapus atau diberi occurred_at baru.
- Untuk Indoor Unavailable, kumpulkan lima row identifier/device/recorded_at/batch_key, metadata
  valid_count/complete/batch_consistent/source_verified/unavailable_reason dan daftar missing/stale/invalid.
  Lima serial print terpisah bukan bukti batch MQTT yang coherent. Jangan membuat average partial resmi.
- Bandingkan UTC sensor recorded_at, server as_of, mqtt_receipts.received_at, event occurred_at/sample_at,
  notification created_at dan waktu receive Flutter. Periksa worker backlog/reconnect/retry; created_at
  notifikasi tidak membuktikan waktu pengiriman FCM. Push/HP tidak diuji di sesi ini.

## Timing opt-in dan rollback

`MONITORING_TIMING_DIAGNOSTICS=true` dapat diset operator pada environment proses staging/VM2 untuk
jendela profiling yang disetujui, lalu refresh config dan restart proses terkait. Jangan mengubah secret
atau gate lain. Default false dan `.env` proyek tidak diubah. Header X-Monitoring-Duration-Ms/log HTTP
mengukur runtime server setelah middleware masuk, bukan network RTT/proxy/client rendering. Log hanya
route template/status/duration/completed_at; tidak berisi body/query/token. Exceptional request yang tidak
menghasilkan response melalui middleware belum tercakup. Gunakan existing error logs yang disanitasi.

MQTT received_at adalah awal callback aplikasi, bukan awal publish sensor. transaction_returned_at sesudah
DB::transaction kembali; perhatikan outer_transaction_level=0 sebelum menganggapnya sesudah commit final.
Tidak ada timestamp commit presisi dari storage engine. Tambahan transaksi evaluasi/fan-out notifikasi
bersifat synchronous; profiling dengan populasi user/sensor nyata masih diperlukan.
Jangan menyimpulkan throughput/p95 produksi dari angka SQLite checkpoint. Periksa EXPLAIN dengan
parameter yang disanitasi; indeks existing melayani latest sensor/coop events/notification ownership.

Rollback: pilih artefak release sebelumnya yang direview, muat ulang config dan restart worker terkelola.
Tidak ada migrasi patch yang perlu di-down. Jangan menghapus tabel bench/outbox/receipts/event atau
mengembalikan snapshot DB tanpa rencana rekonsiliasi. Rollback kode juga mengembalikan bug zero/heartbeat;
operator harus menilai risiko alarm tersebut. Nonaktifkan timing setelah cukup bukti, tanpa membuka live gate.

## Manual Lighting: rancangan integrasi lanjutan, belum diimplementasikan

Classification **FIRMWARE_DECISION_REQUIRED**, kemudian **FIRMWARE_SYNC_REQUIRED** setelah disepakati.
Tidak ada perubahan wire/firmware dalam patch ini. Legacy `POST /lighting/commands` tetap 409.
V2.1 sudah memiliki scoped session/HMAC/boot/sequence/TTL, config ACK dan command ACK terpisah, tetapi
transport nyata dibatasi isolated staging loopback dan physical outputs false. Bench revision juga memblokir
delivery policy yang belum didukung firmware. Keberhasilan GPIO local AUTO bukan enrollment backend.

Rancangan yang harus disepakati bersama firmware:

1. Negosiasikan capability/version untuk mode **local AUTO** dengan manual override sementara.
   Existing V2 authority `backend_light` tidak boleh diam-diam dianggap kompatibel dengan demo local AUTO.
   Tentukan pemilik mode dan fallback; terbitkan schema additive/version baru bila semantik berubah.
2. Admin aktif, coop/device authorized memilih mode lewat transaksi CAS config_version/revision dan outbox.
   Applied config ACK diperlukan sebelum command manual. Persisted mode/draft tidak berarti relay berubah.
3. Manual ON/OFF memakai request UUID idempotent, current boot/session/device/coop/config version,
   sequence anti-replay dan TTL existing 1..30 detik; publish **non-retained**. HMAC mengikat topic/arah/
   retain policy/payload; broker TLS/per-device ACL wajib acceptance terpisah. QoS ACK bukan applied ACK.
4. Bedakan requested -> acknowledged accepted/rejected -> GPIO-reported current boot/config/fresh.
   ACK config tidak boleh melunasi ACK command. GPIO report juga tidak membuktikan fisik lampu; tanpa
   independent feedback, physical_verified tetap false. UI harus menampilkan pending/expired/unavailable.
5. Offline, reboot, expired session atau command: batalkan override; jangan mengirim ulang command lama
   sesudah reconnect. Kembali local AUTO hanya jika firmware memiliki konfigurasi sah dan sensor lux fresh,
   serta perilaku fail-safe tersebut disetujui hardware. Jika tidak, tampilkan unavailable dan jalankan
   fail-safe yang disahkan, bukan mengasumsikan ON/OFF aman. Konflik revision memerlukan reload.
6. Sebelum aktivasi terpisah: buktikan wiring/polaritas/boot states dan heater/cooling interlock, expiry
   tanpa backend, replay/reconnect, config NVS, clock, autentikasi dan feedback. Uji staged tanpa beban,
   kemudian acceptance hardware resmi. Task ini tidak menjalankan salah satu aktivasi tersebut.

BH1750 tetap monitored dalam lux dan tidak diubah menjadi ADC. Backend alert min/max indoor serta
gas_threshold tidak mengubah ESP32 AUTO calibration. Bedakan juga bench backend thermal preview dengan
demo calibration yang dilaporkan pemilik; lihat checkpoint untuk nilai keduanya.

## Perintah Git manual (belum dijalankan)

Branch saat ini bukan dev: `feat/phase8-4-abc-checkpoint`. Perintah di bawah menyertakan seluruh ancestry
HEAD pada push ke dev. Review history origin/dev dahulu; jika ada divergence atau commit lain yang tidak
diinginkan, berhenti dan rencanakan integrasi, **jangan force push**. Jangan menyertakan perubahan tim baru
tanpa review. Dari PowerShell workspace backend:

```powershell
git status --short
git diff --check
git diff
git add -- app/Http/Controllers/Api/NotificationController.php app/Http/Resources/NotificationResource.php app/Http/Middleware/MonitoringTiming.php app/Services/AlertEvaluationService.php app/Services/Calibration/BenchEvaluator.php app/Services/Mqtt/TelemetryIngestor.php app/Services/SensorAggregationService.php bootstrap/app.php config/monitoring.php tests/Feature/BackendStabilizationTest.php tests/Feature/BenchCalibrationTest.php tests/Unit/BenchEvaluatorTest.php POULTRIQ_BACKEND_STABILIZATION_CHECKPOINT.md docs/POULTRIQ_BACKEND_STABILIZATION_VM_HANDOFF.md
git diff --cached --check
git diff --cached
git commit -m "Fix monitoring gas lifecycle and add backend diagnostics"
git fetch origin
git log --oneline --left-right origin/dev...HEAD
git diff --stat origin/dev...HEAD
git merge-base --is-ancestor origin/dev HEAD
# Lanjut hanya bila exit code sebelumnya 0 dan semua ancestry sudah direview.
git push --dry-run origin HEAD:dev
# Setelah output dry-run disetujui oleh pemilik:
git push origin HEAD:dev
```

Tidak ada perintah di blok ini yang dijalankan oleh agen. Push tidak menggantikan rollout/acceptance VM.
