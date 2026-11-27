# Verifikasi rilis observability — 24 November 2026

**Hasil: verifikasi lokal selesai dan lulus. Deployment production belum dijalankan atau disetujui lewat pekerjaan ini.** [Runbook deployment](observability-release-runbook.md) tersedia untuk stack yang sudah diprovisikan. Bootstrap ulang melalui docker-compose.prod.yml masih memiliki masalah konfigurasi yang dicatat di bawah.

## Bukti pemeriksaan

| Pemeriksaan | Hasil |
| --- | --- |
| Suite Unit/Feature dengan SQLite in-memory | 390 lulus, 18,34 detik |
| Kompilasi Blade dan lint PHP hasil kompilasi di direktori sementara | 263 view lulus |
| Syntax PHP sumber app/config/database/routes/tests | 483 file lulus |
| Syntax runner Bash/POSIX shell dan git diff check | Lulus |
| Kontrak migration/rollback MySQL disposable pada poin 5 | 7 kontrak, 132 assertions, MySQL 8.0.46; source migration tidak berubah pada poin 6 |
| Smoke stack Nginx 1.25 → PHP-FPM → MySQL 8.0.46 | Lulus pada template Nginx repository dan public/index.php aplikasi |
| Cache deployment dalam container | migrate, config:cache, event:cache, view:cache berhasil |
| UID pembentuk cache dan pemilik security file | www-data, UID 82 |
| Korelasi header/status/telemetry melalui FastCGI | 8 request yang masuk kernel memiliki tepat satu row dan header ID yang cocok |
| Korelasi security lewat proxy | 3 blocked request memiliki row, notification, dan file record yang cocok |
| Rotasi security lewat PHP-FPM | Batas 2 file harian dipatuhi; 3 event menghasilkan 3 record hari berjalan |
| Syntax Nginx container lokal yang sedang berjalan | nginx -t lulus; tidak di-reload/restart |
| Izin folder pada container lokal existing | www-data dapat menulis storage dan bootstrap/cache; hanya diperiksa, tidak diubah |
| Cleanup pengujian | Tidak tersisa container/volume berlabel observability-release |

## Respons melalui proxy sementara

| Probe | HTTP | Telemetry aplikasi |
| --- | --- | --- |
| GET /login | 200 | 1 row, ID cocok |
| GET / | 302 | 1 row, ID cocok |
| GET /profile dengan Accept JSON tanpa login | 401 | 1 row, ID cocok |
| Route tidak ditemukan | 404 | 1 row, ID cocok |
| User-Agent yang diblokir | 403 | 1 row + security sinks, ID cocok |
| Content-Type tidak didukung | 415 | 1 row + security sinks, ID cocok |
| Batas body Nginx 50M | 413 | 0; ditolak sebelum PHP |
| Maintenance kernel | 503 | 1 row, ID cocok |
| Rate limit | 429 | 1 row + security sinks, ID/Retry-After cocok |
| Maintenance pra-render sebelum bootstrap | 503 | 0; public/index.php berhenti sebelum kernel |

Isi body/header/query sintetis tidak masuk row telemetry. Probe tidak menggunakan akun atau data bisnis aplikasi. Fixture legacy memakai database scratch, bukan seluruh schema bisnis production. Pengecekan ini tidak mengklaim browser visual QA, login authenticated di server, atau pengujian semua transaksi bisnis melalui proxy.

## Isolasi dan fixture

`scripts/test-observability-release.sh` memakai image lokal tanpa pull, network none pada MySQL, namespace jaringan yang sama untuk PHP-FPM/Nginx, tanpa published port. Project source read-only; storage memakai volume khusus, data MySQL tmpfs, dan base path/cache pada /qa. Fixture bootstrap tidak memuat .env project. Public/index.php, HTTP kernel, listener, middleware, dan template Nginx berasal dari source pekerjaan ini.

Tidak ada route fixture yang ditambahkan ke aplikasi. Probe memakai route publik asli. Cache dibangun sebagai www-data; konfigurasi production-mode sintetis dan event cache benar-benar digunakan oleh PHP-FPM. Tidak ada reload, restart, migration, atau traffic smoke terhadap aplikasi/database existing. Container existing hanya diperiksa untuk metadata/izin dan nginx -t.

Catatan pengembangan fixture: symlink base-path untuk composer/bootstrap dilengkapi setelah bootstrap pertama gagal; fixture kini mengembalikan exit nonzero bila tidak mencapai akhir. Ekspektasi guest JSON diperbaiki menjadi 401 dan redirect diuji lewat root route. Hasil pada tabel adalah run akhir yang berhasil, bukan asumsi dari run awal.

## Batasan yang harus dibawa ke production

1. docker-compose.prod.yml tidak valid sendiri maupun saat digabung dengan Compose utama karena service partner_nginx tidak memiliki image/build. Runbook memilih container existing dan tidak menjalankan file tersebut. Provisioning stack baru perlu perbaikan konfigurasi terpisah.
2. Dockerfile kanonik dan konfigurasi Nginx lokal aktif diabaikan git; source template/config provisioning server harus dipastikan operator. Tidak menganggap fresh clone sudah cukup untuk membangun ulang server.
3. TLS, prefix reverse proxy /partner-management, header outer proxy, schema/data production, serta kebijakan backup dan filesystem server belum diverifikasi di server production.
4. Redaksi aplikasi tidak berlaku otomatis untuk access/error log proxy. Template Nginx tidak menambahkan redaksi target URL; akses, retensi, dan penanganan token URL pada log server perlu pemeriksaan operasional.
5. Model audit belum immutable pada level DB; retensi DB/pruning, dashboard audit, provider eksternal, dan lifecycle worker tetap scope lanjutan, sesuai desain.

Poin 6 menutup pemeriksaan pada lingkungan yang tersedia dan menyediakan prosedur rilis/rollback. Laporan ini tidak merupakan klaim “sudah deployed” atau persetujuan production tanpa pemeriksaan server di atas.

Review akhir read-only atas perubahan inti, fixture, serta runbook tidak menemukan blocker tambahan dalam cakupan ini. Batas production di atas tetap berlaku. Blok deployment/rollback diberi fail-fast dan pemeriksaan working tree agar tidak meneruskan perintah setelah kegagalan atau menimpa pekerjaan yang belum disimpan.
