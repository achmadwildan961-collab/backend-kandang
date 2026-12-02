# POULTRIQ — Phase 8.4: Integration Agreement V2.1 (PROPOSED)

> Catatan implementasi 2 Desember 2026: ChangeSet 1 memiliki schema/fixture/lock terpisah
> di `contracts/firmware/v2_1`. Field TTL/sequence/correlation final dan batas implementasi
> dijelaskan di [catatan ChangeSet 1](firmware/POULTRIQ_V2_1_CHANGESET1.md).
> Proposal operasional/live/hardware di bawah tetap belum menjadi acceptance.

**Tanggal:** 1 Desember 2026  
**Dasar source yang diverifikasi:** `achmadwildan961-collab/backend-kandang`, branch `dev`, commit `8b7938d`  
**Cakupan:** demo tanpa ayam hidup, ESP32 Indoor, NodeMCU ESP8266 Outdoor, VM1 Mosquitto, VM2 Laravel, VM3 MariaDB, Flutter.  
**Status:** **USULAN KONTRAK / BELUM DIIMPLEMENTASIKAN**, belum ada persetujuan polaritas, boot safety, atau penerimaan relay fisik. Jangan menyamakan dokumen ini dengan fitur live yang sudah berjalan.

## 1. Prinsip dan status yang harus dijaga

1. Telemetry/status MQTT **V1 tetap sama**; jangan mengubah topic, envelope `{message_id,sent_at,readings}`, database historis, ID perangkat, endpoint monitoring/grafik/history/CSV, atau autentikasi aplikasi.
2. Semua **fixture, schema, `contract-lock.json`, payload hash, dan aturan strict V2** yang sudah dites pada FASE A–C tetap utuh. **V2.1 adalah revisi desain/integrasi tambahan**. Jika perlu payload atau topic baru, buat schema/fixture dan lock *terpisah*, dan implementasikan kedua pihak dengan tests. Jangan menyisipkan key baru ke payload V2 strict.
3. Simulasi kontrol saat ini tidak sama dengan relay nyata. Backend live MQTT terkunci dalam `Boundary::canPublish()` (fake transport saat unit tests), sedangkan firmware `DisabledRelays` tidak memanggil GPIO, dan `FW_PHYSICAL_OUTPUTS_ENABLED=1` sengaja menyebabkan compile error. **Tidak boleh mengaktifkannya hanya dengan mengganti flag.**
4. Jangan menulis kredensial WiFi/MQTT, secret, token FCM, atau `.env` ke repository. Jangan mengubah/deploy VM sebelum meninjau backup dan membuat rencana rollback.
5. Peran otoritas tunggal: **ESP32** untuk heater/cooling/exhaust (demand lokal dengan config valid), **Laravel** untuk light auto/manual (BH1750 Outdoor). NodeMCU mengirim sensor dan menampilkan LCD; tidak menulis relay ESP32 secara langsung.
6. Sistem hanya demonstrasi. Jangan mengklaim dapat menjamin kesehatan ayam, ventilasi minimum, atau keselamatan kelistrikan kandang nyata.

## 2. Identitas node dan jaringan aktual hasil laporan tim

| Lapisan | Nilai terlapor | Catatan |
|---|---|---|
| Coop | `1` | Tidak diubah |
| ESP32 Indoor | `ESP32_DEVICE_A`, registry `device_id=1` | Sumber 5 DHT22/MQ135, pemilik 4 relay |
| NodeMCU Outdoor | `ESP32_DEVICE_B`, registry `device_id=2` | AHT20, BH1750, LCD |
| VM1 MQTT bridged | `192.168.18.66:1883` | Plain MQTT; hanya jaringan demo terisolasi/tepercaya |
| VM1 MQTT host-only | `192.168.56.10` | Jalur internal VirtualBox |
| VM2 Laravel bridged | `192.168.18.225` | Akses Flutter dalam subnet demo |
| VM2 Laravel host-only | `192.168.56.11` | Jalur internal VM |
| VM3 MariaDB | `iot_backend` aktif | Backup tersedia sebelum migrasi V2 |
| VM2 deployment | `main` commit `26cd1f6` | Belum mengambil `dev` Phase 8.4 commit `8b7938d` |
| MQTT V1 | Kedua node pernah terverifikasi hingga `sensor_readings` | Bukti integrasi V1, **bukan** V2 live |

VM1: NAT + Host-Only + Bridged; Mosquitto `allow_anonymous false`, password file ada, ACL **belum** dikonfigurasi. Supervisor `laravel-mqtt-worker` dan queue worker serta cron scheduler aktif pada VM2. FCM belum dikonfigurasi/diuji. Semua ini merupakan **laporan tim**, belum diverifikasi ulang langsung pada VM.

## 3. Hardware — pin map final mengikuti PCB, bukan asumsi software lama

### ESP32 Indoor

| Fungsi | GPIO PCB yang dilaporkan | Wire name V2/V2.1 |
|---|---:|---|
| DHT22 titik A–E | `16, 17, 18, 21, 23` | telemetry V1 lima sensor |
| MQ135 diagnostic ADC1 | `34` | `gas_adc` / sumber diagnostik V1 yang sudah ada; bukan NH3 ppm |
| Relay pemanas | **25** | `heater` |
| Relay kipas pendingin | **26** | `cooling_fan` |
| Relay kipas exhaust | **27** | `exhaust_fan` |
| Relay penerangan | **32** | `light` |

**Mismatch kode V2 saat ini:** `PoultriqV2.h` mendefinisikan `HeaterPin=25`, `LightPin=26`, `CoolingPin=27`, `ExhaustPin=32`; kontrak dan dokumentasi V2 memakai urutan lama. Untuk menyesuaikan PCB: `HeaterPin=25`, `LightPin=32`, `CoolingPin=26`, `ExhaustPin=27`. Tetap pertahankan **nama JSON** `heater, light, cooling_fan, exhaust_fan`. Jangan auto-map `ventilation_fan_1/2` ke peran baru tanpa persetujuan manual. Perbarui konstanta, mapping relay, pengujian dan *dokumen revisi* secara konsisten.

**Polaritas belum diterima:** selector terlihat `COM/HIGH` menurut tim, dan relay pernah dipicu dengan LED sebagai beban uji; hal itu **belum** membuktikan active-HIGH/LOW, safe boot/reset, atau rating beban akhir. Tim IoT harus mengukur input logika, posisi kontak NO/NC, perilaku power-up/restart dan daya pada rangkaian sebenarnya. **Sampai lulus, driver GPIO fisik tetap terkunci.**

**Beban final yang direncanakan:** bohlam pemanas 5 W (tegangan AC/DC belum diketahui), dua kipas 12 V, lampu penerangan 12 V DC. Konfirmasi rating tegangan, arus nominal/inrush, suplai, isolasi, sekering, dioda/penahan lonjakan untuk motor DC dan kemampuan kontak relay dengan teknisi kompeten sebelum memasang beban. Mulai dengan LED/bench rendah tegangan.

### NodeMCU ESP8266 Outdoor

Tim IoT melaporkan **SDA=D1/GPIO5, SCL=D2/GPIO4**. Ini kebalikan default kode saat ini (`FW_I2C_SDA=4`, `FW_I2C_SCL=5`). Firmware memakai `Wire.begin(FW_I2C_SDA,FW_I2C_SCL)` sehingga **dapat disesuaikan tanpa ubah PCB**, **asalkan laporan tim dikonfirmasi melalui wiring/scan aktual**. Jangan tukar kabel berdasarkan tulisan saja karena telemetry I2C sebelumnya berhasil.

Alamat I2C terlapor: AHT20 `0x38`, BH1750 `0x23`, LCD PCF8574 `0x27`, BMP280 `0x77`. BMP280 hanya dicatat sebagai tambahan **di luar scope V2.1**, bukan otomatis masuk telemetry/database. LCD 16x2 menampilkan `IN:28.0 OUT:27.5` bersamaan; jika data Indoor missing/stale maka `IN:--`.

## 4. Sumber kebenaran profil demo dan status kontrol

Profil: `broiler_100g_demo_no_animals`, target visual 28°C; bukan rekomendasi aktuator untuk ayam hidup. Pertahankan parameter yang sudah ada pada **strict V2 fixture**; tidak bikin skema baru hanya untuk mengganti nilai.

| Domain | Kondisi ON / warning | Kondisi OFF / recovery |
|---|---|---|
| `heater` | temp_avg <= 27.5°C | temp_avg >= 28.0°C |
| `cooling_fan` | temp_avg >= 28.5°C | temp_avg <= 28.0°C |
| `exhaust_fan` | *explicit demo* `simulated_nh3_ppm` >= 10 | demo <= 8 ppm |
| `light` AUTO | BH1750 outdoor lux < 50 | lux > 150; di 50..150 hold valid previous state |
| `light` MANUAL | Perintah Admin valid & aktif saat itu | Perintah Admin valid & aktif saat itu |
| Suhu warning | <= 26.5 atau >= 29.5°C; 30 s sampel valid terpisah | recovery 27..29°C, 30 s valid |
| Suhu critical | <= 25 atau >= 31°C; **dua batch koheren** >=1 s terpisah | sesuai kontrak recovery |
| RH warning | <45% atau >70%; 30 s valid | RH 47..68%, 30 s valid |
| Gas demo warning/critical | >=10 / >=15 ppm simulasi | <=8 ppm simulasi, 30 s |

- Suhu kontrol: rata-rata **lima DHT22 valid, koheren dan fresh**, bukan outdoor. Missing, partial, stale, out-of-order atau config expired => demand **UNKNOWN** dan kebijakan aktuator fail-safe pada driver harus disetujui saat bench test.
- `heater` dan `cooling_fan` tidak boleh ON bersamaan. `exhaust_fan` independen dari cooling fan; aturan keamanan heater vs exhaust masih perlu dibuktikan hardware.
- MQ135 **tetap ADC mentah** dengan filter dan warm-up; tidak boleh dianggap NH3 ppm atau digunakan sebagai pemicu fisik exhaust sampai sensor/alat referensi terkalibrasi. Dalam demo, gas ppm hanya injeksi eksplisit dan berlabel `[SIMULASI]`.
- Warning/recovery didedup/cooldown di Laravel, jangan mengirim notifikasi di tiap sample.

## 5. Alur otoritas / route data

1. Indoor ESP32 → MQTT V1 telemetry → Laravel → MariaDB → Flutter Dashboard. Sensor outdoor NodeMCU memakai jalur V1 terpisah yang sudah terbukti.
2. Admin Flutter → API V2 configuration → Laravel (versioned CAS + outbox) → MQTT retained config **hanya setelah aktivasi live resmi** → ESP32 → validasi & NVS → config ACK. `applied` di config ACK berarti konfigurasi tersimpan, **bukan** output fisik ON.
3. ESP32 menghitung demand heater/cooling/exhaust di edge; setelah driver benar-benar tersedia nanti melaporkan *GPIO state*, bukan demand. Jika belum diuji, empat output status harus `null` / `unknown`.
4. NodeMCU BH1750 lux → V1 MQTT → Laravel (otoritas light) → MQTT V2 light-only command non-retained → ESP32 → command ACK baru (V2.1 proposal) → GPIO report.
5. Backend menghitung suhu rata-rata Indoor dari lima DHT22; via MQTT V2 display ke NodeMCU, yang menggabungkan dengan suhu AHT20 lokal di LCD. Data stale tampil `--`.
6. Laravel mengevaluasi event abnormal/normalisasi → DB notifications; push HP memerlukan konfigurasi FCM/token/perizinan dan pengujian terpisah. Fitur belum boleh mengklaim push diterima HP saat tertutup.

## 6. Namespace MQTT — pertahankan V2 dan tambahkan hanya yang dibutuhkan

Gunakan `P = smart-kandang/coops/1/devices/{device_identifier}`. Semua V2 QoS1. Nama identifier tetap sesuai database, walaupun Outdoor bernama historis `ESP32_DEVICE_B`.

| Alur | Topic eksisting (JANGAN DIUBAH) | Retain | Publisher → subscriber |
|---|---|---|---|
| Indoor telemetry V1 | `P/telemetry` (A) | false | ESP32 → Laravel |
| Outdoor telemetry V1 | `P/telemetry` (B) | false | NodeMCU → Laravel |
| Threshold V2 | `P/integration/v2/config/threshold` (A) | true | Laravel → ESP32 |
| Light command V2 | `P/integration/v2/actuator/set` (A) | false | Laravel → ESP32 |
| Config ACK V2 | `P/integration/v2/ack` (A) | false | ESP32 → Laravel |
| GPIO report V2 | `P/integration/v2/actuator/status` (A) | false | ESP32 → Laravel |
| LCD display V2 | `P/integration/v2/display` (B) | false | Laravel → NodeMCU |

**Dua topik USULAN V2.1** (belum ada di source):

- `P/integration/v2/session/hello` (A/B, non-retained): board melaporkan boot UUID saat WiFi/MQTT connect.
- `P/integration/v2/session/ready` (A/B, non-retained): server mengonfirmasi boot session setelah pengecekan scope broker/registry; bukan izin menjalankan relay otomatis.
- `P/integration/v2/actuator/ack` (A, non-retained): ACK terpisah untuk **perintah lampu**, bukan perubahan pada `ack.json` konfigurasi V2.

Semua pesan V2 yang lama menggunakan `schema_version=2`, `contract=phase8_4_demo_v2`. **Jangan ubah ini untuk payload lama.** Topik/payload V2.1 yang *baru* memiliki `schema_version=2` dan `contract=phase8_4_demo_v2_1`, divalidasi dengan schema tersendiri. Pemisahan kontrak dan topic baru mencegah parser V2 strict menolak extension tersembunyi. Penetapan akhir field baru harus di-lock bersama tes PHP/C++ sebelum live.

### Usulan session/hello (V2.1-only; contoh, BUKAN payload existing)

```json
{
  "schema_version": 2,
  "contract": "phase8_4_demo_v2_1",
  "kind": "session_hello",
  "coop_id": 1,
  "device_identifier": "ESP32_DEVICE_A",
  "message_id": "00000000-0000-4000-8000-000000000010",
  "boot_id": "00000000-0000-4000-8000-000000000011",
  "sent_at": "2026-12-01T10:00:00Z"
}
```

### Usulan session/ready (V2.1-only)

```json
{
  "schema_version": 2,
  "contract": "phase8_4_demo_v2_1",
  "kind": "session_ready",
  "coop_id": 1,
  "device_identifier": "ESP32_DEVICE_A",
  "message_id": "00000000-0000-4000-8000-000000000012",
  "boot_id": "00000000-0000-4000-8000-000000000011",
  "sent_at": "2026-12-01T10:00:01Z",
  "expires_at": "2026-12-01T10:02:01Z"
}
```

### Usulan actuator/ack (V2.1-only)

```json
{
  "schema_version": 2,
  "contract": "phase8_4_demo_v2_1",
  "kind": "command_ack",
  "coop_id": 1,
  "device_identifier": "ESP32_DEVICE_A",
  "message_id": "00000000-0000-4000-8000-000000000013",
  "boot_id": "00000000-0000-4000-8000-000000000011",
  "sequence": 13,
  "sent_at": "2026-12-01T10:00:04Z",
  "config_version": 2,
  "request_id": "00000000-0000-4000-8000-000000000014",
  "actuator": "light",
  "status": "rejected",
  "reason": "physical_outputs_disabled",
  "gpio_state": null
}
```

`status` usulan: `accepted` (perintah lolos validasi, belum diaplikasikan ke GPIO), `applied` (driver GPIO telah menerapkan output dan status GPIO tersedia; **bukan** bukti kontak relay/beban bekerja), atau `rejected` (invalid, expired, unauthorized, mode/version mismatch, driver disabled). `gpio_state` wajib `null` jika tidak ada feedback GPIO yang sah. **Current B driver disabled harus menolak aplikasi fisik**, tidak mengirim ACK `applied`/GPIO true palsu.

**Aturan implementasi V2.1:** UUID `message_id` unik; `request_id` harus cocok dengan perintah aktif yang non-retained dan belum kadaluwarsa; `boot_id` cocok dengan sesi sekarang; sequence increasing per boot; `config_version` cocok; `sent_at` fresh; response idempotent; retained ACK ditolak. Status `applied` hanya sesudah driver benar-benar mengaplikasikan dan memeriksa level output GPIO pada perangkat uji. Riwayat database requested/accepted/applied/GPIO harus dibedakan. Jika perintah expired/offline tidak pernah replay setelah boot.

## 7. Enrollment dan keamanan MQTT

**Jangan anggap `boot_id` atau `device_identifier` dalam JSON adalah autentikasi.** Broker MQTT umumnya tidak meneruskan username publisher kepada subscriber biasa. Untuk demo lab ini, tim VM harus membuktikan ACL Mosquitto per-credential/per-topic: akun Indoor **hanya** boleh publish topic A yang disetujui, akun Outdoor **hanya** topic B yang disetujui, backend hanya topic backend. Baru setelah bukti *negative test* (akun A tidak bisa menulis topik B, anonim ditolak, command tidak boleh retained dari node) backend bisa memperlakukan broker yang dipercaya + ACL sebagai batas identitas transport yang dibutuhkan untuk sesi.

- Pilih username terpisah untuk backend, Indoor, dan Outdoor; **jangan simpan password dalam dokumen**. Kontrak ini tidak berasumsi akun `esp32_kandang` merupakan satu-satunya akun yang aktif.
- Port `1883` tidak mengenkripsi pesan/kredensial. **Jangan expose ke internet**. Gunakan hotspot/VLAN lab terisolasi; rencanakan TLS `8883` bila keluar dari lab.
- ACL harus mempertahankan **telemetry/status V1** dan menambahkan hanya topik V2 sesuai tabel di atas; peran publisher/subscriber harus ditetapkan jelas. Uji publish/subscribe positif dan negatif. Penyiapan ACL memerlukan koordinasi agar tidak memutus perangkat existing.
- Session hello/ready di atas adalah proposal yang **memerlukan penerima ingress dan pengamanan scope baru** pada Laravel; `Boundary::canPublish()` saat ini masih hard-gated (fake transport + unit tests). Jangan bypass gate dengan boolean config.
- Config retained hanya berlaku untuk snapshot sah, newest/current version, hash tervalidasi, belum expired; config lamanya harus ditangani aman. Command/ACK/feedback/display dan session **tidak retained**.

## 8. Operasi VM dan deployment (rencana, JANGAN eksekusi otomatis)

1. VM1: audit listener 1883, akun, ACL, firewall, NTP, IP bridged stabil/reservasi DHCP; lakukan tes ACL tanpa menampakkan kredensial.
2. VM2: pastikan perubahan tim saat ini, versi PHP/Composer/Laravel, `git status`, backup `.env` tersendiri yang aman; rencanakan update source dari `main` Phase 8.3 ke branch `dev` Phase 8.4 tanpa merusak konfigurasi lokal.
3. VM3: validasi backup `iot_backend_pre_v2_20261201_0656.sql` 1.5 MB dapat dipulihkan (backup file ada belum berarti restore tested). Migration V2 additive membuat enam tabel `v2_*`. Jalankan hanya setelah verifikasi dry-run dan rollback plan.
4. Supervisor queue/subscriber dan cron sudah hidup menurut tim; periksa proses service setelah deployment, bukan berasumsi command/testing otomatis berarti live V2 berjalan.
5. Implementasikan adapter MQTT live yang tepercaya, ingreso V2 yang aman, session enrollment, scheduler, status publisher, dukungan FCM. **Aktivasi bertahap** dan tes di broker terisolasi sebelum relay fisik.

## 9. Gerbang penerimaan dan urutan pengujian

| Gate | Kriteria lulus | Penanggung jawab |
|---|---|---|
| G0 — Backward compatibility | Semua V1 telemetry + REST/chart/history/CSV lulus regresi; fixtures/lock V2 existing tak berubah | Backend + Flutter |
| G1 — Pin & build | Mapping `25/26/27/32` benar; NodeMCU SDA/SCL dibuktikan; firmware final ESP32/8266 compile (dua profil) | IoT |
| G2 — Broker ACL | Kedua board bisa publish topic sendiri, tidak bisa spoof topic node lain; command non-retained; backend subscribe sesuai hak | VM + IoT |
| G3 — Session/config | New boot enrollment terotorisasi, config retained terkirim → NVS → ACK, TTL/expiry/replay diuji | VM + IoT |
| G4 — LCD/lampu | BH1750 → backend → light command → ACK (bila implemented); suhu indoor/outdoor bersamaan dan stale `--` | Semua |
| G5 — GPIO LED | Polaritas/boot/reset aman; 4 output diuji satu per satu dengan LED; heater/cooling interlock dan signal unknown | IoT |
| G6 — Notifikasi | warning/critical/recovery tersimpan sekali per transisi; label simulasi benar; FCM diuji pada HP bila dibutuhkan | Backend + Flutter |
| G7 — End-to-end | DHT 27°C heater demand; 29°C cooling demand; demo gas 12ppm exhaust demand; lux 20/200 light demand; laporan GPIO tidak disamakan dengan relay fisik | Semua |

Tidak ada ayam nyata atau klaim keselamatan penggunaan pada kandang operasional. Sensor NH3 ppm nyata dan beban AC adalah pekerjaan terpisah yang membutuhkan validasi/teknisi.

## 10. Matriks tugas dan keputusan terkunci

**Keputusan software yang diusulkan untuk dikunci bersama:** nama JSON empat aktuator, mapping PCB yang dilaporkan, alur single-authority (ESP32 termal/gas demo, Laravel light), topik V1/V2 existing, proposal V2.1 sesi/ACK, profil demo, notifikasi, unknown != OFF, dan tidak ada GPIO sebelum acceptance.

**Masih butuh bukti hardware sebelum aktivasi:** polaritas active-LOW/HIGH, keadaan relay saat reset/boot, verifikasi SDA/SCL pada PCB yang benar, catu daya 3.3 V/5 V, rating kontak/arus/inrush, tegangan bohlam 5W, proteksi motor, kemungkinan perilaku exhaust/heater bersamaan.

**Masih butuh bukti VM sebelum aktivasi:** akun MQTT terpisah + ACL scoped yang dites, strategi live auth/enrollment, endpoint/session subscriber yang benar, migrasi database V2 pada VM2/VM3, dan FCM untuk notifikasi push HP.

**Status akhir dokumen:** siap untuk *code change request*, **belum** wire-locked atau hardware-approved. Tanda tangan/konfirmasi tim VM dan IoT diperlukan hanya pada detail fisik atau operasional yang belum terbukti. Schema/payload baru wajib dibuat lalu dikunci dalam tests sebelum deployment.
