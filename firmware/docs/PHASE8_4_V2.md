# Firmware Phase 8.4 B — V2 development implementation

1 Desember 2026. Target: `docs/firmware/POULTRIQ_FIRMWARE_CONTRACT_V2.md` package
`2.0.0-staging-proposal.1`. Tidak mengubah schema/fixture/lock FASE A. Implementasi ini
untuk simulasi tanpa hewan hidup. GPIO relay tidak ditulis, tidak ada upload otomatis.

## Otoritas dan perilaku

ESP32 memakai `PoultriqV2.h`: lima temperatur DHT22 pada satu local batch bertimestamp sama,
valid -40..80, fresh sesuai config, tidak menggabungkan batch. Humidity dibaca independen;
sensor rusak menghilangkan kanal telemetry V1, bukan angka nol pengganti. Batch terlalu lama
di-abort dan temperatur kontrol dibuat unknown. Model C++ diuji terhadap evaluator PHP FASE A.

Heater ON <=27.5/OFF >=28; cooling ON >=28.5/OFF <=28; hold dalam band. Interlock mencegah
keduanya ON bersamaan. Exhaust terpisah: hanya `simulated_nh3_ppm` ON >=10/OFF <=8.
Tidak ada jalur kalibrasi ppm yang difabrikasi. MQ135 GPIO34 ADC1 menjadi diagnostik ADC
dengan moving average maksimal lima sample, reset saat invalid/gap >=2 interval sampling;
warm-up, enabled dan sensor-pin confirmation tetap wajib. Nilai ADC tidak masuk evaluator gas.

Sample stale/future/out-of-order/partial membuat demand domain terkait unknown. Offline atau
config expired membuat semua demand unknown; reboot/config berubah mereset hold. NVS hanya
memulihkan config/version/hash, tidak memulihkan state relay atau manual command.
Heater/exhaust boleh mempunyai demand bersamaan di simulator; interlock fisiknya belum disahkan.

Light dihitung backend dari BH1750 outdoor atau manual Admin; ESP32 tidak menebak lux dari
sensor indoor. `LightInbox` menerima light-only scoped command dengan config version, boot,
mode, TTL <=30s, bool, nonretained dan trusted-session gate. Request identik idempotent;
same request/different payload ditolak; issuance harus strictly newer untuk request berbeda.
Karena wire memakai whole seconds tanpa command sequence, publisher FASE C harus serialize
**maksimal satu request baru per detik per device**, tidak memakai timestamp mundur/masa depan.
Command yang expiry/disconnect tidak diaktifkan ulang oleh duplicate; perlu request baru.
Histori request-ID global/persistent dan user authorization tetap tanggung jawab backend FASE C.

## GPIO dan gate

Revisi PCB V2.1: mapping heater25/light32/cooling26/exhaust27. `DisabledRelays` memuat mapping dan
representasi polaritas, tetapi `begin/apply` tidak memanggil GPIO API. Report empat aktuator
selalu null, feedback_kind=gpio; demand serial ditandai DEMAND only, bukan feedback GPIO.
`FW_PHYSICAL_OUTPUTS_ENABLED=1` sengaja **gagal compile**, bukan izin menyalakan driver.
Mengaktifkan physical output memerlukan implementasi/acceptance tersendiri setelah wiring,
polarity, boot output, interlock dan beban diuji. Tidak ada jaminan kondisi listrik dari high-impedance
pin yang belum diverifikasi; isolasikan relay dari beban selama bench acceptance.

| Flag | Default | Makna |
| --- | --- | --- |
| FW_NETWORK_ENABLED | 0 | Tidak membuka WiFi/MQTT |
| FW_V2_INTEGRATION | 0 | Compile jalur V2; memerlukan FW_DEVELOPMENT=1 |
| FW_V2_AUTHORIZED_SESSION | 0 | Blok publication ACK/report dan penerimaan light command sampai authenticated boot/session + ACL disahkan |
| FW_V2_RETAINED_CONFIG | 0 | Retained config ditolak sampai authorization staging eksplisit |
| FW_SIMULATED_NH3_ENABLED | 0 | Inject gas demo hanya bila V2 development aktif; bukan telemetry MQTT V1 |
| FW_SIMULATED_NH3_PPM | NAN | Angka simulasi eksplisit, dicetak dengan label DEMO ONLY |
| FW_RELAY_ACTIVE_LOW | 1 | Deskripsi polaritas untuk simulator; belum keputusan wiring |
| FW_PHYSICAL_OUTPUTS_ENABLED | 0 | Hard lock; setting 1 ditolak build |
| POULTRIQ_EXAMPLE_ONLY | undefined | Set 1 pada build verifikasi agar config.local.h tidak dibaca |

V2 dan `FW_DRAFT_INTEGRATION` V1 tidak boleh aktif bersamaan, agar tidak ada dua authority
config. Telemetry/status V1 tetap aktif sesuai gate network dan identitas existing.
Device identifiers tidak diganti; registry/provisioning dan secret header lokal tidak disentuh.
Jangan mengaktifkan flag session hanya karena payload mengandung boot_id: flag tidak
mengimplementasikan autentikasi. Enrollment dan penerimaan feedback backend V2 belum ada di
FASE B; backend FASE C harus menyediakan trusted session boundary sebelum staging jaringan.

## Konfigurasi, NVS dan MQTT

Parser strict memeriksa key/type/range, timestamp UTC whole seconds, scope, SHA256 canonical
dan hysteresis sesuai schema A. Kirim bytes dari `CanonicalPayload::encode` PHP; parser hash
mempertahankan numeric lexemes, tidak menebak konversi float lintas runtime. JSON duplicate
keys/trailing data ditolak. Kapasitas config/display 2048 bytes, command 1024 bytes.
Canonical member bound ditambah 16->24 untuk 17 settings V2; V1 tetap lulus regresi.

ESP32 Preferences namespace **poultriq-v2**, satu blob key **config**. Namespace V1
`poultriq-draft` tidak diubah. Validasi dahulu, tulis satu blob, read-back byte-identical dan
parse ulang, baru config menjadi current. Same version+hash tidak menulis flash ulang.
Versi turun/collision/reuse message ID ditolak. Recovery expired config menyimpan watermark
versi tetapi tidak memberi izin kontrol. Corrupt/read/write failure fail-closed; tidak menghapus
NVS otomatis untuk mereset versi. Power-loss atomicity nyata tetap perlu bench test Preferences.

Scoped topics V2 sesuai lock: config/threshold, actuator/set, actuator/status, ack, display.
Metadata retained berasal dari packet MQTT, bukan field payload. Callback hanya menyalin
pesan bounded, proses/publish dilakukan sesudah mqtt.loop. Unknown metadata gagal tertutup.
Config diterima hanya bila waktu valid; ACK acknowledged lalu applied setelah persistence
terverifikasi. Applied bermakna config model tersimpan/tersedia, **bukan relay hidup**.
Candidate valid yang gagal version/storage mendapat rejected; malformed/untrusted diabaikan.

ACK/report memakai boot UUID baru dan monotonic sequence bersama, QoS1 nonretained,
bounded retry identik (maksimum 3, 2 detik, 30 detik). ACK tidak diteruskan setelah config expiry.
Duplicate config dapat menghasilkan ACK ulang tanpa write flash. Queue inbound satu slot;
publisher FASE C wajib retry konfigurasi jika receipt hilang. Gate session default 0 membuat
feedback hanya diagnostic lokal tanpa MQTT publication. Report setiap 10 detik ketika V2
aktif/terhubung tetap melaporkan null untuk seluruh GPIO, bahkan jika demand ON.

## NodeMCU LCD

AHT20/BH1750 tetap driver dan topik V1 existing. Baris pertama LCD 16x2 menampilkan
`IN:28.0 OUT:27.5`, tanpa pergantian halaman. Indoor missing/stale/expired menjadi `--`;
outdoor menggunakan AHT20 lokal fresh, atau nilai display remote yang masih fresh.
Expiry pesan dan recorded_at masing-masing diperiksa, ditambah TTL monotonic 30 detik.
V1 display draft tetap dapat dipakai ketika V2 mati, dengan batas freshness tampilan lama.
16 karakter dibatasi; dua angka negatif ekstrem memakai bilangan bulat agar kedua label muat.
LCD 20x4 tetap kompatibel (dua baris tambahan RH/lux), alamat/pull-up/bus harus diverifikasi.

## Perintah verifikasi (tanpa upload)

Toolchain lokal yang tersedia: `.runtime/phase8-3-tools/cli/arduino-cli.exe`, konfigurasi
`.runtime/phase8-3-tools/arduino-cli.yaml`; ESP32 core3.3.11, ESP8266 core3.1.2,
ArduinoJson7.4.3, MQTT2.5.2, DHT1.4.6, UnifiedSensor1.1.15, LCD_PCF8574 2.2.0.

```powershell
arduino-cli compile --fqbn esp32:esp32:esp32 --library firmware/shared/PoultriqProtocol --build-property 'compiler.cpp.extra_flags=-DPOULTRIQ_EXAMPLE_ONLY=1' firmware/indoor_esp32
arduino-cli compile --fqbn esp8266:esp8266:nodemcuv2 --library firmware/shared/PoultriqProtocol --build-property 'compiler.cpp.extra_flags=-DPOULTRIQ_EXAMPLE_ONLY=1' firmware/outdoor_nodemcu
```

Tambahkan `-DFW_DEVELOPMENT=1 -DFW_V2_INTEGRATION=1` dalam extra_flags untuk build V2.
Pakai `--config-file .runtime/phase8-3-tools/arduino-cli.yaml` dan executable lokal di atas
bila arduino-cli tidak ada di PATH. Semua build tetap network OFF dan tidak membaca config.local.h.
Host test commands dan hasil aktual ada pada checkpoint B. Jangan menyamakan compile/mock
dengan konektivitas broker, NVS fisik, GPIO, beban relay atau keberhasilan notifikasi mobile.
