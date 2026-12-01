# POULTRIQ Phase 8.4 — checkpoint status B

Direkonstruksi pada FASE C, 1 Desember 2026, dari source dan log lokal; tidak mengulang B.
Workspace aktif `D:\FlutterProjects\smart-kandang-backend`, main `26cd1f6`.
Worktree `smart-kandang-backend-phase8_4_a` tetap detached pada SHA sama dan tidak disentuh.
22 file A semula identik pada kedua lokasi; baseline hash ada di `.runtime/phase8-4-b/baseline-manifest.json`.

## Implementasi yang tersedia

Parser/config hash V2, evaluator empat demand, NVS terpisah dengan read-back, ACK/report,
replay/expiry, lima DHT koheren, MQ135 filtered ADC diagnostik, LCD dua suhu dan stale `--`.
GPIO target 25/26/27/32 hanya metadata: driver disabled tidak menulis GPIO.
Semua gate V2/authenticated session/simulated gas/physical output default nonaktif.
Config V1 dan telemetry lama dipertahankan; tidak mengubah kredensial atau registry.

File B: `firmware/indoor_esp32/indoor_esp32.ino`,
`firmware/outdoor_nodemcu/outdoor_nodemcu.ino`,
`firmware/shared/PoultriqProtocol/src/{PoultriqArduino.h,PoultriqDefaults.h,PoultriqIntegrity.h,PoultriqV2.h,PoultriqV2Storage.h}`,
`firmware/tests/{native_v2_runner.cpp,backend_v2_validate.php,test_v2.py}`,
`firmware/docs/{FIRMWARE_CHANGELOG.md,PHASE8_4_V2.md}`, checkpoint ini.

## Bukti pengujian yang tersimpan

- Host V1: 49 tes lulus; host V2: 12 tes lulus (termasuk perbandingan evaluator PHP/C++).
- Laravel: 222 tes, 2756 assertions lulus; guard build menolak physical output dan kombinasi gate tidak sah.
- ESP8266 V2 final: log compile sukses, flash 355680, RAM 39784, IRAM 60115 byte.
- ESP32 V2 build awal: sukses, flash 601848 dan global RAM 42876 byte.
  Source berubah setelah build awal: log final ESP32 kosong, sehingga compile source final **belum terverifikasi**.
- Log build default kedua board kosong: **belum terverifikasi**. Tidak ada klaim lulus dari log kosong.
- Bukti lokal: `.runtime/phase8-4-b/{v1-tests.log,v2-tests.log,phpunit.log,guards.log,compile-*.log}`.
- Tidak ada upload, uji broker live, relay, sensor fisik, NVS hardware, atau push ke HP.

## Klasifikasi / blocker

FIRMWARE_SYNC_REQUIRED: sebelum B hanya model PHP; sesudah B firmware memiliki V2 gated.
NO_FIRMWARE_CHANGE pada telemetry V1. FIRMWARE_DECISION_REQUIRED untuk wiring/polaritas,
authenticated session enrollment, ACL/TLS, ACK command light (wire saat ini hanya ACK config),
minimum runtime, kalibrasi MQ135 dan acceptance electrical. Command light baru maksimal satu
per detik/device karena replay watermark firmware memakai generated_at whole seconds.
Tidak ada commit/stage/push/merge atau perubahan `.env`/`config.local.h`.
