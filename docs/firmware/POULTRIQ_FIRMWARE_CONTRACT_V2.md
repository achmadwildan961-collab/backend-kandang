# Poultriq Firmware Contract V2 — FASE A / STAGING PROPOSAL

Tanggal: 1 Desember 2026. Package `2.0.0-staging-proposal.1`, wire `schema_version=2`,
`contract=phase8_4_demo_v2`. Baseline source `26cd1f6`. Target: [Phase 8.4](../POULTRIQ_PHASE8_4_SPEC.md).
**Demo tanpa hewan hidup. Tidak ada izin output relay, publisher V2, atau klaim feedback fisik.**
Angka ambang adalah konstanta demonstrasi rekayasa, bukan setpoint aman peternakan.

## Audit CURRENT / TARGET / GAP / RISK / DEPENDENCY / PROPOSED MIGRATION

| Aspek | Temuan FASE A |
| --- | --- |
| CURRENT | `MqttSubscriber` hanya telemetry/status V1; `PayloadValidator` menolak field envelope tambahan. `ControlEngine` menggunakan heating_lamp/lighting_lamp dan dua ventilation fans dengan demand gabungan suhu/gas. `StagingIngress` Phase 8.3 mempunyai boundary session/ACK/report V1 terautentikasi; bukan subscriber produksi. Command publik tetap 409. Firmware indoor tidak memiliki driver relay. |
| TARGET | V2 memisahkan heater/light/cooling_fan/exhaust_fan, histeresis eksplisit dan simulated NH3. ESP32 menjadi satu otoritas suhu/exhaust; backend menghitung light dari outdoor lux atau manual Admin. |
| GAP | Belum ada parser firmware V2, NVS V2, subscriber/publisher/outbox V2, UI V2 atau hardware acceptance. FASE A hanya kontrak dan model referensi murni PHP. |
| RISK | Perubahan peran kipas/GPIO, salah konversi ADC ke ppm/lux, stale demand dianggap status relay, dua pengendali otomatis bersaing. |
| DEPENDENCY | Tim firmware/hardware menyetujui pin, polaritas, catu daya, interlock heater/exhaust, minimum runtime, clock, ACL/TLS, session enrollment dan TTL. |
| PROPOSED MIGRATION | Tambah namespace/schema V2 dan adapter read-only; pertahankan seluruh storage, API dan MQTT V1. Tidak ada migration DB, backfill, rename, atau aktivasi transport. |

## Kompatibilitas dan klasifikasi

- **NO_FIRMWARE_CHANGE**: telemetry/status V1, REST settings, lighting schema 1/2, chart/CSV,
  RBAC, config domains/version V1, endpoint command 409, serta gate produksi tetap sama.
  [Kontrak V1](POULTRIQ_FIRMWARE_CONTRACT_V1.md) dan lock/schema/fixture V1 tidak diganti.
- **FIRMWARE_DECISION_REQUIRED**: namespace V2, peran/GPIO baru, hysteresis demo,
  TTL/offline policy dan single-authority yang dijelaskan di sini. Proposal belum disahkan perangkat.
- **FIRMWARE_SYNC_REQUIRED** setelah keputusan diterima: parser V2, NVS version/hash,
  state machine dan ACK/report harus disamakan pada FASE B/C, bukan dalam FASE A.

Before telemetry: `P/telemetry` dengan `message_id/sent_at/readings`. After: **identik**;
tidak menambahkan schema_version, boot_id, simulated_nh3_ppm atau aggregate buatan ke envelope V1.
Lima humidity tetap independen dari lima temperatur. MQ135 tetap `gas_adc`, unit `adc`.
BH1750 tetap `outdoor_light_lux`, unit `lux`; outdoor ADC legacy tidak dikonversi.

Before config/report: `contracts/firmware/fixtures/config-operational.json` dan `report.json`.
After proposal: `contracts/firmware/v2/fixtures/config.json` dan `report.json`.
Before light: draft `lighting_lamp` internal/blocked tanpa topic set aktif.
After proposal: `v2/fixtures/light-command.json`; tidak mengaktifkan endpoint atau publisher.
Before LCD/ACK: fixture V1 `display.json`/`ack.json`; after: fixture V2 bernama sama di folder V2.

## Identitas, peran dan GPIO target

Revisi PCB V2.1 (2 Desember 2026): mapping di bawah mengikuti laporan PCB terbaru.
Schema/fixture/lock V2 tetap utuh. Extension session/ACK ada di
`contracts/firmware/v2_1` dan [catatan implementasi V2.1](POULTRIQ_V2_1_CHANGESET1.md).

Identitas historis tetap coop 1, `ESP32_DEVICE_A` indoor ESP32, `ESP32_DEVICE_B` outdoor
NodeMCU ESP8266. Contoh identitas bukan provisioning otomatis; jangan mengganti registry.

| V2 | Kompatibilitas V1 | GPIO target SPEC | Status |
| --- | --- | --- | --- |
| heater | heating_lamp | 25 | Nama semantik dapat diadaptasi; wiring/polaritas belum verified |
| light | lighting_lamp | 32 | Penerangan; PCB terlapor, polaritas belum diverifikasi |
| cooling_fan | ventilation_fan_1 **atau** ventilation_fan_2 | 26 | Harus mapping peran yang diverifikasi manusia |
| exhaust_fan | Kipas legacy lainnya | 27 | Tidak boleh mengasumsikan nomor kipas menentukan peran |

`LegacyAdapter::states()` menghasilkan kedua fan `null` tanpa mapping eksplisit yang bijektif.
Adapter mempertahankan payload legacy, hanya bool/null, dan tidak menyatakan physical_verified.
`LegacyAdapter::settings()` mempertahankan kedua domain/versi/nilai asli dan mengembalikan
`v2_configuration=null`, `requires_explicit_v2_configuration`. Minimum indoor/outdoor lama
tidak menentukan empat ambang histeresis; gas ADC tidak menentukan simulated ppm. Nilai demo
hanya berasal dari fixture/config V2 yang dipilih eksplisit, tidak pernah dibackfill ke DB.

DHT22 target GPIO16/17/18/21/23; MQ135 GPIO34 ADC1. Outdoor terlapor SDA D1/GPIO5, SCL D2/GPIO4,
AHT20 0x38, BH1750 target 0x23 (varian ADDR 0x5C perlu verifikasi). LCD 16x2/alamat aktual
dan semua sambungan perlu acceptance; tidak ada perubahan firmware/GPIO pada fase ini.

## Transport proposal dan envelope

`P = smart-kandang/coops/{coop_id}/devices/{device_identifier}`. QoS 1, exact-topic ACL,
identity dari trusted registry/session; payload identity saja tidak membuktikan autentikasi.
Jangan bind adapter ini ke dispatcher, membuka wildcard session router, atau mendrain blocked outbox.

| Suffix setelah P | Arah / board | Retained | Fixture/schema V2 |
| --- | --- | --- | --- |
| /integration/v2/config/threshold | backend ke ESP32 | true hanya snapshot valid + authorization | config.json |
| /integration/v2/actuator/set | backend ke ESP32, hanya light | false | light-command.json |
| /integration/v2/actuator/status | ESP32 ke backend | false | report.json |
| /integration/v2/ack | ESP32 ke backend, ACK konfigurasi | false | ack.json |
| /integration/v2/display | backend ke NodeMCU | false | display.json |

Semua schema strict: field tambahan ditolak; JSON numeric finite, bool bukan 0/1/string,
coop/version/sequence integer 1..2147483647, identifier case-sensitive 1..100 karakter,
ID message/request/boot UUID. Waktu V2 UTC **whole seconds**, kalender valid, rentang
1970-01-01T00:00:01Z..2038-01-19T03:14:07Z. V1 fractional timestamps tetap didukung V1.
Schema/fixture/lock V2 berada di `contracts/firmware/v2`; tidak memperluas parser V1.

Config memuat kind=configuration, message_id, config_version, settings, generated_at,
expires_at, payload_hash. SHA256 memakai `CanonicalPayload` existing tanpa payload_hash,
bukan klaim standar canonical JSON lintas runtime. Firmware harus menguji byte/float vectors.
UUID config V2 berbeda dari message ID SHA256 V1; versi terpisah, tidak mengganti V1 in-place.

Settings wajib eksplisit: profile=broiler_100g_demo_no_animals; temperature_unit=celsius;
heater_on/off, cooling_on/off; gas_source=simulated_nh3_ppm, gas_unit=ppm,
max_gas_simulated, exhaust_off_simulated, critical_gas_simulated; min_lux/max_lux,
light_unit=lux, lighting_mode=auto/manual, freshness_seconds, physical_outputs_enabled=false.
Validasi `heater_on < heater_off <= cooling_off < cooling_on`,
`exhaust_off_simulated < max_gas_simulated < critical_gas_simulated`, `min_lux < max_lux`.
Range schema adalah domain validasi, bukan safety threshold. Tidak ada alias min_temp/max_temp
yang ambigu. Config hidup maksimal 3600 detik; command/display maksimal 30 detik.

## Model referensi empat demand

| Demand | ON | OFF | Di antara/batas lain |
| --- | --- | --- | --- |
| heater | mean indoor <=27.5 C | >=28 C | hold state valid |
| cooling_fan | mean indoor >=28.5 C | <=28 C | hold state valid |
| exhaust_fan | **injected simulated NH3** >=10 ppm | <=8 ppm | hold state valid |
| light (auto) | BH1750 outdoor lux <50 | >150 | 50..150 inklusif hold |

`DemoControlPreview` hanya model referensi, tidak pengendali backend yang bersaing dengan edge.
Output selalu demo_only=true, automation_enabled=false, physical_commands_enabled=false,
actuator_commands=null, reported_states seluruhnya null, physical_verified=false.
Tidak ada event/DB/network/FCM/GPIO side effect. Exhaust tidak mengaktifkan cooling;
thermal tidak mematikan exhaust. Heater dan cooling tidak pernah true bersamaan. Kombinasi
heater/exhaust hanya demand simulasi; interlock fisiknya belum diputuskan.

Input PHP adalah DTO **internal**, bukan wire baru: `now` epoch seconds, boot_id, online,
temperatures (lima row), simulated_nh3, light. Row menyertakan coop_id, device_identifier,
recorded_at epoch seconds, unit, value; temperatur juga sensor_identifier dan batch_key.
Tepat indoor_dht22_1..5, finite -40..80, device/coop/timestamp/batch sama diperlukan;
temp_avg dari caller tidak digunakan. Outdoor temperature tidak pernah dipakai untuk kontrol.
Gas memerlukan source=simulated_nh3_ppm/unit=ppm; MQ135/adc ditolak.
Light memerlukan source=BH1750, measurement_version=bh1750_lux_v1, registered-context outdoor.
Context identity dipasok caller tepercaya; model murni ini tidak membuktikan registry atau ACL.

Fresh bila `recorded_at <= now < recorded_at + freshness_seconds` (fixture 30 detik).
Invalid/null/NaN/infinite/string/bool/missing/partial/future/stale mengembalikan null pada domain
terkait dan fault; tidak mempertahankan ON lama. Fault temperatur tidak membatalkan valid
simulated exhaust. Offline/MQTT disconnect (online=false), config invalid/future/expired
membuat semua demand unknown. Unknown bukan instruksi mematikan relay fisik.

Memory hanya hasil evaluasi tepercaya: config snapshot/hash/version, boot, evaluated_at,
states dan timestamp terakhir per domain. Sample lebih tua dari watermark ditolak walaupun
masih dalam freshness window; watermark tetap dipertahankan ketika fault. Hold hanya boot/config identik dan memory fresh; reboot/config/mode berubah mereset
hold ke unknown. Setelah reboot, config masih harus valid dan sensor fresh; di crossing threshold
model boleh menghitung demand baru, tetapi tanpa output fisik. State ON tidak dipulihkan dari NVS.
Snapshot config diserialisasi/dimuat ulang dalam unit test; ini **bukan** tes NVS hardware.
Versi sama+hash sama duplicate; versi turun, versi sama+hash beda, hash rusak, reuse message ID
untuk versi baru ditolak. Version watermark tidak dibuang ketika offline/fault.

Manual light mengalahkan lux hanya saat mode manual, bool command valid, scope/config_version/
boot cocok, generated_at<=now<expires_at, retained=false dan trusted authorization Admin=true.
Tidak ada flag admin di JSON. Tanpa command valid hasil unknown, tidak fallback auto atau
menahan command kedaluwarsa. Kembali auto memerlukan config baru dan lux fresh; state manual
tidak dipinjam untuk hold auto. Auto mengabaikan command manual. Pengecekan Admin aktif,
coop policy, request-ID collision/replay store, sequence pengiriman dan delivery ACK light nyata
harus diimplementasikan pada FASE C; evaluator bukan jalur command yang terautentikasi.

## ACK/report, LCD dan lifecycle target berikutnya

ACK V2 di fixture adalah **configuration ACK**: configuration_message_id, config_version,
payload_hash, status acknowledged/applied/rejected plus common boot/sequence/sent_at/scope.
Applied hanya sesudah valid config disimpan atomik dan diverifikasi NVS; broker PUBACK tidak cukup.
Report V2 memuat empat nama canonical, bool/null, feedback_kind=gpio saja. Report tidak
mengonfirmasi physical feedback. Sequence monoton lintas ACK/report per authenticated boot,
dedup message ID, retired boot rejection, hash/version/expiry match tetap wajib pada receiver FASE C.
Unit validator FASE A memeriksa shape/calendar; tidak mengklaim session/replay persistence receiver.

Display V2 scoped ke outdoor, kind=display, temperatures.indoor/outdoor berisi value/unit/status/
recorded_at; fresh perlu nilai+waktu valid umur <30 detik; nonfresh value=null. NodeMCU target
menampilkan `IN:28.0 OUT:27.5` sekaligus; null/expired menjadi `--`. Tidak ada publisher/layout
firmware baru di FASE A. Display harus expire juga ketika perangkat tidak menerima pesan baru.

FASE C memakai transaksi settings+outbox, publish setelah commit, retry payload immutable,
idempotency per scope/version/request. Status target unsupported/blocked/staged/published/
acknowledged/applied/failed/expired harus dibedakan; tidak ada endpoint/status API baru pada FASE A.
Operational dan lighting V1 tetap independent versions; snapshot V2 nantinya mempunyai versi
sendiri, bukan menyalin max(version) dari dua domain. Session enrollment V2, light delivery ACK,
dan provisioning authority perlu kontrak lanjutan sebelum transport diaktifkan.
Alert suhu/RH/gas critical, sustained 30s, cooldown/recovery, notifikasi offline dan push delivery
adalah pekerjaan FASE C; evaluator ini tidak mengklaim telah mengimplementasikan alert tersebut.

## Validasi offline dan exit gate A

`php vendor/bin/phpunit --filter V2` memvalidasi kedua lock, checksum, seluruh fixture/schema,
semantic config, lifecycle snapshot, adapter legacy dan state machine. Jalankan juga regresi
MQTT/API serta seluruh suite pada milestone. `firmware:contract-check` tetap checker V1 existing.
Tidak ada compiler ESP32/ESP8266, uji broker, Flutter, atau relay pada FASE A.
Lihat [checkpoint A](../../POULTRIQ_PHASE8_4_A_CHECKPOINT.md) untuk hasil aktual dan file berubah.
