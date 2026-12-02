# POULTRIQ Phase 8.4 V2.1 — ChangeSet 1 checkpoint

Tanggal: 2 Desember 2026 (Asia/Jakarta). **ChangeSet 1 selesai dalam batas software/mock; live dan relay belum diaktifkan.**

## Workspace dan baseline

- Pekerjaan di `D:\FlutterProjects\smart-kandang-backend`, branch aktif `feat/phase8-4-abc-checkpoint`, HEAD `8b7938d` (commit baseline yang diminta). Tidak berpindah branch/reset.
- Worktree `D:\FlutterProjects\smart-kandang-backend-phase8_4_a`, detached `26cd1f6`, berisi perubahan A tersendiri dan tidak disentuh.
- Sebelum edit, workspace utama hanya memiliki dokumen pemilik `docs/POULTRIQ_PHASE8_4_CONTRACT_V2_1.md` yang belum tracked. Isinya dipertahankan, ditambah catatan implementasi dan tautan revisi.
- Kontrak V2.1, kontrak/lock V2, checkpoint B/C, AGENTS dan source aktual dibaca sebagai dasar. Audit CURRENT/TARGET/GAP/RISK/DEPENDENCY/PROPOSED MIGRATION serta before/after ada di [catatan implementasi](docs/firmware/POULTRIQ_V2_1_CHANGESET1.md).
- Tidak ada stage/commit/push/merge/PR/deploy, upload board, koneksi broker live, perubahan VM/Flutter/`.env`/kredensial/`config.local.h` atau migrasi DB lama/VM.

## Mapping final dan kompatibilitas

| Aktuator canonical | GPIO |
|---|---:|
| heater | 25 |
| cooling_fan | 26 |
| exhaust_fan | 27 |
| light | 32 |

Outdoor default mengikuti laporan tim: SDA=D1/GPIO5, SCL=D2/GPIO4; tetap dapat dioverride. Alamat terlapor AHT20=0x38, BH1750=0x23, LCD=0x27. **Semua wiring/polaritas/alamat belum diverifikasi fisik.** Tidak menambah BMP280.

Nama API/JSON empat aktuator, device identifier, telemetry/status V1 dan strict V2 dipertahankan. Pemeriksaan SHA256 terhadap **29 file kontrak V1/V2 baseline** menunjukkan seluruh schema, fixture dan lock lama tetap identik. Dokumen lama tidak dihapus/rename; referensi mapping saat ini diperbaiki, checkpoint historis tetap utuh.

## Perubahan implementasi

- Package tambahan `contracts/firmware/v2_1`, lock `2.1.0-changeset1`; `schema_version=2`, `contract=phase8_4_demo_v2_1` hanya untuk pesan baru.
- Schema/fixture `session-hello`, `session-ready`, `actuator-ack`; suffix `integration/v2/session/hello`, `session/ready`, `actuator/ack`, scoped coop/device, QoS1 non-retained.
- Hello: boot UUID, message UUID, shared sequence, TTL maksimal30s. Ready: boot/scope sama, echo sequence dan `hello_message_id`, TTL maksimal120s. ACK lampu: request/config/boot cocok, shared sequence, TTL maksimal30s dan tidak melewati expiry command.
- Validasi PHP/C++ strict, expiry/future/calendar, scope, retained rejection, collision, sequence/time replay, retired boot, active request dan terminal ACK. Duplicate ready tidak memperpanjang lease; reply retry immutable maksimal3 attempts.
- Laravel `V21\Ingress` adalah boundary internal: memakai autentikasi `StagingIdentity` virtual yang scoped/revocable atau test simulation SQLite memory. Identitas JSON/boot UUID tidak menjadi autentikasi. Tidak dihubungkan ke subscriber produksi.
- Reply hanya sesudah outer commit dan melalui gate `Boundary::canPublish()` existing yang tetap fake-only. Reply blocked tidak otomatis didrain. Hello/ready bukan heartbeat atau bukti perangkat online.
- Migration additive menambah `protocol`/`enrolled_until` nullable pada `v2_sessions`, tabel `v21_session_replies` dan `v21_command_acks`. Legacy session null tetap kompatibel. Migration dijalankan hanya oleh tes SQLite `:memory:`; rollback VM/MySQL belum diuji.
- Monitor memisahkan requested, acknowledged, acknowledgement_status/reason dan GPIO-reported. Accepted ACK bukan GPIO ON; ACK konfigurasi tidak berubah. Applied command ACK tersedia pada schema tetapi ditolak backend saat driver belum disahkan.
- Firmware opt-in `FW_V21_INTEGRATION=0` default, memerlukan development+V2; handshake/renewal/disconnect diterapkan kedua board. Indoor hanya mengirim `rejected/physical_outputs_disabled` dengan GPIO null untuk command sah. Urutan antrean config ACK dan command ACK diperbaiki agar tidak macet di antara dua tahap ACK konfigurasi.
- `DisabledRelays` tetap tanpa GPIO output; `FW_PHYSICAL_OUTPUTS_ENABLED=1` tetap compile error. Interlock/evaluator empat aktuator, MQ135 ADC diagnostik dan NH3 simulasi berlabel tetap dipertahankan.

## Pengujian aktual

| Pemeriksaan | Hasil aktual |
|---|---|
| Laravel PHPUnit penuh, final | **PASS 258 tests / 3.086 assertions**, exit0, 49,837s, SQLite memory; native runners current tersedia |
| Host PHP/C++ kontrak/firmware V1 | **PASS 49 tests** |
| Host PHP/C++ V2 | **PASS 12 tests** |
| Host PHP/C++ V2.1 | **PASS 7 tests** |
| I2C override native build | **PASS** override SDA4/SCL5 terbaca; physical=false |
| Compile safety guards | Default exit0; physical enabled dan V2.1 tanpa prerequisites **ditolak sesuai harapan** |
| ESP32 default | **PASS exit0**, flash577720/1310720, RAM36220/327680 |
| ESP32 V2.1, setelah perbaikan antrean | **PASS exit0**, flash602448/1310720, RAM44828/327680 |
| ESP8266 default | **PASS exit0**, flash355264/1048576 |
| ESP8266 V2.1, setelah perbaikan antrean | **PASS exit0**, flash355808/1048576; IRAM60115/65536 (91%) |
| Laravel Pint / git diff --check | **PASS** |
| Hash kontrak lama / index Git | **29 file identik**, tidak ada perubahan staged |

Tes V2.1 mencakup rollback/outer commit, auth/revocation/scope, retained, sequence/time replay, duplicate immutable reply, transport failure, session expiry, new boot, superseded request, ACK vs GPIO, dan C++ disabled ACK yang benar-benar diterima validator PHP/Laravel. Satu assertion retry awal gagal karena urutan key JSON; diperbaiki memakai canonical encoding, kemudian regresi penuh final di atas lulus. Tes host tidak mensimulasikan seluruh scheduler Arduino/socket/peripheral; compile bukan bukti jalur jaringan atau hardware live.

Toolchain lokal: Arduino CLI1.6.0, ESP32 core3.3.11, ESP8266 core3.1.2, Zig0.14.1, PHP8.3.30/PHPUnit12.5.43. Semua build board memakai `POULTRIQ_EXAMPLE_ONLY=1` agar tidak membaca `config.local.h`; build V2.1 memakai development/V2/V2.1/authorized-session compile flags, tanpa network enable dan tanpa upload. Flag compile trust hanya untuk build, bukan acceptance broker.

Bukti lokal ignored: `.runtime/phase8-4-v21/phpunit-final.log`, `host-v1.log`, `host-v2.log`, `host-v21.log`, `compile-indoor-default.log`, `compile-outdoor-default.log`, `compile-indoor-v21-final.log`, `compile-outdoor-v21-final.log`, `guards.json`, `i2c-override.json`. SHA baseline tersimpan di `baseline.json` pada direktori yang sama.

Perintah utama: `php vendor/bin/phpunit` dengan `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `DB_URL` kosong dan `POULTRIQ_NATIVE_RUNNER`, `POULTRIQ_NATIVE_V2_RUNNER`, `POULTRIQ_NATIVE_V21_RUNNER` menunjuk executable hasil build di `.runtime/phase8-4-v21`. Host: `python firmware/tests/test_contract.py --runner <native_runner>`, `test_v2.py --runner <native_v2_runner>`, `test_v21.py --runner <native_v21_runner>`. Board: Arduino CLI compile dengan fqbn `esp32:esp32:esp32` dan `esp8266:esp8266:nodemcuv2`, library `firmware/shared/PoultriqProtocol`, config CLI lokal `.runtime/phase8-3-tools/arduino-cli.yaml`.

## Daftar file berubah (30 termasuk checkpoint ini)

Modified tracked (12):

1. `app/Services/Integration/V2/Dispatcher.php`
2. `app/Services/Integration/V2/Feedback.php`
3. `app/Services/Integration/V2/Monitor.php`
4. `docs/POULTRIQ_PHASE8_4_SPEC.md`
5. `docs/firmware/POULTRIQ_FIRMWARE_CONTRACT_V2.md`
6. `firmware/docs/FIRMWARE_CHANGELOG.md`
7. `firmware/docs/HARDWARE_CONFIGURATION.md`
8. `firmware/docs/PHASE8_4_V2.md`
9. `firmware/outdoor_nodemcu/config.example.h`
10. `firmware/shared/PoultriqProtocol/src/PoultriqArduino.h`
11. `firmware/shared/PoultriqProtocol/src/PoultriqDefaults.h`
12. `firmware/shared/PoultriqProtocol/src/PoultriqV2.h`

File pemilik yang sudah untracked sebelum pekerjaan (1), ditambah catatan revisi:

13. `docs/POULTRIQ_PHASE8_4_CONTRACT_V2_1.md`

File baru (17):

14. `app/Services/Firmware/V21/Contract.php`
15. `app/Services/Integration/V21/Ingress.php`
16. `contracts/firmware/v2_1/contract-lock.json`
17. `contracts/firmware/v2_1/fixtures/actuator-ack.json`
18. `contracts/firmware/v2_1/fixtures/session-hello.json`
19. `contracts/firmware/v2_1/fixtures/session-ready.json`
20. `contracts/firmware/v2_1/schemas/actuator-ack.json`
21. `contracts/firmware/v2_1/schemas/session-hello.json`
22. `contracts/firmware/v2_1/schemas/session-ready.json`
23. `database/migrations/2026_12_01_000002_add_v21_enrollment_and_command_ack.php`
24. `docs/firmware/POULTRIQ_V2_1_CHANGESET1.md`
25. `firmware/shared/PoultriqProtocol/src/PoultriqV21.h`
26. `firmware/tests/backend_v21_validate.php`
27. `firmware/tests/native_v21_runner.cpp`
28. `firmware/tests/test_v21.py`
29. `tests/Feature/V21IntegrationTest.php`
30. `POULTRIQ_PHASE8_4_V2_1_CHECKPOINT.md`

## Belum diimplementasikan / blocker live dan relay

- Adapter ingress/publisher MQTT live, broker credential provisioning/ACL per-node, TLS/trusted transport acceptance, subscriber/scheduler produksi dan deployment VM tidak dikerjakan. Existing live gate tetap terkunci; belum ada bukti koneksi V2.1 nyata.
- Harus ada negative ACL tests anti-spoofing, validasi clock/NTP/TTL dan reconnect/reboot end-to-end, NVS/config/ACK/LCD melalui broker terisolasi sebelum aktivasi live. Tidak ada worker live untuk ready retry; saat ini duplicate hello memicu retry terbatas melalui fake boundary.
- Verifikasi PCB/SDA/SCL/scan I2C, polaritas, NO/NC, power-up/reset, rating suplai/beban/proteksi, interlock termasuk heater/exhaust, minimum runtime dan fail-safe offline masih menunggu tim hardware. IRAM ESP8266 91% perlu diperhatikan saat menambah library/fitur.
- Driver fisik/applied command ACK, pembacaan level GPIO dan feedback kontak/beban belum tersedia. GPIO-reported tetap unknown/null, physical_verified=false; requested/accepted tidak membuktikan relay bekerja.
- Kalibrasi MQ135/NH3 fisik, FCM sampai HP, Flutter, migrasi/rollback DB VM dan aktivasi live merupakan pekerjaan terpisah. **Berhenti di ChangeSet 1.**
