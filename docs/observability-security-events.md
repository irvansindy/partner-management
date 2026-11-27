# Security event, korelasi, dan retensi

Status: poin 4 selesai secara lokal pada 24 November 2026. [Rencana lanjutan](superpowers/plans/2026-11-24-observability-follow-up.md).

## Keputusan mengenai real-time

Screening kode menemukan:

- `resources/js/bootstrap.js`: inisialisasi Echo/Pusher masih dikomentari dan tidak ditemukan subscription `security.alert` pada frontend aktif.
- `config/app.php`: provider broadcast aplikasi masih dikomentari.
- `routes/channels.php`: tidak ada otorisasi `super-admin.alerts`.
- Event sebelumnya tidak mengimplementasikan ShouldBroadcast. Pemanggilan helper broadcast akhirnya hanya memancarkan event lokal melalui dispatcher, disertai penulisan file dari constructor.
- `Topbar` masih mengembalikan nol/koleksi kosong untuk notifikasi; tidak ditemukan reader aktif tabel Notifications pada UI.

Keputusan: **pertahankan event lokal**, database security, dan penyimpanan notifikasi; hilangkan scaffolding broadcast dari event security. Pekerjaan ini tidak mengaktifkan layanan eksternal, queue broadcast, subscription browser, atau endpoint otorisasi baru. Konfigurasi broadcasting umum aplikasi tetap tersedia untuk kebutuhan lain.

Pengaktifan alert real-time nantinya memerlukan scope tersendiri: consumer/UI, transport, otorisasi private channel super-admin, payload, dan pengujian pengiriman. Pemeriksaan ShouldBroadcast/channel tidak berlaku pada event lokal saat ini. Tes memastikan alur security tidak menginisialisasi BroadcastFactory, sementara subscriber event lokal tetap dipanggil.

## Satu snapshot, beberapa sink

`SecurityLogHelper` membuat snapshot yang sudah disamarkan. `SanitizeInputMiddleware` menggunakan snapshot tersebut untuk setiap sink berikut:

| Sink | Data dan lokasi korelasi |
| --- | --- |
| Database `blocked_requests` | Tipe, waktu kejadian, sentinel IP legacy, dan metadata aman di extra; request ID ada di `extra.request_id` |
| Channel file `security` | Satu warning per kejadian normal dengan type dan metadata extra yang sama, termasuk request ID serta attempts untuk rate limit |
| Database `notifications` | Kontrak kolom lama dipertahankan; message berisi type, alasan aplikasi, dan `[request_id: UUID]`; URL menunjuk root aplikasi |
| Event lokal `SecurityAlertEvent` | Snapshot waktu/type, request ID, hash IP, dan allowlist extra; IP/User-Agent/URL pada payload event bernilai null |
| Telemetry HTTP | Dicatat terpisah oleh RequestHandled dengan request ID yang sama; ini adalah catatan request, bukan salinan security warning |

Event menerima snapshot internal yang sudah disamarkan, bukan request mentah. Constructor hanya membentuk payload dan menyaring key extra; tidak membaca global request, menulis file, membuat notifikasi, atau mengirim jaringan. Membuat event setelah global request berganti tetap mempertahankan identitas snapshot asal.

Allowlist extra: request_id, route, method, ip_hash, reason, dan attempts. Pemanggil event harus menggunakan snapshot yang sudah disiapkan helper; allowlist key bukan pendeteksi rahasia dalam free text. Jangan memasukkan request body atau pesan pengguna ke field metadata yang diizinkan.

Jika pembangunan konteks gagal, fallback menyimpan request ID, method, alasan generik, dan nilai null untuk route/hash yang tidak diketahui. Snapshot minimal ini dipakai kembali di semua sink; event tidak mencoba membangun ulang konteks yang sudah gagal.

Semua sink tetap independen dan dilindungi safe sink dari poin 2. Label sink lokal adalah `event`, menggantikan label broadcast lama. Subscriber event yang gagal tidak menimpa respons 403/429 atau menghentikan sink lainnya. Warning diagnostik kegagalan sink adalah catatan terpisah dari warning kejadian normal.

## Rotasi file

Penulisan security warning baru hanya melalui channel `security` di `config/logging.php`. Bentuk file hariannya adalah `storage/logs/security-YYYY-MM-DD.log`.

Contoh konfigurasi tersedia pada `.env.example`:

```dotenv
SECURITY_LOG_LEVEL=warning
SECURITY_LOG_DAYS=30
```

Gunakan level warning atau level yang menerima warning bila seluruh kejadian security perlu tercatat. Level yang lebih tinggi dapat menyaring warning sesuai konfigurasi logger.

Pada versi Monolog yang digunakan repository ini, parameter days Laravel diteruskan sebagai batas jumlah file rotasi yang dipertahankan. Defaultnya **30 file harian**, bukan jaminan penghapusan tepat pada umur 30 hari bila ada hari tanpa log. Nilai 0 berarti tidak membatasi jumlah file. Pembersihan dilakukan ketika handler melakukan rotasi; bukan tugas cleanup yang terus berjalan saat tidak ada kejadian. Izin filesystem dan perilaku worker/server perlu diverifikasi pada tahap rilis.

`SecurityAlertEvent` tidak lagi menulis `blocked_requests.log`. File legacy yang sudah ada tetap dibiarkan utuh dan tidak otomatis masuk pola rotasi `security-*.log`. Arsip/penghapusan historis memerlukan pekerjaan terpisah; jangan melakukan penghapusan production untuk membuktikan rotasi.

## Retensi database dan reader

Rotasi channel file **tidak menghapus** row `blocked_requests`, `notifications`, `request_logs`, atau tabel audit. Tahap ini tidak menambahkan pruning DB, mengubah schema, atau menghapus data historis. Batas retensi DB dan pekerjaan pruning tetap menjadi scope lanjutan yang perlu keputusan kebijakan.

Reader Eloquent lama tetap dapat membaca `BlockedRequest.type/time/extra` dan `Notifications.type/message/is_read/icon/url`. Korelasi notifikasi memakai message karena schema lama tidak memiliki kolom request_id/metadata. Tidak dilakukan backfill request ID pada row lama. Test membaca kembali kedua model tersebut, payload event, dan file aktual setelah satu kejadian.

Waktu pada snapshot DB/event adalah waktu saat snapshot dibuat. Prefix waktu pada file log dan timestamp notifikasi adalah waktu penulisan masing-masing; korelasi utama menggunakan request ID dan tipe, bukan kesamaan timestamp hingga milidetik.

## Bukti lokal

Initial RED: **5 tes gagal** untuk penulisan file legacy ganda, pembacaan ulang request saat membuat event, pemakaian broadcaster, perubahan file historis, serta request ID yang hilang pada fallback.

Enam tes baru pada `SecurityEventConsistencyTest` membuktikan:

- Satu catatan file harian, satu row blocked request, satu row notifikasi, dan satu event lokal untuk kejadian normal; metadata aman serta request ID sesuai.
- Constructor event tanpa I/O dan mempertahankan snapshot saat request global berubah.
- Event lokal tetap bekerja tanpa BroadcastFactory/transport jaringan.
- Rotasi nyata handler Monolog menyisakan dua file terbaru ketika konfigurasi days=2; file legacy historis tidak diubah.
- Fallback konteks tetap membawa request ID yang sama.
- Request ditolak melalui HTTP kernel dengan status 403 dan request ID yang cocok pada respons, telemetry, serta seluruh sink security.

Tes privasi dan fault injection lama diperbarui untuk event lokal serta constructor tanpa penulisan file. Hasil akhir: **23 tes terarah lulus**, **385 tes keseluruhan lulus** (18,17 detik), syntax **25 file PHP lulus**, dan diff check bersih. Database memakai SQLite in-memory; rotasi menggunakan file sementara. Belum ada deployment atau pemeriksaan MySQL/server.

```sh
APP_CONFIG_CACHE=/tmp/partner-no-config-cache.php DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --filter='SecurityEventConsistencyTest|SecurityLogPrivacyTest|SecurityObservabilityTest|ObservabilityResilienceTest'
APP_CONFIG_CACHE=/tmp/partner-no-config-cache.php DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test
git diff --check
```
