# POULTRIQ Phase 8.4 — FASE E checkpoint

Tanggal: 2 Desember 2026 (Asia/Jakarta). Status: verifikasi software staging selesai;
**NO-GO aktivasi VM, broker live dan relay fisik. Broker acceptance: NOT TESTED.**

## Workspace dan batas pekerjaan

- Workspace aktual: `D:/FlutterProjects/smart-kandang-backend`.
- Branch: `feat/phase8-4-abc-checkpoint`, baseline HEAD `e6c1892`.
- Worktree A `D:/FlutterProjects/smart-kandang-backend-phase8_4_a` berada di detached `26cd1f6`; tidak disentuh.
- Pekerjaan dilanjutkan dari perubahan lokal FASE E, tanpa reset, implementasi ulang atau penggantian baseline.
- Tidak ada stage/commit/push/merge/deploy, akses VM, migrasi DB produksi, upload board atau aktivasi relay.
- `.env`, kredensial, `config.local.h`, `.env.example` dan Flutter tidak diubah.

## CURRENT / TARGET / GAP / RISK / DEPENDENCY / PROPOSED MIGRATION

CURRENT baseline: MQTT V1 existing; V2 outbox dan V2.1 session/ACK diuji dengan transport fake.
TARGET: jalur MQTT staging terpisah dengan identitas terverifikasi, retry durable dan perangkat tetap aman.
CURRENT hasil: adapter library MQTT existing, HMAC per-device, worker dan profil staging terproteksi
tersedia; default seluruh gate OFF. GAP: broker nyata, provisioning hardware, TLS/LAN/VM dan web
bootstrap staging belum diterima. RISK: topic spoofing, replay, lease/retry starvation, ACK salah
dianggap GPIO dan crash antara publish/commit. DEPENDENCY: broker disposable/ACL, key distribution,
clock, restore backup, acceptance firmware dan hardware. PROPOSED MIGRATION: additive channel delivery
dan metadata lease/retry session reply; hanya dijalankan pada DB tes disposable.

## Hasil implementasi dan audit antrean terakhir

- `Live\Identity` hanya terbit setelah MAC sah, registry device, coop dan role cocok; topic saja bukan autentikasi.
- E1 menggunakan HMAC-SHA256 atas arah, logical topic, kebijakan retained dan byte JSON asli.
  Frame `64 hex MAC + LF + JSON`, maksimum 2048 byte; key ASCII 64 lowercase hex, unik per-device.
- Topic signed tambahan mempertahankan schema JSON/fixture/lock V1/V2/V2.1. Unsigned/raw V2 ditolak
  pada signed build; V1 tetap melalui jalur lama, tanpa klaim autentikasi HMAC tambahan untuk V1.
- Validator session/boot/sequence/TTL/replay existing tetap digunakan. Scope/key/current config dan
  boot diperiksa ulang sebelum publish, termasuk sesudah connect; command non-retained.
- Config ACK (NVS), command ACK, requested state dan GPIO-reported tetap terpisah. Report GPIO boolean
  ditolak pada staging ini; lampu tidak diklaim aktif. MQ135 tetap ADC, NH3 hanya simulasi berlabel.
- Outbox memakai `transport_channel`, lease, attempt, TTL dan idempotency; publish di luar transaksi
  pembuat row. Baris `blocked`/`simulation` lama tidak dipindahkan atau dikirim otomatis.
- Perbaikan antrean terakhir: Dispatcher melewati lease aktif; sesi unavailable/expired diberi
  `next_attempt_at`. Sweep ready melewati lease aktif/retry belum jatuh tempo. Dua tes memastikan
  antrean perangkat lain tetap diproses saat worker membatasi satu item per tick.
- Session-ready retry immutable, maksimal tiga attempt; challenge/expiry dan stale lease diperiksa.
  PUBACK tidak dianggap heartbeat/physical feedback. DB failure menahan subscriber PUBACK.
- Worker terpisah dari V1, reconnect/backoff, persistent subscriber, shared lock dan cadence terbatas.
  Tidak mengikat virtual adapter ke dispatcher produksi atau mengubah gate fake existing.
- Audit ulang tidak memerlukan perubahan implementasi tambahan; dokumentasi handoff diperjelas.

## Hasil pengujian aktual

Log lokal tersimpan di `.runtime/phase8-4-e/` (ignored, bukan artefak deploy).

| Pemeriksaan | Hasil aktual | Bukti |
|---|---|---|
| Laravel staging setelah perbaikan antrean, dijalankan ulang | PASS 17 tests / 181 assertions | `phpunit-targeted-resume.log` |
| Laravel full regression setelah perbaikan antrean, dijalankan ulang | PASS 275 tests / 3267 assertions, 84.687 detik | `phpunit-resume.log` (run sebelumnya juga PASS: `phpunit-final.log`) |
| Firmware host V1 | PASS 49 tests | `host-v1.log` |
| Firmware host V2 | PASS 12 tests | `host-v2.log` |
| Firmware host V2.1 | PASS 7 tests | `host-v21.log` |
| Framing HMAC PHP/C++/Python dan vector | PASS 4 host tests; cross-language juga tercakup Laravel | `host-e-final.log`, staging test |
| Compile safety guard | PASS default; physical enable dan signed tanpa prasyarat ditolak compiler | `guards.json` |
| MySQL 8.4.3 isolated smoke | PASS migration, rollback/roll-forward E, session/config/ACK/dedup, outer rollback, no GPIO; broker MOCK | `mysql/smoke.log` |
| Default CLI preflight | PASS fail-closed, exit 1 NO-GO tanpa koneksi broker | `default-preflight.log` |
| Pint dirty test dan whitespace diff | PASS | `pint-resume.log`, `git diff --check` |
| Broker MQTT nyata / ACL broker / TLS / reconnect end-to-end | **NOT TESTED** | Broker lokal terisolasi tidak tersedia |
| VM, board runtime, physical relay | **NOT TESTED / tidak dijalankan** | Di luar izin fase ini |

Full suite mencakup regresi kontrak PHP/C++, V1/V2/V2.1, RBAC, session/expiry/replay, HMAC/scope/
retained/revocation, outbox rollback, reconnect mock, PUBACK timeout, lease recovery dan fairness.
SQLite `:memory:` dipakai untuk Laravel; server MySQL disposable memakai port 33387 dan datadir
`.runtime/phase8-4-e/mysql/data`, telah dihentikan secara normal. Tidak ada DB proyek/VM yang dimigrasi.

Compile Arduino CLI 1.6.0, ESP32 core 3.3.11 dan ESP8266 core 3.1.2, semua exit 0:

| Board / profil | Flash byte | RAM byte | Log |
|---|---:|---:|---|
| ESP32 default | 577720 | 36220 | `compile-indoor-default-final.log` |
| ESP32 V2.1 | 602448 | 44828 | `compile-indoor-v21-final.log` |
| ESP32 signed E1 | 602504 | 47100 | `compile-indoor-signed-final.log` |
| ESP8266 default | 355264 | 33160 | `compile-outdoor-default-final.log` |
| ESP8266 V2.1 | 355808 | 41744 | `compile-outdoor-v21-final.log` |
| ESP8266 signed E1 | 355856 | 44016 | `compile-outdoor-signed-final.log` |

Semua memakai example-only config dan network default OFF; signed memakai dummy public test key.
Tidak ada upload. Compile membuktikan build, bukan konektivitas/peripheral runtime; ESP8266 IRAM 91%.

## Kompatibilitas dan safety gates

- SHA256 36 artefak kontrak firmware lama cocok baseline; tidak ada penghapusan/rename schema lama.
- `Boundary::simulation()`/`canPublish()` tetap gate fake-only; signed staging memakai gate terpisah.
- `integration_live.v2_enabled=false`, `v21_enabled=false`, `physical_outputs=false`, acceptance null,
  devices kosong dan secret kosong. Gate memerlukan loopback 127.0.0.1:18884..18889 serta DB terisolasi.
- Firmware `FW_NETWORK_ENABLED=0`, `FW_E_SIGNED_TRANSPORT=0`, `FW_PHYSICAL_OUTPUTS_ENABLED=0`;
  percobaan mengaktifkan physical outputs tetap compile error, tanpa bypass.
- Mapping PCB tetap heater GPIO25, cooling_fan GPIO26, exhaust_fan GPIO27, light GPIO32.
  Outdoor SDA GPIO5 / SCL GPIO4 configurable; verifikasi fisik tetap pending. BMP280 tidak ditambahkan.

## Belum diimplementasikan / blocker acceptance

1. Broker disposable nyata tidak ditemukan (Mosquitto/Docker tidak tersedia); password/ACL denial,
   retained delivery, reconnect socket dan concurrency MySQL+MQTT belum diuji end-to-end.
2. TLS/LAN/VM transport di luar gate loopback belum diimplementasikan/disahkan. Tidak boleh mengubah
   boolean/host untuk melewati gate. Belum ada izin deploy ataupun bukti restore backup VM.
3. Provisioning/rotasi HMAC dan broker credentials pada board belum dilakukan; perubahan profil/key
   memerlukan restart proses. Bootstrap web staging yang memuat profil sama belum dipasang.
4. Runtime clock/NVS/peripheral, polaritas relay, wiring/catu daya, interlock dan physical feedback
   memerlukan acceptance hardware. MQ135 belum memiliki bukti kalibrasi ppm.
5. Publikasi broker dan transaksi DB tidak atomik; dedup/TTL menangani retry, bukan jaminan exactly-once.
   Race lintas proses dan beban broker nyata masih perlu diuji sebelum deployment.

Handoff lengkap: [POULTRIQ_PHASE_E_VM_HANDOFF.md](docs/POULTRIQ_PHASE_E_VM_HANDOFF.md), termasuk
akun/ACL, protected profile, worker/scheduler, backup/restore/migration/rollback dan smoke test relay OFF.
FASE E berhenti pada checkpoint; tidak memulai aktivasi live, Flutter atau deployment.

## Daftar file berubah

Daftar berikut mencakup seluruh delta FASE E terhadap HEAD: 39 file (12 modified, 27 untracked),
bukan hanya penulisan checkpoint terakhir. Git index kosong; seluruh perubahan belum di-commit.

- `app/Console/Commands/IntegrationLive.php`
- `app/Http/Controllers/Api/IntegrationV2Controller.php`
- `app/Services/Integration/Live/Acl.php`
- `app/Services/Integration/Live/Channel.php`
- `app/Services/Integration/Live/Envelope.php`
- `app/Services/Integration/Live/Factory.php`
- `app/Services/Integration/Live/Identity.php`
- `app/Services/Integration/Live/Preflight.php`
- `app/Services/Integration/Live/Profile.php`
- `app/Services/Integration/Live/ReadyDelivery.php`
- `app/Services/Integration/Live/Receiver.php`
- `app/Services/Integration/Live/Sweep.php`
- `app/Services/Integration/Live/Transport.php`
- `app/Services/Integration/Live/Worker.php`
- `app/Services/Integration/V2/Boundary.php`
- `app/Services/Integration/V2/Configuration.php`
- `app/Services/Integration/V2/Dispatcher.php`
- `app/Services/Integration/V2/Display.php`
- `app/Services/Integration/V2/Feedback.php`
- `app/Services/Integration/V2/Lighting.php`
- `app/Services/Integration/V21/Ingress.php`
- `config/integration_live.php`
- `contracts/firmware/signed_e1/contract-lock.json`
- `contracts/firmware/signed_e1/vectors.json`
- `database/migrations/2026_12_02_000001_add_signed_staging_delivery_channels.php`
- `docs/deployment/phase-e/mosquitto.acl.example`
- `docs/deployment/phase-e/mosquitto.conf.example`
- `docs/deployment/phase-e/supervisor.conf.example`
- `docs/firmware/POULTRIQ_PHASE_E_SIGNED_TRANSPORT.md`
- `docs/POULTRIQ_PHASE_E_VM_HANDOFF.md`
- `firmware/docs/FIRMWARE_CHANGELOG.md`
- `firmware/shared/PoultriqProtocol/src/PoultriqArduino.h`
- `firmware/shared/PoultriqProtocol/src/PoultriqDefaults.h`
- `firmware/shared/PoultriqProtocol/src/PoultriqSigned.h`
- `firmware/tests/native_v21_runner.cpp`
- `firmware/tests/test_phase_e.py`
- `POULTRIQ_PHASE8_4_E_CHECKPOINT.md`
- `tests/Feature/LiveIntegrationTest.php`
- `tests/Support/phase_e_mysql.php`
