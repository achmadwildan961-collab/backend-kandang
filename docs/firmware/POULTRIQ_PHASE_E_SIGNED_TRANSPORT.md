# Phase E signed transport extension — lab only, relay OFF

Tanggal: 2 Desember 2026. Baseline `e6c1892`. **FIRMWARE_SYNC_REQUIRED** untuk framing baru;
**NO_FIRMWARE_CHANGE** pada JSON/schema/fixture/lock V1, V2, V2.1 existing.
**FIRMWARE_DECISION_REQUIRED** untuk provisioning, broker/TLS dan penerimaan perangkat nyata.

Before: subscriber MQTT 3.1.1 menerima topic/content/retain, tanpa username publisher;
V2.1 hanya mengandalkan capability virtual atau test fake. After: jalur staging terpisah
memverifikasi HMAC sebelum menghasilkan `Live\Identity`, lalu memakai ingress/validators yang sama.
Tidak membuat `StagingIdentity` dari topic. `Boundary::canPublish()` tetap persis gate fake lama.

## Framing E1 (bukan perubahan JSON strict)

Logical topic `P/integration/v2/S` menjadi wire topic `P/integration/v2/signed/S`.
`P=smart-kandang/coops/1/devices/{registered_identifier}`. Suffix yang diizinkan:

| Arah | Indoor | Outdoor |
|---|---|---|
| up | session/hello, ack, actuator/status, actuator/ack | session/hello |
| down | session/ready, config/threshold, actuator/set | session/ready, display |

Wire payload adalah 64 karakter hex lowercase HMAC, byte LF, kemudian **byte JSON strict asli**.
Panjang total maksimal2048 byte. Tidak ada key JSON baru. Semua pesan QoS1.
Kunci per perangkat: 64 karakter hex lowercase yang dibangkitkan acak di luar repository;
**64 byte ASCII tersebut digunakan sebagai key HMAC, bukan hex-decoded**. Jangan berbagi key antar node.

Input HMAC-SHA256 tepat (UTF-8/ASCII):

```text
poultriq-e1\n{up|down}\n{logical_topic}\n{retention_policy}\n{raw_json}
```

Tidak ada LF tambahan setelah JSON kecuali LF memang bagian dari raw_json yang ditandatangani.
Retention policy = `1` hanya config/threshold, selain itu `0`. MQTT dapat meneruskan retained
publication ke subscriber yang sudah tersambung dengan bit RETAIN=0; karena itu yang ditandatangani
adalah kebijakan topik. Ingress/firmware menolak actual retained untuk semua non-config.
Config boleh RETAIN=0/1 namun tetap perlu enrollment, versi/hash/expiry dan izin config retained V2.

MAC membuktikan pemegang secret terprovisi untuk registry device/coop/type, bukan membuktikan
username broker. Scope, arah, suffix dan JSON terikat dalam MAC, compare constant-time. Topic saja
tidak menjadi bukti. Replay MAC identik tetap melewati UUID/hash/sequence/boot/TTL/dedup existing;
tidak memperpanjang lease atau heartbeat. Revocation registry/scope diperiksa ulang di transaksi.
Rotasi/pencabutan key memerlukan distribusi ulang profile dan restart semua proses pemakainya;
jangan menganggap perubahan file secret otomatis dibaca ulang oleh proses yang sudah berjalan.

Backend memakai `hash_hmac`; firmware memakai HMAC atas SHA256 existing. Vector independen Python
dan pertukaran frame PHP/C++ diuji; ini bukan sertifikasi atau audit kriptografi eksternal.
HMAC tidak mengenkripsi kredensial/telemetry. TLS dan ACL tetap diperlukan di luar loopback.

## Firmware

`FW_E_SIGNED_TRANSPORT=0` default. Opt-in memerlukan development+V2.1. `FW_E_SIGNING_KEY` default
kosong sehingga gagal tertutup. Header board local tidak diubah dalam pekerjaan ini. Provisioning
key perlu proses terpisah, jangan memakai key publik dari test vector pada perangkat nyata.
Flag `FW_V2_AUTHORIZED_SESSION` existing tetap prerequisite; signed framing tidak menyalakan relay.
Signed build hanya subscribe topic signed; raw V2 inbound ditolak. Telemetry/status V1 tetap raw
dan tidak memperoleh klaim autentikasi HMAC baru. MQ135 tetap ADC; GPIO driver tetap disabled.

Config/report/ACK/LCD tetap memakai parser V2/V2.1 existing setelah frame diverifikasi. Indoor
command sah masih menghasilkan `rejected/physical_outputs_disabled`, gpio_state=null. Laravel
signed ingress juga menolak report yang mengklaim GPIO bool selama driver ini belum disahkan.
Config ACK applied berarti NVS/config, bukan GPIO atau kontak relay.

## Batas aktivasi

Backend sengaja hard-limit ke 127.0.0.1:18884..18889 dan SQLite :memory: atau MySQL
`smart_kandang_test` di localhost. Kode ini belum mengizinkan board fisik/LAN/VM1. Untuk tahap
berikutnya perlu review transport tepercaya, TLS, provisioning dan bukti broker/ACL nyata;
jangan memperluas allowlist alamat sebagai jalan pintas. Port1883 VM1 tetap ditolak.
