# V2.1 ChangeSet 1 — implementasi tambahan, live tetap terkunci

Tanggal: 2 Desember 2026 (Asia/Jakarta). Baseline `8b7938d`. Dokumen revisi pemilik:
[V2.1](../POULTRIQ_PHASE8_4_CONTRACT_V2_1.md). Ini mencatat keputusan wire baru yang
diizinkan oleh bagian 6 dokumen tersebut; tidak mengubah schema/fixture/hash/lock V1 atau V2.

## Audit dan klasifikasi

CURRENT: B memakai pin heater25/light26/cooling27/exhaust32, C tidak punya wire enrollment/ACK lampu.
TARGET: PCB heater25/cooling26/exhaust27/light32, handshake boot dan ACK command terpisah.
GAP: identitas/session freshness dan command acknowledgement perlu persistence serta parser kedua sisi.
RISK: spoofed payload identity, retired boot, retained/replayed command, ACK disalahartikan sebagai relay.
DEPENDENCY: credential-scoped ACL/TLS, provisioning, wiring/polaritas/boot/load acceptance.
PROPOSED MIGRATION yang diimplementasikan: extension kontrak terpisah, migration additive,
internal trusted ingress + fake reply transport, firmware V2.1 opt-in dan pengujian tanpa output fisik.

**FIRMWARE_SYNC_REQUIRED**: pin mapping sebelum 25/26/27/32 dalam urutan heater/light/cooling/exhaust
menjadi **25/32/26/27**; JSON/API names sama. SDA/SCL sebelumnya4/5 menjadi5/4 (D1/D2) menurut
laporan tim, tetap overridable dan belum diverifikasi. AHT20 0x38, BH1750 0x23, LCD 0x27.
BMP280 tidak diimplementasikan. **NO_FIRMWARE_CHANGE** pada telemetry/API V1 dan payload strict V2.
**FIRMWARE_SYNC_REQUIRED** untuk topic baru; **FIRMWARE_DECISION_REQUIRED** untuk live identity/ACL
dan driver fisik. Tidak ada pemetaan otomatis ventilation_fan_1/2 ke peran PCB.

## Wire locked untuk extension saja

Folder `contracts/firmware/v2_1`, package `2.1.0-changeset1`; `schema_version=2`,
`contract=phase8_4_demo_v2_1`. Topic prefix sama: `smart-kandang/coops/{coop}/devices/{identifier}/integration/v2/`.
Tiga suffix baru QoS1 **non-retained**: `session/hello`, `session/ready`, `actuator/ack`.
Schema/fixture masing-masing `session-hello.json`, `session-ready.json`, `actuator-ack.json`.

Semua field contoh proposal dipertahankan; field tambahan berikut dikunci eksplisit pada extension:

| Pesan | Field/kebijakan tambahan |
|---|---|
| hello | `sequence` counter boot bersama ACK/report, `expires_at`, TTL 1..30s |
| ready | `hello_message_id` mengacu challenge hello, `sequence` echo sequence hello, TTL 1..120s |
| command_ack | `expires_at`, TTL 1..30s dan tidak boleh melewati expiry command |

Semua object strict tanpa unknown keys; UUID, integer1..2147483647, waktu kalender UTC whole seconds
sampai 2038 dan scope exact. UUID bukan autentikasi. Hello perlu timestamp lebih baru dari hello
terakhir device, termasuk pergantian boot; tidak menggabungkan heartbeat dengan enrollment.
Ready hanya dapat diterima untuk challenge/sequence/boot yang sedang menunggu, dari transport
tepercaya, sebelum challenge berumur30s. Duplicate ready identik tidak memperpanjang lease;
collision, retained, expired, old challenge, disconnect replay ditolak. Lease maksimal120s.
Firmware renew saat sisa lease<=30s, attempt hello paling cepat30s, sequence tidak wrap.

ACK lampu: accepted => reason=null, gpio_state=null; rejected => reason enum, gpio_state=null;
applied => reason=null, gpio_state bool. Schema applied disediakan untuk kontrak masa depan,
tetapi **backend ChangeSet1 menolak applied** karena driver fisik belum disahkan. Firmware saat ini
hanya menghasilkan rejected/physical_outputs_disabled setelah command valid; tidak menghasilkan
GPIO palsu. Invalid/untrusted/retained command dibuang tanpa acknowledgement yang mengaku valid.
Reason enum: physical_outputs_disabled, invalid, expired, unauthorized, mode_mismatch,
version_mismatch, replay. GPIO status tetap dari V2 report, tidak diisi oleh command ACK.

## Backend dan persistence

`V21\Ingress::ingest(Device, topic, payload, retained, StagingIdentity?)` adalah internal boundary,
bukan endpoint HTTP/subscriber produksi. Memakai Boundary::authenticate existing: test simulation
SQLite memory atau capability StagingIdentity virtual terautentikasi, revocable dan scoped.
Broker biasa tidak mengirim username publisher; tidak ada pengambilan identity dari payload/topic saja.
`Boundary::canPublish()` **tidak diubah**, tetap fake-only + unit test + SQLite :memory:.

Migration baru menambah protocol/enrolled_until nullable pada v2_sessions (legacy null tetap berlaku),
v21_session_replies (immutable hash, bounded3 publish attempts, status blocked/pending/published),
dan v21_command_acks. Hello/ACK memakai v2_receipts sehingga collision dan shared sequence lintas
V2/V2.1 terdeteksi. Hanya outer commit dapat publish ready. Duplicate fresh hello dapat mengulang
ready yang sama sampai3attempt, tanpa memperpanjang expiry. Failed reply tidak menandai sesi ready.
Default blocked reply tidak pernah didrain setelah flag berubah.

New boot meretire sesi lama, menghapus current GPIO report dan membatalkan command; hanya config
current belum expired yang boleh disinkronkan ulang. Sesi V2.1 expired memblokir publish/feedback
dan membuat status bukan online. Hello/ready tidak mengubah device heartbeat/last_feedback_at.
ACK harus berasal dari sesi Indoor enrolled, sequence/time increasing, current config/version,
latest active light request dengan delivery published/in-flight, bukan retained dan belum expired.
Terminal rejection tidak boleh kembali accepted. Tidak ada replay command setelah boot/expiry.

Monitor API existing tetap: requested = intent aktif; acknowledged = bool intent hanya bila
ACK accepted sah/fresh; acknowledgement_status accepted/rejected/unknown; reason terpisah;
gpio_reported hanya dari V2 report, physical_verified=false. Legacy V2 tanpa enrollment extension
tetap acknowledged=null/unsupported_by_v2_wire. Tidak ada nama actuator/API yang diganti.

## Firmware dan gate

`FW_V21_INTEGRATION=0` default; enable build memerlukan FW_V2_INTEGRATION dan FW_DEVELOPMENT.
`FW_V2_AUTHORIZED_SESSION` tetap default0 dan merupakan prasyarat trust transport yang belum boleh
diaktifkan pada broker nyata sebelum ACL/enrollment acceptance. Ready tidak mengaktifkan relay.
Runtime kedua board dapat hello/ready; hanya Indoor menghasilkan ACK command. Pending messages
bounded, expiry-aware, dan sequence tetap satu counter dengan config ACK/report. Disconnect
membuang enrollment dan light validity; GPIO driver tetap DisabledRelays tanpa GPIO calls.
`FW_PHYSICAL_OUTPUTS_ENABLED=1` tetap compile error, bukan saklar aktivasi.
NVS/config/telemetry V2/V1, MQ135 ADC dan simulated NH3 berlabel tetap sama.

## Bukan bagian ChangeSet1

Live subscriber/publisher, provisioning credential, konfigurasi ACL/VM/migration produksi,
FCM/Flutter, flash/upload board, penerapan driver GPIO dan acceptance kontak/beban fisik tidak
dikerjakan. Belum ada bukti SDA/SCL scan, polaritas, tegangan, boot/reset relay, interlock
heater/exhaust atau notifikasi sampai HP. Tes SQLite/host/compile tidak membuktikan hardware live.
