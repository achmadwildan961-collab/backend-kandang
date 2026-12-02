# POULTRIQ Phase E â€” handoff tim VM, NO-GO deployment

Tanggal: 2 Desember 2026. Finalisasi software terhadap HEAD lokal `0a924dc`;
lihat `../POULTRIQ_PHASE_E_SOFTWARE_FINAL_CHECKPOINT.md` untuk hasil run terbaru. Informasi VM1/VM2/VM3 berasal dari
laporan tim; **tidak ada akses atau perubahan VM selama pekerjaan ini**. Source integrasi tersedia
untuk staging loopback, bukan izin mengaktifkan broker/relay produksi. Lihat checkpoint E untuk tes aktual.

## Audit CURRENT / TARGET / GAP / RISK / DEPENDENCY / PROPOSED MIGRATION

CURRENT: V1 subscriber dan php-mqtt/client2.3 existing; V2 transactional outbox dan V2.1 handshake
teruji fake-only. MQTT3.1.1 subscriber menerima topic/content/retain, **tanpa username publisher**.
`CommitAwareMqttClient` existing menahan PUBACK sampai callback berhasil. `Boundary::canPublish()`
tetap gate simulation+unit test+SQLite memory+FakeMqttTransport; binding produksi tidak diganti.

TARGET: transport staging nyata berbasis library existing, identitas terverifikasi, config/session/ACK/
report/display dan light-only intent, tanpa GPIO driver. GAP baseline: autentikasi pesan dan worker nyata
belum ada; source Phase E kini menyediakan keduanya, tetapi acceptance broker nyata belum dilakukan.
RISK: spoofed topic, replay, retained command, outbox lama, overlap worker, transaksi belum commit,
DB failure setelah PUBACK, publis/ACK disalahartikan sebagai relay. DEPENDENCY: key provisioning,
ACL/password/TLS broker teruji, clock, DB backup/restore, firmware/profile acceptance.

PROPOSED MIGRATION yang telah dibuat: additive `2026_12_02_000001_add_signed_staging_delivery_channels.php`,
kolom transport_channel pada v2_deliveries/v21_session_replies; lease_token/lease_until/next_attempt_at/reason
pada v21_session_replies. Baris lama default simulation; **blocked/simulation tidak didrain ke signed staging**.
Migration hanya dieksekusi dalam database tes disposable. Tidak menyentuh sejarah sensor/telemetry.

## Identitas, topik, akun dan TLS

Framing E1 dan aturan byte MAC: [kontrak extension](firmware/POULTRIQ_PHASE_E_SIGNED_TRANSPORT.md).
Schema/fixture/lock V1/V2/V2.1 lama tidak diubah. Frame baru pada topic tambahan `/integration/v2/signed/â€¦`
membungkus byte payload JSON asli. MAC per-device mengikat logical topic, arah, kebijakan retain dan payload.
`Live\Identity` hanya dibuat setelah MAC cocok serta registry/coop/type valid. Config key dicabut/dirotasi
dan proses direstart untuk revocation; perubahan coop/type/registry diperiksa lagi di transaksi.

| Akun | Publish | Subscribe |
|---|---|---|
| poultry-backend | signed ready A/B, config A, light set A, display B | signed hello A/B, config ACK A, report A, command ACK A; V1 telemetry/status |
| ESP32_DEVICE_A | V1 telemetry/status sendiri; signed hello/ack/actuator status/actuator ack sendiri | signed ready/config/light set sendiri |
| ESP32_DEVICE_B | V1 telemetry/status sendiri; signed hello sendiri | signed ready/display sendiri |

Contoh [ACL](deployment/phase-e/mosquitto.acl.example), [broker](deployment/phase-e/mosquitto.conf.example),
[Supervisor](deployment/phase-e/supervisor.conf.example) **tidak dipasang**. ACL harness memvalidasi exact
allowlist dan menolak wildcard/extra rule; hash file bukan bukti broker benar-benar memuat file tersebut.
QoS1 PUBACK pun bukan bukti ACL publish diterima pada semua broker; negative test perlu observer independen.

Buat password broker berbeda per akun dan key aplikasi acak berbeda per node, di secret store di luar repo.
Jangan menyalin key publik test vector atau menaruh secret di shell history, argv, log, config cache/commit.
HMAC key adalah ASCII64 hex; contoh profil di bawah sengaja tidak memiliki secret yang valid.
Firmware `FW_E_SIGNING_KEY` harus diprovisi terpisah, tidak memakai MQTT password sebagai key HMAC.

Backend Phase E **hard-limit 127.0.0.1:18884..18889**, environment testing/staging, SQLite :memory: atau
MySQL localhost `smart_kandang_test`. Host VM1 192.168.18.66/192.168.56.10 dan port1883 ditolak.
Port1883 adalah plaintext, hanya rencana lab terisolasi; tidak untuk Internet. Sebelum LAN/VM:
siapkan TLS8883 dengan CA/server-name verification, per-device ACL/password, firewall, NTP dan bukti
negative test. Kode perlu review transport/TLS tersendiri sebelum memperluas gate; jangan mengganti
host/boolean untuk mengakali pembatasan loopback. Tidak ada TLS acceptance nyata pada Phase E.

## Preflight dan profil staging

Default V2/V2.1 live OFF, physical_outputs=false. Perintah terpisah:

```text
php artisan integration:v21-staging --profile=/run/poultriq-staging/profile.json --preflight
php artisan integration:v21-staging --profile=/run/poultriq-staging/profile.json --once --max-seconds=30
```

Perintah pertama **tanpa jaringan**. Perintah kedua hanya setelah broker lokal disposable disiapkan
dan preflight lulus. File profil owner-only (Linux0600; Windows ACL harus diverifikasi) maksimal8KiB:

```json
{
  "v2_enabled": false,
  "v21_enabled": false,
  "acceptance": null,
  "physical_outputs": false,
  "host": "127.0.0.1",
  "port": 18885,
  "username": "poultry-backend",
  "password": null,
  "client_id": "poultriq-e-staging",
  "acl_file": "/run/poultriq-staging/mosquitto.acl",
  "acl_sha256": null,
  "devices": {}
}
```

Setelah review isolated lab, isi kedua enable flag, acceptance `phase_e_isolated_staging`, hash ACL
yang telah dicek, password serta devices berisi coop_id1/type/key sesuai kontrak. Perubahan satu boolean
tidak cukup. Jalankan dengan environment proses tersendiri APP_ENV=staging, DB_* khusus test DB,
CACHE_STORE=file/database/redis dan namespace terpisah; jangan memakai .env proyek/VM3.
Loader profil tidak mengubah DB config. Middleware `LoadStagingProfile` kini tersedia hanya untuk
keenam route `integration/v2`, sesudah autentikasi/active; policy Admin/coop tetap berlaku.
Aktivasi software API staging memakai **environment proses**, bukan request/header atau `.env`:

```text
POULTRIQ_STAGING_PROFILE=/run/poultriq-staging/profile.json
POULTRIQ_STAGING_PROFILE_SHA256=<SHA256 file final yang direview>
```

Set pasangan yang sama pada API dan worker. Worker memuat pasangan ini otomatis; `--profile` jika
masih diberikan harus menunjuk file yang sama. Profil pinned harus berisi seluruh field contoh,
berada di luar repository/document root, owner-only, <=8192 byte, dan lulus semua preflight lama.
Hash diperiksa atas byte yang benar-benar dibaca. File berubah tanpa digest baru ditolak;
config dikembalikan jika validasi gagal dan setelah request API, termasuk exception downstream.
Environment hanya sebelah/blank, profil invalid, production environment, atau koneksi API dengan
REMOTE_ADDR selain 127.0.0.1 ditolak 503 generik. Forwarded headers tidak membuka pembatasan.
Default tanpa pasangan env tetap OFF. Tidak ada secret/path yang dikembalikan di respons.

Gunakan web listener staging yang benar-benar bind loopback; jangan meneruskan proxy publik ke
listener ini. Target runtime PHP-FPM/request-isolated; Octane/coroutine concurrency belum diterima.
Konfigurasi DB test, cache/namespace dan APP_ENV harus sama di service API dan worker. Jangan
memasukkan profil secret ke config cache/log. Windows DACL owner-only wajib diverifikasi operator;
mode POSIX diperiksa otomatis. API tidak membuka MQTT dan hanya menyimpan pending outbox.

Saat rotasi: hentikan API staging + worker, cabut akun/key lama, tulis profil final owner-only,
review hash/ACL, pasang digest yang sama di kedua service dan restart keduanya. Worker memakai
snapshot startup; tidak ada hot reload otomatis. `--profile` tanpa pasangan env tetap tersedia
untuk preflight/CLI isolated legacy; jangan memakai mode tersebut untuk deployment API+worker
bersama. Bootstrap service/web **belum dipasang** dan bukan izin deployment.
Jika API masih default, configuration tersimpan blocked dan sengaja tidak akan dikirim; simpan versi
baru melalui Admin setelah lingkungan staging dikonfigurasi. Jangan bulk-update blocked menjadi pending.

## Worker, outbox dan scheduler

`integration:v21-staging` adalah worker terpisah dari `mqtt:listen` V1. Persistent subscriber client ID
`{client_id}-sub`; publisher `{client_id}-pub` bersesi bersih, outbox menjadi sumber retry durable.
Connect/socket/ACK wait dibatasi; koneksi gagal retry backoff1..10s, error disanitasi. Tidak log payload/key.
Worker memakai shared atomic lock90s, sesi dibatasi45s sebelum reconnect/reacquire; SIGTERM/SIGINT ditangani.
Gunakan satu worker untuk profile/client_id dan shared cache yang sama, bukan array cache antarproses.

Tick worker setiap1s memproses maksimal satu ready dan satu delivery, agar tidak menahan loop socket lama.
Refresh auto-light/display setiap10s. Ready retry immutable maksimal3, lease10s, jeda5s, hanya selama
challenge hello belum30s. Expiry/failed disimpan; stale lease dapat direclaim setelah restart.
Pemilihan antrean melewati lease aktif dan retry yang belum jatuh tempo; sesi belum tersedia/kedaluwarsa
ditunda sebelum pemilihan berikutnya agar satu perangkat tidak menghambat perangkat lain.
V2 delivery tetap memakai lease/attempt/version/current boot/expiry dan revalidation setelah connect;
publish terjadi di luar transaksi pembuat row. ACK/config report tidak disamakan dengan applied GPIO.
Ready PUBACK membuat lease backend tersedia, tetapi bukan heartbeat; firmware harus menerima ready
yang cocok challenge sebelum menerima config/command. Status online membutuhkan feedback sah/fresh.

Scheduler Laravel existing `everyTenSeconds()` bergantung pada proses schedule:run yang bertahan untuk
sub-minute tasks. Cron sekali per menit bukan bukti job selesai setiap10s. Phase E tidak bergantung
pada cron tersebut: loop worker menangani cadence-nya. Jangan menjadwalkan worker via cron tiap menit
atau menghidupkan dispatcher kedua dengan profile sama. Scheduler/queue legacy tetap untuk V1/fake;
leases dan transport_channel memisahkan efek, bukan alasan menjalankan dua otoritas light otomatis.
Queue job fake tidak dijadwalkan oleh staging live save. Existing notification/FCM tidak diaktifkan.

Publikasi dan commit DB bukan transaksi atomik lintas broker/database. Crash sesudah broker menerima
tetapi sebelum pencatatan menghasilkan pengiriman ulang payload/ID yang sama, dibatasi expiry; parser
device/receipt dedup wajib. Revalidation memperkecil race supersession, bukan jaminan exactly-once
terhadap proses lain. Uji concurrency broker/DB nyata dan boot race tetap gerbang sebelum deployment.

## Backup, migrasi dan rollback â€” rencana, bukan eksekusi VM

1. Tim mencatat commit/dependency aktual VM2 (laporan:26cd1f6), git status dan service config; jangan
   menimpa perubahan lokal. Persetujuan deployment baru diperlukan untuk VM1/VM2/VM3.
2. Backup DB VM3 + secret/service config dengan akses terbatas; verifikasi checksum dan **restore** ke
   instance disposable. Keberadaan backup saja bukan bukti bisa dipulihkan.
3. Dry-run migrasi Aâ€“C/V2/V2.1 dan E pada hasil restore. E menambah channel/lease; tidak backfill history,
   tidak reinterpretasi ADC sebagai lux/ppm. Periksa indexes/foreign keys dan native MySQL transactions.
4. Jadwalkan migrasi VM hanya sesudah approval; seluruh live gate tetap OFF dan V1 ingestion dipantau.
5. Jika rollback aplikasi: hentikan worker E, cabut profil/key/broker account E, kembali ke kode sebelumnya
   dengan tabel additive dibiarkan terlebih dahulu. Jangan rollback migration saat worker/ACK aktif.
6. Rollback migration E membuang metadata channel/lease E saja; data V2 lama tetap. Roll-forward E memberi
   default simulation sehingga row lama tidak otomatis kembali live. Backup metadata diperlukan jika
   ingin audit penuh. Jangan menghapus readings atau menjalankan migrate:fresh pada DB proyek/VM.

## Smoke test tim, semua relay OFF

- Broker disposable: akun dummy unik, ACL contoh, persistence folder khusus, anonymous/wrong-password
  ditolak. Backend observer harus membuktikan A tidak bisa menulis B, B tidak bisa report A, node tidak
  bisa publish config/command, dan akun anonim tidak bisa subscribe. Uji subscription denial juga.
- Native/mock virtual nodes menandatangani hello; lihat ready dengan boot/challenge/sequence cocok.
  Uji unsigned/bad-MAC/direction mismatch/raw topic, retained hello/report/ACK dan replay setelah expiry.
- Admin simpan configuration versi baru; bandingkan payload_hash; retained config hanya untuk device
  ter-enroll; simulasikan config ACK applied/NVS. Tidak boleh menghasilkan gpio_reported bool.
- Perintah lampu TTL pendek: expected ACK rejected/physical_outputs_disabled; requested, ACK dan GPIO
  ditampilkan terpisah. Coba command expired, config superseded, user assigned non-Admin, revocation.
- Outdoor: complete-batch lima DHT22 server -> display indoor; AHT20 outdoor terpisah. Missing/stale
  indoor `--`; enrollment Outdoor bukan heartbeat sensor. Jangan merata-ratakan dua node.
- Putus broker/database, restart worker dan board virtual; periksa pending/failed/expired, tidak ada
  PUBACK sebelum DB commit, tidak ada command boot lama terkirim setelah enrollment baru, duplicate
  response tidak memperpanjang TTL. Periksa backlog/lease/config ACK timeout.
- Setelah signed build kedua board disetujui, lakukan compile dan bench sensor tanpa GPIO/upload otomatis.
  PCB heater25/cooling26/exhaust27/light32; SDA5/SCL4 masih memerlukan pengukuran/scan fisik.

## Mematikan E tanpa mengganggu V1 dan kriteria GO/NO-GO

Hentikan hanya service signed staging, cabut profil/keys E, pertahankan `mqtt:listen` V1 beserta
subscription/credentials lamanya. Jangan mematikan listener produksi atau menghapus retained topic
secara massal. Profil OFF tidak mendrain row lama ketika dinyalakan ulang; seluruh expiry tetap berlaku.

**NO-GO VM/board fisik saat ini**: belum ada bukti broker lokal nyata/ACL/password/TLS, provisioning
hardware, runtime socket/peripheral, maupun concurrency MySQL+MQTT end-to-end. Preflight yang lulus
di mock bukan GO produksi. GO uji loopback memerlukan broker disposable dan negative tests di atas.
**Broker acceptance: NOT TESTED.** Tidak ditemukan broker lokal terisolasi yang tersedia; tes transport
memakai mock. Smoke MySQL memakai server disposable nyata dengan broker mock, bukan bukti MQTT live.
GO deployment kelak memerlukan persetujuan pemilik, restore backup, staging end-to-end, keamanan
transport/ACL, acceptance firmware/clock/NVS dan strategi rollback. GPIO tetap hard-locked bahkan
jika jalur komunikasi lulus; aktivasi relay merupakan fase terpisah dengan acceptance hardware.
