# POULTRIQ - Phase E Software Final Checkpoint

Tanggal: 2 Desember 2026, Asia/Jakarta. Software-only; tidak ada izin deployment, MQTT produksi,
flash board atau aktivasi relay. Hasil di bawah berasal dari run lokal ini, bukan salinan hasil lama.

## 1. Git dan pekerjaan yang dipertahankan - IMPLEMENTED AND VERIFIED

- Backend `D:/FlutterProjects/smart-kandang-backend`, branch `feat/phase8-4-abc-checkpoint`,
  HEAD `0a924dcd678e69eb3abf73c1f5296d326ae8afaa`.
- Status awal hanya `bootstrap/app.php` modified (perbedaan newline terakhir terhadap HEAD).
  Bug exception juga ada pada HEAD; pekerjaan pengguna tidak di-reset.
- Worktree Phase A detached `26cd1f6` tidak disentuh.
- Flutter referensi aktual: `D:/FlutterProjects/project_kandangayam`, branch `dev`,
  HEAD `957ad1c86b042bc666b00e1d3b588b5793d87872`. Perubahan awal
  `android/gradle.properties` dipertahankan. Tidak switch branch untuk menyamai laporan `main`.
- Manifest SHA256 sebelum/sesudah menunjukkan tidak ada perubahan Flutter, firmware atau kontrak.
  Tidak stage/commit/push/merge/deploy, akses VM, ubah `.env`, kredensial, `config.local.h`, atau DB lama.
- Artefak run ignored: `.runtime/phase-e-final/`; tidak termasuk artefak deploy.

## 2. CURRENT / TARGET / GAP / RISK / DEPENDENCY / PROPOSED MIGRATION

**IMPLEMENTED AND VERIFIED:** CURRENT: transport signed, session, outbox, retry, worker dan firmware
sudah ada. TARGET: API dan worker memakai konfigurasi staging terproteksi yang sama, error API benar,
dan software existing diverifikasi ulang. GAP terkonfirmasi: HttpResponseException 409 menjadi500;
loader API tidak ada; loader gagal tidak mengembalikan konfigurasi; skrip smoke MySQL menggunakan
alias Kernel sebelum import. Gap tersebut diperbaiki secara terbatas.

**IMPLEMENTED BUT NOT LIVE-TESTED:** RISK tersisa: broker ACL aktual, race lintas proses/socket,
crash antara publish dan commit, distribusi key/clock. DEPENDENCY: broker disposable nyata, runtime
VM, hardware. PROPOSED MIGRATION: tidak ada migration baru; migration E existing diuji ulang pada
instance MySQL disposable baru, termasuk down/up terisolasi. DB proyek/VM tidak dimigrasi.

## 3. Perubahan exact - IMPLEMENTED AND VERIFIED

1. `bootstrap/app.php`: HttpResponseException didelegasikan ke handler Laravel; body/status/header
   respons asli dipertahankan. Tidak merombak envelope exception API lainnya.
2. `app/Services/Integration/Live/Profile.php`: load atomik dengan rollback konfigurasi saat gagal;
   hash atas byte profil; runtime profile eksternal pinned dan lengkap; unknown field ditolak.
3. `app/Http/Middleware/LoadStagingProfile.php` (baru): loader hanya untuk API V2, loopback raw
   REMOTE_ADDR, error503 generik, konfigurasi dikembalikan dalam finally setelah request.
4. `routes/api.php`: middleware pada enam route V2 existing; URI, method, auth/active/policy tetap.
5. `app/Console/Commands/IntegrationLive.php`: membaca pasangan env profil/digest yang sama;
   explicit --profile konflik ditolak. Mode CLI legacy tetap tersedia tanpa pasangan runtime env.
6. `tests/Feature/ApiExceptionContractTest.php` (baru): respons409/header, status401/403/404/409/
   422/428/429, Retry-After, redaksi500, HTML404 dan `/up`.
7. `tests/Feature/LiveIntegrationTest.php`: dua tes profil API/worker, tamper/incomplete/internal
   profile, rollback config, loopback/forwarded header, RBAC/CAS, pending outbox tanpa publish.
8. `tests/Support/phase_e_mysql.php`: import sebelum pemakaian dan opsi datadir disposable dalam
   `.runtime`, selalu cocokkan @@datadir sebelum create/migrate.
9. `docs/POULTRIQ_PHASE_E_VM_HANDOFF.md`: prosedur profil bersama, runtime, rotasi, penerimaan.
10. `docs/deployment/phase-e/supervisor.conf.example`: worker memakai env pinned yang sama dengan
    API, tetap autostart=false; contoh tidak dipasang.
11. `POULTRIQ_PHASE_E_SOFTWARE_FINAL_CHECKPOINT.md`: checkpoint ini.

Classification: **NO_FIRMWARE_CHANGE**. Before/after device-facing: byte JSON V1/V2/V2.1 dan frame
E1 sama, misalnya `heater=25,cooling_fan=26,exhaust_fan=27,light=32` tetap sama. Before API hanya
mengenal default blocked; after API staging dengan profil sah dapat membuat pending signed outbox.
Tanpa profil, perilaku blocked/default OFF tetap. Config ACK applied bukan bukti GPIO/relay aktif.

## 4. Exception audit - IMPLEMENTED AND VERIFIED

Laravel13.39.0 / PHP8.3.30. Reproduksi source sebelum perubahan menghasilkan status500 dan header
X-Contract hilang untuk HttpResponseException berisi409 (probe exit1, kegagalan yang diharapkan).
Source setelah perbaikan:409, body asli, X-Contract=v2 (exit0). Log
`exception-reproduction-before.log` / `exception-reproduction-after.log`.
Regresi normal auth/validation/conflict/rate limit tetap lulus;500 tidak membocorkan sentinel internal.
Probe awal terpisah memakai cache view yang hilang saat HTML404; hasil HTML tersebut tidak dipakai
sebagai bukti. Tes PHPUnit `/up` dan HTML404 sesudah fix lulus pada bootstrap tes normal.

## 5. Profil, keamanan dan alur software

**IMPLEMENTED AND VERIFIED (mock/host/DB terisolasi):** pasangan process env
`POULTRIQ_STAGING_PROFILE` + `POULTRIQ_STAGING_PROFILE_SHA256` harus sama untuk API/worker.
File <=8KiB di luar repo, lengkap, hash cocok, owner-only POSIX; Windows DACL perlu operator.
APP_ENV testing/staging, DB test, broker127.0.0.1:18884..18889, ACL exact/hash, akun dan key per-device
serta physical_outputs=false tetap diwajibkan. Missing/tampered/invalid profile fail closed.
Tidak membaca path/flag dari request. Tidak mengubah global production MQTT binding.

| Alur | Bukti software | Batas |
| --- | --- | --- |
| V1 coherent telemetry -> DB -> REST | Regression sensor/latest/chart/history/CSV, provenance dan isolation | V1 tidak tiba-tiba diklaim HMAC |
| Admin API -> CAS -> transactional signed outbox | Profile API tests; non-Admin403, conflict409, no immediate publish | Broker belum tersedia |
| Signed hello -> authenticated ready -> config -> NVS ACK | PHP/C++ HMAC vectors, LiveIntegrationTest, MySQL smoke | Client broker mock; NVS host mock |
| Lux -> automatic light intent -> scoped command/ACK | V2/V21/Live tests, config/status/TTL/replay | GPIO null; physical_outputs_disabled |
| ACK/report -> REST monitoring | Unknown/offline/stale, requested/acknowledged/GPIO terpisah | GPIO boolean tidak diterima pada staging terkunci |
| Abnormal -> dedup -> recovery notification | V2AlertsTest dan regression | Provider push nyata tidak diaktifkan |

HMAC mengikat topic logical, arah, policy retain dan raw JSON; registry/coop/type/key/current boot
tervalidasi. Config retained, command/session/ACK non-retained, duplicate/sequence/expiry ditolak.
Worker/transport menguji retry bounded, immutable ready, lease recovery, busy-queue fairness,
revocation setelah connect, outer transaction rollback dan DB failure sebelum PUBACK.
Blocked/simulation rows tidak dipindahkan ke signed staging. PUBACK bukan applied/physical feedback.

**IMPLEMENTED BUT NOT LIVE-TESTED:** koneksi persisten, reconnect, observer ACL dan crash race socket
belum diuji terhadap broker nyata. API profile sudah ada dalam source; service web/worker belum dipasang.
Target runtime request-isolated PHP-FPM; Octane/coroutine concurrency belum diterima. Rotasi memerlukan
stop kedua proses, provisioning profil/digest yang sama, lalu restart; tidak ada worker hot reload.

## 6. Hasil tes aktual - IMPLEMENTED AND VERIFIED

| Pemeriksaan | Hasil aktual | Exit |
| --- | --- | --- |
| Focused exception + staging setelah API/outbox tests | 22 tests /235 assertions | 0 |
| Focused staging final setelah full-profile guard | 19 tests /207 assertions | 0 |
| Laravel full final + native runner env | **280 tests /3323 assertions** | 0 |
| Build tiga native C++17 runners, Zig0.14.1/ArduinoJson7.4.3 | Semua dibangun dari source saat ini | 0 masing-masing |
| Host V1 PHP/C++ |49 tests |0 |
| Host V2 PHP/C++ |12 tests |0 |
| Host V2.1 PHP/C++ |7 tests |0 |
| Host E1 HMAC |4 tests |0 |
| firmware:contract-check |9 fixtures /8 schemas V1; V2/V21 ditangani host/regression |0 |
| Actual REST -> Dart model probe |1 PHPUnit test /8 assertions + Dart decoder PASS; tanpa perubahan Flutter |0 keduanya |
| CLI default staging preflight |NO-GO, tidak membuka koneksi |1 expected |
| MySQL8.4.3 baru, loopback33387 |migration/down/up, signed enrollment/config/ACK/dedup, outer rollback, no GPIO |0 |
| Shutdown server MySQL disposable |Sukses, tidak ada service dipasang |0 |
| Compile guard default |Berhasil |0 |
| Compile guard physical=1 |Ditolak #error sesuai desain |1 expected |
| Compile guard signed tanpa prerequisites |Ditolak #error sesuai desain |1 expected |
| PHP syntax delapan file + Pint + git diff --check |Lulus; bukan klaim PHPStan/Psalm |0 |

MySQL percobaan pertama exit255 akibat alias Kernel di skrip existing, sebelum migrasi; diperbaiki,
rerun memakai instance disposable yang sama dan schema masih kosong, kemudian lulus. Initial Pint
setelah memindahkan import exit1 untuk format saja, sudah diperbaiki dan final exit0.

## 7. Firmware compile dan mapping - IMPLEMENTED AND VERIFIED

Arduino CLI1.6.0, ESP32 core3.3.11, ESP8266 core3.1.2, libraries existing isolated.

| Board/profile | Flash bytes | RAM bytes | Exit |
| --- | ---: | ---: | ---: |
| ESP32 default |577720|36220|0|
| ESP32 V2.1 (includes V2) |602448|44828|0|
| ESP32 signed E1 |602504|47100|0|
| ESP8266 default |355264|33160|0|
| ESP8266 V2.1 (includes V2) |355808|41744|0|
| ESP8266 signed E1 |355856|44016|0|

Compile command memakai `--fqbn esp32:esp32:esp32` / `esp8266:esp8266:nodemcuv2`,
`--jobs 2 --library firmware/shared/PoultriqProtocol` dan CLI config isolated existing.
Default `-DPOULTRIQ_EXAMPLE_ONLY=1`; V2.1 menambah FW_DEVELOPMENT/FW_V2_INTEGRATION/
FW_V21_INTEGRATION/FW_V2_AUTHORIZED_SESSION=1. Signed menambah FW_E_SIGNED_TRANSPORT=1
serta include header dummy test. Semua exit disimpan dalam `compile-results.txt`.
ESP8266 memakai60115/65536 byte IRAM (91% termasuk instruction cache); headroom/runtime
perlu acceptance pada board, bukan klaim kestabilan dari compile saja.

Tidak ada firmware source/config privat yang diubah. Build memakai `POULTRIQ_EXAMPLE_ONLY=1`,
network default0, physical outputs0; profil signed memakai dummy key publik khusus tes di ignored
runtime. Tidak ada upload. Compile bukan bukti periferal/wiring atau autentikasi broker aktual.

Mapping tetap: DHT22 GPIO16/17/18/21/23; MQ135ADC GPIO34; heater25/cooling26/exhaust27/light32.
Outdoor AHT20/BH1750/LCD16x2; pin I2C configurable, laporan SDA5/SCL4 belum terverifikasi.
Host memverifikasi heater<=27.5/off>=28, cooling>=28.5/off<=28 dan interlock; light<50/>150 hold;
exhaust simulated NH3>=10/off<=8. Partial/stale/invalid/reboot/expired/fault fail closed.
MQ135 tidak dikonversi menjadi NH3 ppm. Semua threshold hanya demonstrasi rekayasa, bukan
rekomendasi aman untuk hewan hidup. Firmware tetap otoritas thermal; backend otoritas light.

## 8. Flutter compatibility - IMPLEMENTED AND VERIFIED (source + actual REST/Dart probe)

Adapter `lib/data/api/integration_v2_api.dart` dan model `lib/models/integration_v2.dart` dibandingkan
langsung: `data.devices`, `data.configurations` +schema_version2, paginator top-level deliveries/
notifications, payload coop/device, nullable bool/timestamp, empat nama aktuator dan physical_verified
sesuai. Enam URI unchanged. Probe tambahan menghasilkan respons REST aktual dari database SQLite
disposable lalu mem-parse configuration/monitoring/deliveries menggunakan model Dart Flutter yang
tidak diubah; notification scope/time/pagination juga diperiksa. PHPUnit1 test/8 assertions dan
Dart exit0 (`rest-probe.log`, `dart-contract.log`). GPIO tetap null/physical_verified=false.
Tidak ditemukan kebutuhan perubahan respons atau Flutter.
Settings/auth/dashboard/sensor/history/CSV/roles/legacy lighting tetap tercakup regression backend.
Flutter analyze/test tidak dijalankan ulang; laporan385 tes adalah bukti historis pengguna, bukan run ini.
Tidak ada integrasi mobile-ke-broker nyata yang diklaim.

## 9. Broker - BLOCKED BY ENVIRONMENT

**Broker acceptance NOT TESTED.** Mosquitto/Docker tidak ada pada PATH maupun lokasi instalasi umum;
tidak ada listener staging18884..18889. Tidak menginstall service atau membuka broker live.
ACL exact-rule harness dan mocked publish/subscribe lulus, tetapi bukan password/ACL/retain/reconnect
acceptance broker sebenarnya. E2E simulator -> real MQTT -> MySQL -> REST belum dapat dinyatakan PASS.

## 10. Langkah berikut tim VM - REQUIRES VM ACCEPTANCE

1. Review diff/checkpoint ini dan status Git VM; minta izin deployment terpisah. Jangan copy secret
   atau menimpa perubahan lokal. Semua gate tetap OFF sampai acceptance staging disetujui.
2. Siapkan broker loopback disposable yang benar; akun per-device dan backend, key unik, ACL exact,
   observer independen. Buktikan anonymous/wrong-password/subscribe-denied/cross-device/config-spoof
   ditolak; PUBACK saja tidak cukup. Uji retain, reboot, duplicate/replay/out-of-order, expiry,
   reconnect broker+DB, pending outbox/stale lease dan crash sebelum/sesudah commit.
3. API loopback dan worker memakai profil penuh/digest yang sama, shared cache atomic lock dan
   DB test yang sama. Jalankan `integration:v21-staging --preflight` tanpa jaringan dahulu;
   baru worker acceptance setelah broker siap. Jangan mendrain row blocked lama.
4. Backup VM3 dan uji restore disposable. Dry-run migration E di restore, termasuk rollback strategy.
   Tidak menjalankan migrate:fresh di DB proyek/VM. Aktivasi LAN/TLS memerlukan review kode tersendiri;
   gate loopback sekarang sengaja menolak alamat VM dan port1883.
5. Validasi TLS/CA/server-name/firewall/NTP/provisioning dan trace flow simulator->broker->DB->REST.
   Catat commit/profile/ACL hash, exit code, observer evidence. Jangan menganggap checkpoint ini izin
   mengubah boolean/host untuk bypass preflight. Stop/revoke E tidak boleh mematikan ingestion V1.

## 11. Langkah berikut tim IoT - REQUIRES PHYSICAL HARDWARE

- Sahkan PCB/polaritas/boot state/power/interlock heater-fan dan pin lima DHT22. Compile guard tetap
  dikunci; real driver/relay adalah fase terpisah dengan review dan persetujuan pemilik.
- Scan bus AHT20 0x38/BH1750 0x23/LCD0x27, tegangan/pull-up, SDA5/SCL4, LCD16x2 dan display `--`
  saat Indoor hilang/stale; tidak ada BMP280 dalam scope.
- Verifikasi lima sensor coherent/fresh, fallback offline, NVS power-cycle/korupsi/wear, session clock,
  reconnect dan MQ135 warmup/ADC aktual. Tidak menyebut ppm tanpa kalibrasi yang disahkan.
- Provision per-device key terpisah; bench sensor tanpa beban/relay dahulu setelah izin flash terpisah.
  GPIO reported kelak pun tidak membuktikan kontak relay atau beban fisik.

## 12. Keputusan akhir

Software yang feasible di lingkungan lokal telah diimplementasikan dan diuji sesuai batas di atas.
Broker, VM/TLS, provisioning, push provider dan hardware masih memerlukan acceptance terpisah.
**Bukan production-ready. Physical outputs tetap disabled. Tidak ada deployment atau aktivasi live.**
