# Poultriq — checkpoint kalibrasi backend bench ADC v1

Tanggal: 6 Desember 2026. Workspace: `D:\FlutterProjects\smart-kandang-backend`.
Baseline pekerjaan: branch `feat/phase8-4-abc-checkpoint`, HEAD `38aa7ab`; working tree awal bersih.
Tidak ada commit, stage, push, deploy, perubahan `.env`, kredensial, jaringan, identitas perangkat, Flutter atau source firmware.

## Audit CURRENT / TARGET / GAP / RISK / DEPENDENCY / PROPOSED MIGRATION

| Aspek | Temuan dan keputusan |
| --- | --- |
| CURRENT | Phase E memakai sesi V2.1, transport HMAC, ACK dan reported state terpisah; V1 telemetry, konfigurasi V2 dan `simulated_nh3_ppm` sudah memiliki kontrak. Agregasi lima DHT22, provenance BH1750, event dan preferensi notifikasi dipakai kembali. |
| TARGET | Kalibrasi suhu baru, klasifikasi ADC relatif terhadap baseline operator, konfirmasi 3 sampel/30 detik, minimum OFF 60 detik, maksimum satu beban. |
| GAP | Wire V2/V2.1 dan evaluator Arduino belum menyatakan kebijakan ADC/batas daya ini. Backend tidak boleh menyatakan firmware telah menerapkannya. |
| RISK | Mengganti arti ppm, membuat baseline default, menganggap intent sebagai relay aktif, atau meneruskan command lampu lama akan memberi hasil yang menyesatkan. |
| DEPENDENCY | Lima pembacaan satu batch, allowlist sensor/perangkat, receipt ingest, BH1750 terverifikasi, konfigurasi ACK pada boot aktif, sesi V2.1 fresh, dan batas staging yang sudah ada. |
| PROPOSED MIGRATION / IMPLEMENTED | Opt-in policy backend `bench_adc_v1`, dua tabel tambahan, API tambahan, field monitoring tambahan. Tidak mengubah kontrak MQTT lama. Pengiriman lampu lama diblokir khusus kandang opt-in. |

## Kebijakan yang diimplementasikan

- Ruang lingkup: miniatur eksperimental tanpa ayam hidup, **preview backend**, bukan otoritas relay fisik.
- Heater GPIO25: ON pada rata-rata indoor <=27°C; OFF >=28,5°C; di antaranya pertahankan demand valid.
- Cooling GPIO26: ON >=30°C; OFF <=29°C; di antaranya pertahankan demand valid. Heater dan cooling tidak boleh terpilih bersamaan.
- Temperatur hanya dari lima DHT22 valid, coherent/satu batch, unit Celsius, perangkat ESP32 terikat, allowlist dan receipt MQTT yang sesuai.
- Light GPIO32: AUTO ON lux <50, OFF lux >150; batas inklusif 50–150 mempertahankan demand valid; jika belum ada state valid, UNKNOWN. Nilai min/max wajib disimpan eksplisit dan dapat dikonfigurasi.
- Intent MANUAL Admin yang masih sah, sesuai boot/config/scope/TTL, mendapat prioritas atas AUTO. Ini tidak melewati batas daya atau cooldown dan tidak berarti GPIO ON. Intent kedaluwarsa/dicabut tidak dipakai.
- Exhaust GPIO27: ON pada HIGH terkonfirmasi; OFF pada LOW terkonfirmasi; MEDIUM mempertahankan demand valid sebelumnya, atau UNKNOWN jika belum pernah ada.
- Sensor transition perlu >=3 ID batch berbeda, timestamp maju, dan rentang >=30 detik. Sampel maksimal berumur 30 detik; jeda antarsampel >30 detik memerlukan konfirmasi ulang. Polling berulang tidak menambah hitungan. Sampel sebelum konteks/revisi/boot baru tidak dihitung.
- Minimum OFF 60 detik, termasuk awal konteks/reboot/revisi dan setelah preemption/fault. Cooldown dihitung dari **jadwal simulasi**, bukan bukti relay fisik.
- Prioritas: exhaust > heater/cooling > light; maksimum satu `scheduled_preview=true`. Pemenang yang menunggu cooldown tetap menahan beban prioritas lebih rendah.
- `requested` true/false/null, `deferred`, `deferred_reason`, `scheduled_preview`, `applied=null`, `physical_verified=false` dibedakan. `status` dapat requested/deferred/unknown; tidak ada applied fisik yang difabrikasi.
- Session offline/expired, config expired/corrupt, reboot, tidak ada ACK config pada boot aktif, atau batas transport tidak sah menghasilkan preview tidak siap. Sensor rusak membatalkan demand sensor terkait. UNKNOWN tidak menghasilkan recovery palsu.

## MQ135 ADC dan baseline

ADC 0–4095, identifier `gas_adc`, unit `adc`; **tidak ada konversi ADC ke NH3 ppm**.

| ADC / baseline | Klasifikasi setelah konfirmasi |
| --- | --- |
| <1,10 | LOW |
| >=1,10 dan <1,20 | MEDIUM |
| >=1,20 | HIGH |

Baseline harus >0 dan <=4095, diukur serta dikonfirmasi operator. Metadata: waktu ukur tidak future, jumlah sampel >=3, referensi catatan pengukuran, unit, identifier sensor, arah respons; revisi menyimpan Admin konfirmasi, perangkat dan kandang. Tidak ada baseline universal, default, atau backfill. Angka 1000 dalam tes hanya fixture sintetis.

Hanya `response_direction=increasing` terverifikasi yang mendukung rumus ini. `unknown`/`decreasing` disimpan sebagai informasi tetapi memblokir kontrol gas. Baseline null, input tidak sah, sumber/unit salah, stale, atau konfirmasi belum cukup menghasilkan UNKNOWN. Baseline non-null memerlukan boolean JSON `confirmed=true`; backend memvalidasi metadata, bukan membuktikan eksperimen operator secara fisik.

Event menggunakan envelope existing `phase8_4_v2_abnormal`/`phase8_4_v2_recovery`: MEDIUM warning, HIGH critical, kembali LOW info/recovery. Metadata memuat `policy=bench_adc_v1`, unit adc, source gas, signal `bench_adc:{device_id}:gas`, revisi dan rasio. ID event tersimpan dan state transition mencegah pengulangan saat polling. UNKNOWN tidak menutup insiden. Preferensi notifikasi existing tetap dihormati. Tidak ada klaim push/FCM atau bunyi HP diuji.

## API, konfigurasi, migrasi dan batas kompatibilitas

- GET/PUT `/api/v1/coops/{coop}/calibration/bench`: GET sesuai scope akses; PUT hanya Admin aktif yang berhak. CAS `expected_revision` mencegah overwrite, konflik 409. Revisi immutable; TTL 60–86400 detik. Field asing ditolak.
- GET sensors/latest schema 1 maupun 2 menambah `bench_control` hanya jika ada revisi; monitoring V2 menambah `data.bench_control` nullable. Field lama tetap. Riwayat, chart, CSV dan data legacy tidak diartikan ulang.
- Tanpa opt-in, perilaku legacy tetap. Saat opt-in, hanya alert ambang gas legacy diganti klasifikasi ADC baru; alert suhu dan fitur lain tetap. `enabled=false` eksplisit mengembalikan jalur legacy, bukan mengaktifkan gate live.
- Revisi rusak atau expired tidak diam-diam mengembalikan publisher lampu legacy. Command lama pada scope opt-in diblokir `bench_policy_firmware_unsupported`; validasi ulang saat transport tetap menolak bypass. Tidak dibuat konfigurasi MQTT baru dari policy ini.
- Evaluasi dipanggil jalur alert/ingestion existing, monitoring, serta `integration:v2-sweep` existing. Batas `Boundary::simulation()` (tes SQLite in-memory) atau `Preflight::enabled()` staging tetap diperlukan. Pada gate default OFF, preview menunjukkan UNKNOWN/tidak siap.
- Migrasi `2026_12_06_000001_create_bench_calibration_tables.php` membuat `bench_calibration_revisions` dan `bench_control_states`. Tidak menyentuh/backfill nilai legacy. Hanya dijalankan pada database SQLite terisolasi oleh tes, **belum pada database aplikasi/VM**.
- Deployment kelak memerlukan migrasi sebelum code path baru dipakai. Rollback migrasi menghapus dua tabel baru; ekspor riwayat kalibrasi lebih dahulu bila dibutuhkan. Kembalikan kode bersamaan saat rollback agar tidak mengakses tabel yang sudah tidak ada. Tidak ada instruksi menjalankan migrasi produksi dalam sesi ini.

Contoh template PUT (ganti placeholder dengan ID/waktu/data pengukuran aktual; ini bukan payload siap kirim):

```json
{
  "policy": "bench_adc_v1",
  "enabled": true,
  "device_id": "<ID database ESP32 milik kandang; integer>",
  "expected_revision": 0,
  "ttl_seconds": 3600,
  "min_lux": 50,
  "max_lux": 150,
  "gas_calibration": {
    "baseline_adc": "<hasil pengukuran operator; number>",
    "unit": "adc",
    "sensor_identifier": "gas_adc",
    "response_direction": "increasing",
    "confirmed": true,
    "measured_at": "<timestamp pengukuran ISO8601>",
    "sample_count": "<jumlah sampel aktual; integer >=3>",
    "reference": "<referensi bukti baseline dan verifikasi arah respons>"
  }
}
```

`gas_calibration=null` dapat disimpan untuk konfigurasi tanpa baseline; gas tetap UNKNOWN. Jangan mengisi `increasing` atau konfirmasi sebelum pengukuran dilakukan.

## Klasifikasi perubahan device-facing dan before/after

**FIRMWARE_SYNC_REQUIRED sebelum aktivasi kebijakan pada perangkat.** Source firmware dan kontrak V1/V2/V2.1 tidak diubah. Artefak baru `contracts/policies/bench-adc-v1.json` adalah spesifikasi policy backend, bukan schema wire MQTT yang diklaim didukung ESP32.

- Before: V2 `gas.source=simulated_nh3_ppm` tetap bermakna simulasi ppm. After: field lama tetap sama; tambahan `bench_control.gas` dapat berisi `{"classification":"HIGH","unit":"adc","measurement_origin":"sensor","calibrated_nh3":false}` dengan policy terpisah.
- Before: command lampu V2 dapat menuju dispatcher staging yang sudah digate. After (hanya opt-in): intent manual tetap dapat dibaca; pengiriman diblokir hingga firmware mendukung policy, dengan `requested=true`, `deferred=true/false`, `applied=null`.
- Indoor Arduino masih membutuhkan evaluator ADC/histeresis/timing/batas satu beban, baseline/revisi dalam NVS, capability negotiation, ACK/report policy baru dan acceptance sesi sebelum wire tambahan dirancang/diaktifkan. GPIO target 25/26/27/32 tetap; tidak ada pengubahan pin atau bypass lock.
- Outdoor AHT20/BH1750 dan MQTT/LCD lama tetap. Jika klasifikasi ADC baru kelak ditampilkan LCD, perlu field display additive berunit ADC dan UNKNOWN saat stale; jangan menampilkan ADC sebagai ppm. Tidak ada perubahan Outdoor yang diperlukan untuk mempertahankan telemetry existing.

## Verifikasi aktual

- `php artisan test --filter=Bench`: **26 PASS, 1.143 assertions**, 5,60 detik pada run final terarah.
- Regresi penuh FINAL setelah pengamanan konfigurasi JSON scalar: `php artisan test` **306 PASS, 4.473 assertions**, 45,23 detik, exit 0; tanpa skip. Termasuk seluruh 26 kasus bench.
- Runner host V1, V2 dan V2.1 dikompilasi ulang dari source saat ini dengan Zig 0.14.1 / C++17 / ArduinoJson dari toolchain lokal: ketiganya exit 0.
- `python firmware/tests/test_contract.py --runner .runtime/bench-calibration/native_runner.exe`: **49 PASS**.
- `python firmware/tests/test_v2.py --runner .runtime/bench-calibration/native_v2_runner.exe`: **12 PASS**.
- `python firmware/tests/test_v21.py --runner .runtime/bench-calibration/native_v21_runner.exe`: **7 PASS**.
- `python firmware/tests/test_phase_e.py --runner .runtime/bench-calibration/native_v21_runner.exe`: **4 PASS**, framing/signature HMAC, tamper/reflection/scope dan locked vectors.
- `php artisan firmware:contract-check`: **9 fixtures dan 8 schemas verified**, hardware approval=false.
- `php vendor/bin/pint --dirty --test`: PASS. `git diff --check`: PASS.
- Migrasi up/down SQLite terisolasi, auth/scope/CAS, replay/freshness, interlock/cooldown/prioritas, event dedup/recovery/preferences dan invalid metadata dicakup tes. Konfigurasi JSON scalar juga dinormalisasi menjadi invalid/UNKNOWN agar tidak menghasilkan HTTP 500 atau membuka publisher legacy.
- Log lokal (ignored): `.runtime/bench-calibration/`.

## Blocker dan bagian belum diimplementasikan

- Firmware belum mendukung policy ini; tidak ada publish policy, ACK policy baru, GPIO write, atau feedback fisik baru. Backend preview tidak menjamin jumlah beban fisik yang menyala.
- Operator perlu mengukur baseline serta membuktikan arah respons MQ135, provenance sensor, timing dan freshness operasional. Tidak ada kalibrasi NH3 reference gas.
- Relay ACTIVE-HIGH, 12V DC, adaptor 12V 3A dan LM2596 mengikuti laporan pemilik. Uji beban individual dilaporkan pemilik, **tidak diulang atau diverifikasi agen**. Beban gabungan/startup current, drop tegangan, termal dan suplai 5V belum diterima. Concurrent load tetap tidak diaktifkan.
- Continuous automatic operation membutuhkan firmware sinkron, penerimaan kelistrikan, baseline sah, worker/scheduler berjalan, sesi/ACK fresh, validitas konfigurasi serta broker/ACL/signature acceptance terisolasi. Tidak ada gate baru untuk melewati pembatas Phase E.
- MQTT broker nyata, hardware relay, compile board, MySQL migrasi, pengujian suara/getaran Flutter/FCM: **NOT TESTED dalam sesi ini**. Pengujian host tidak membuktikan hasil tersebut.

## File berubah

Baru:

- `app/Http/Controllers/Api/BenchCalibrationController.php`
- `app/Services/Calibration/BenchConfiguration.php`
- `app/Services/Calibration/BenchControl.php`
- `app/Services/Calibration/BenchEvaluator.php`
- `contracts/policies/bench-adc-v1.json`
- `database/migrations/2026_12_06_000001_create_bench_calibration_tables.php`
- `tests/Feature/BenchCalibrationTest.php`
- `tests/Unit/BenchEvaluatorTest.php`
- `POULTRIQ_CALIBRATION_CHECKPOINT.md`

Diubah:

- `app/Http/Controllers/Api/IntegrationV2Controller.php`
- `app/Http/Controllers/Api/SensorController.php`
- `app/Services/AlertEvaluationService.php`
- `app/Services/Integration/V2/Dispatcher.php`
- `app/Services/Integration/V2/Lighting.php`
- `routes/api.php`
- `routes/console.php`

## Perintah manual Git — tidak dijalankan agen

Periksa isi commit: branch aktif adalah feature branch, sehingga `HEAD:dev` juga dapat membawa commit terdahulu di branch ini. Jangan gunakan force; jika remote lebih maju atau push ditolak, berhenti untuk review integrasi terpisah.

```powershell
Set-Location D:\FlutterProjects\smart-kandang-backend
git status --short
git diff --check
git add -- app/Http/Controllers/Api/BenchCalibrationController.php app/Services/Calibration/BenchConfiguration.php app/Services/Calibration/BenchControl.php app/Services/Calibration/BenchEvaluator.php contracts/policies/bench-adc-v1.json database/migrations/2026_12_06_000001_create_bench_calibration_tables.php tests/Feature/BenchCalibrationTest.php tests/Unit/BenchEvaluatorTest.php POULTRIQ_CALIBRATION_CHECKPOINT.md app/Http/Controllers/Api/IntegrationV2Controller.php app/Http/Controllers/Api/SensorController.php app/Services/AlertEvaluationService.php app/Services/Integration/V2/Dispatcher.php app/Services/Integration/V2/Lighting.php routes/api.php routes/console.php
git diff --cached --stat
git commit -m "Add versioned bench ADC calibration and safe control preview"
git fetch origin
git log --oneline --left-right origin/dev...HEAD
git push --dry-run origin HEAD:dev
git push origin HEAD:dev
```
