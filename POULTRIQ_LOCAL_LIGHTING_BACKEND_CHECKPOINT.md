# Checkpoint backend LOCAL AUTO lighting — 8 Desember 2026

Baseline `9714a7e`, branch existing `feat/phase8-4-abc-checkpoint`; working tree awal bersih.
Implementasi sebelumnya dipertahankan. Tidak ada stage/commit/push/deploy, perubahan Flutter/firmware,
`.env`, kredensial/IP, atau aktivasi broker/relay. Semua perubahan masih lokal.

## Audit dan hasil

- CURRENT: tiga REST lighting sudah ada, authority legacy backend_light, signed transport/outbox V2.1 tersedia.
- TARGET: protokol lighting-only untuk LOCAL_AUTO / bounded REMOTE_MANUAL tanpa mengirim demo thermal/gas config.
- GAP ditutup: empat schema/fixture strict, validator, CAS lighting terpisah, lease, outbox, signed routing,
  ACK/report, status/capability, replay/reboot/expiry dan rekonsiliasi mode yang tidak sampai ke perangkat.
- RISK: old config menimpa local AUTO; ACK dianggap GPIO; manual hidup selamanya; pengiriman ulang setelah reboot.
  Guard ditambahkan untuk reservasi authority lokal, lease <=30 detik, state terpisah dan current-boot validation.
- DEPENDENCY: driver ESP32 kompatibel, acceptance wiring/fault policy, broker nyata dan activation provider.
- MIGRATION: tambah local_lighting_states, local_lighting_acks, nullable v2_deliveries.requested_ttl_seconds.
  Tidak mengubah/backfill data lama. Hanya migration pada SQLite in-memory selama tes; tidak menjalankan migration VM.

Classification **FIRMWARE_SYNC_REQUIRED** untuk protokol baru; **FIRMWARE_DECISION_REQUIRED** untuk aktivasi
fisik/fault policy. Before: mode legacy mengubah V2 demo config; after: opt-in marker
`poultriq_local_lighting_v1` mengirim mode/ON/OFF lighting-only dengan lighting_revision, tanpa settings/config_version.
Legacy V2 tetap menggunakan wire/config semantics lamanya bagi perangkat yang tidak direservasi local protocol.

## Implementasi

Admin + coop/device scope diverifikasi ulang di transaksi dan sebelum publish. Signed HMAC/topic/direction/key
format tetap memakai implementasi lama. TTL, UUID/hash idempotency, sequence bersama per boot, enrollment,
approval deadline, rate limit, retry/lease transport dan outbox sesudah commit diperiksa.
ACK diterima/disimpan terpisah dari GPIO report; status expired tidak memalsukan AUTO recovery.
Mode MANUAL perlu ACK sebelum ON/OFF; command tidak memperpanjang lease. Reboot tidak memutar ulang command.
Laporan AUTO diagnostik dapat merekonsiliasi revision tertinggal setelah paket mode hilang, tanpa menurunkan CAS.
Reservasi local protocol tetap menolak demo config/backend AUTO walaupun approval kedaluwarsa.

GET `/api/v1/coops/{coop}/integration/v2/light`, PUT `.../light/mode`, POST `.../light/commands` dipertahankan.
Extension opt-in memakai protocol + expected_lighting_revision / lighting_revision. Field konfigurasi lama
tidak diartikan ulang. Flutter perlu adapter additive untuk protokol baru; parser lama tetap aman karena version=null.
Mapping tidak diubah: heater25, cooling26, exhaust27, light32; ACTIVE HIGH adalah laporan pemilik, belum diverifikasi.
Thermal local 28.5/29.5/30.5 C, lux50/150, konfirmasi AUTO ~10s/2 sample tidak ditulis backend.
MQ135 tetap ADC, exhaust AUTO fisik tetap di luar aktivasi. V1 telemetry/aggregation/history/CSV/alarm tidak diubah.

## Pengujian aktual

- Targeted: `php artisan test --filter='LocalLightingTest|LightControlTest|LiveIntegrationTest'`: **35 PASS, 443 assertions**.
- Full regression satu kali: `php artisan test`: **334 PASS, 4827 assertions**, 55.26 detik.
- Dua belas tes baru LocalLighting mencakup empat schema/fixture, mode/ON/OFF/AUTO, TTL/lease/session,
  duplicate/collision, scope/RBAC, HMAC/topic/direction/retained, signed mock, stale ACK/report, reboot,
  revoked authority, lost-mode recovery, failure/retry/rollback, konfigurasi thermal tidak tertimpa.
- `php artisan firmware:contract-check`: **PASS**, 9 fixture/8 schema lama, hardware approval=false.
  Empat schema/fixture protokol baru diverifikasi oleh PHPUnit di atas, bukan oleh CLI kontrak lama.
- Pint dirty + file baru: **PASS**; `git diff --check`: **PASS**.
- Log ignored: `.runtime/local-lighting-targeted.log`, `.runtime/local-lighting-full.log`.
- Host firmware 72 PASS adalah baseline sebelumnya, **tidak diulang**; tidak ada firmware diubah/compile/upload.
- Broker nyata, MySQL migration/rollback baru, VM, HP/Flutter, no-load GPIO dan relay berbeban: **NOT TESTED**.

## File berubah (28)

- `app/Http/Controllers/Api/IntegrationV2Controller.php`
- `app/Http/Controllers/Api/LightControlController.php`
- `app/Services/Integration/Live/Receiver.php`
- `app/Services/Integration/V2/Boundary.php`
- `app/Services/Integration/V2/Configuration.php`
- `app/Services/Integration/V2/Dispatcher.php`
- `app/Services/Integration/V2/LightControl.php`
- `app/Services/Integration/V2/Lighting.php`
- `app/Services/Integration/V21/Ingress.php`
- Baru `app/Services/Integration/LocalLighting/Contract.php`, `Control.php`, `Ingress.php`, `Policy.php`, `Projection.php` (5).
- Baru `config/local_lighting.php`.
- Baru `database/migrations/2026_12_08_000001_create_local_lighting_state.php`.
- Baru `contracts/firmware/local_lighting_v1/schemas/lighting_mode.json`, `lighting_command.json`, `lighting_ack.json`, `lighting_report.json` (4).
- Baru `contracts/firmware/local_lighting_v1/fixtures/lighting_mode.json`, `lighting_command.json`, `lighting_ack.json`, `lighting_report.json` (4).
- Baru `tests/Feature/LocalLightingTest.php`.
- `docs/POULTRIQ_LIGHTING_CONTROL_CONTRACT.md`.
- `docs/POULTRIQ_LIGHTING_FIRMWARE_HANDOFF.md`.
- Checkpoint ini.

## Handoff / blocker

Exact topic, HMAC framing/input, mode/ON/OFF/ACK/report JSON, expiry/rejection examples dan aturan firmware:
[firmware handoff](docs/POULTRIQ_LIGHTING_FIRMWARE_HANDOFF.md).
REST request/response/error dan delta Flutter: [REST contract](docs/POULTRIQ_LIGHTING_CONTROL_CONTRACT.md).

Backend siap menjadi acuan implementasi firmware dan pengujian simulator terisolasi, **belum siap aktivasi fisik**.
local_lighting.enabled=false, devices kosong; integration_live dan physical gates tidak diubah.
manual_physical_control=false, local_auto_resume_supported=false, physical_verified=false.
Policy::physical masih explicit deny: tidak ada config flag yang dapat melewatinya. Provider acceptance dan transport
fisik produksi memerlukan perubahan aktivasi terpisah yang direview; itu belum diimplementasikan di tugas ini.
Tim firmware harus menjaga local AUTO, manual priority GPIO32 saja, deadline/fallback saat disconnect/reboot,
clock/lux-invalid policy yang disahkan, dan melaporkan GPIO nyata. HMAC build hash di allowlist merupakan attestation
operator; bukan bukti binary/peripheral fisik. TLS/ACL, wiring/polarity, interlock dan heater+light coexistence perlu acceptance nyata.
