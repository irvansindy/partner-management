# Telemetry request dan korelasi

Status: poin 3 selesai secara lokal pada 24 November 2026. [Rencana lanjutan](superpowers/plans/2026-11-24-observability-follow-up.md).

## Lokasi pencatatan

`RequestIdMiddleware` memulai timer monotonic setelah TrustedProxies, memvalidasi UUID dari `X-Request-ID` atau membuat UUID baru, lalu memasang ID pada request dan konteks logger. Marker telemetry serta metadata respons dibersihkan ketika objek request digunakan ulang.

`RecordRequestTelemetry` terdaftar pada event Laravel `RequestHandled` melalui `EventServiceProvider`. Event ini berjalan setelah pipeline HTTP dan rendering exception menghasilkan respons akhir, sebelum respons dikirim ke client. Telemetry tidak lagi ditulis oleh `SanitizeInputMiddleware`.

Dengan demikian penolakan header/User-Agent/Content-Type/rate limit, validasi ukuran POST, maintenance, CORS preflight, redirect, dan error dari Handler ikut tercakup. Unit test yang memanggil controller/middleware secara langsung tanpa HTTP kernel tidak otomatis menghasilkan telemetry; tes perilaku telemetry menggunakan kernel atau event HTTP yang sesungguhnya.

Marker pada request membatasi pencatatan menjadi satu percobaan per request, termasuk bila event dipancarkan ulang. Route yang memakai alias `sanitize.input` di samping sanitizer global tidak menulis row tambahan. Bila database atau konteks gagal, tidak ada retry otomatis; kegagalan ditangani tanpa mengubah respons bisnis sesuai poin 2.

## Data yang dicatat

Kolom request_logs berisi request ID, method, nama route jika sudah ditemukan, user ID/actor, status HTTP akhir, durasi, ukuran respons, serta metadata terbatas. URL request, query, token, payload, cookie, dan header mentah tidak disimpan. Aturan penyamaran dan IP mengikuti [kebijakan data](observability-data-policy.md).

Status diperoleh dari objek respons akhir, bukan perkiraan kelas exception. Contoh: ValidationException yang dirender sebagai 422 tetap tercatat sebagai 422; error HTML mencatat status dan ukuran HTML hasil rendering terakhir.

`user_id` dan `actor_type` mengikuti konteks autentikasi yang tersedia saat request selesai. Penolakan awal sebelum session/auth diproses tidak memaksa autentikasi hanya untuk kebutuhan logging; jika identitas belum tersedia, aktornya public. Lifecycle autentikasi tetap milik Laravel, bukan direkayasa oleh telemetry.

Request ID pada header respons dan row telemetry sama. Selama pipeline berjalan, log aplikasi memakai ID tersebut. Saat pipeline selesai, nilai request_id pada shared context dikosongkan tanpa membuang konteks lain. Bila cleanup logger gagal, kegagalannya tetap ditangani tanpa mengganti hasil bisnis.

UUID yang diberikan client bukan unique key request_logs. Dua request terpisah yang membawa UUID sama tetap boleh menghasilkan dua row; marker deduplikasi hanya berlaku pada satu lifecycle request.

## Arti durasi dan ukuran

`duration_ms` dihitung dengan `hrtime()` dari masuknya RequestIdMiddleware sampai listener RequestHandled mulai mempersiapkan telemetry, dibulatkan ke atas dalam milidetik. Nilai ini mencakup middleware, controller, dan rendering respons/error, termasuk cleanup konteks. Nilai ini tidak mencakup penulisan row telemetry itu sendiri, transfer upload/download di jaringan, pengiriman isi stream, waktu Nginx sebelum PHP, atau pekerjaan background.

Jika request gagal sebelum middleware timer sempat berjalan, listener tetap dapat memberi response/request ID dan mencoba mencatat status, tetapi durasi bernilai null. Jangan membaca null sebagai nol milidetik.

| Jenis respons | response_size | extra.response_size_source |
| --- | --- | --- |
| Body yang sudah ada di buffer, termasuk JSON/HTML | Jumlah byte `strlen`, bukan jumlah karakter | buffered |
| HEAD, 1xx, 204, 205, 304 | 0 karena tidak mengirim body | empty |
| BinaryFileResponse dengan Content-Length numerik yang sudah disiapkan Symfony | Nilai Content-Length, termasuk rentang 206 | content_length |
| BinaryFileResponse tanpa panjang yang diketahui | null | unknown |
| StreamedResponse | null; callback tidak dijalankan untuk menghitung ukuran | unknown |

Ukuran ini tidak mencakup header, kompresi proxy, atau jaminan jumlah byte yang benar-benar diterima client. Content-Length merupakan panjang yang dinyatakan respons, bukan pengukuran transfer selesai. Telemetry tidak membaca isi file, menggandakan body ke log, atau mengonsumsi stream.

## Batas cakupan dan deployment

Request yang ditolak web server/proxy sebelum masuk PHP—misalnya `client_max_body_size` Nginx—tidak menghasilkan RequestHandled dan tidak tercatat di tabel ini. Uji 413 lokal menggunakan middleware ValidatePostSize PHP; verifikasi proxy/server merupakan bagian penutupan rilis.

Penutupan lokal poin 6 juga membuktikan 413 dari Nginx tidak masuk PHP. Maintenance pra-render pada `storage/framework/maintenance.php` berhenti di public/index.php sebelum kernel dan juga tidak menghasilkan telemetry. Maintenance biasa yang melewati middleware tetap menghasilkan row 503. Bukti proxy/FPM terisolasi ada pada [hasil verifikasi rilis](observability-release-verification-2026-11-24.md).

Listener bersifat sinkron dan bukan job queue. Jika deployment memakai event cache, perbarui/bersihkan cache event sesuai runbook rilis agar mapping listener baru dimuat. Verifikasi ini belum dijalankan pada server atau MySQL operasional. Kontrak log historis tidak ditulis ulang.

## Bukti lokal

`RequestTelemetryTest` menambahkan 24 kasus yang berjalan melalui HTTP kernel:

- Status 200, 302, 400, 401, 403, 404, 413, 415, 422, 429, dan 500, serta 503 dari maintenance mode pada storage sementara.
- Penolakan User-Agent dengan error HTML, CORS preflight, serta route dengan sanitizer tambahan.
- Actor user/public berurutan, ID log/response yang cocok, invalid inbound ID, dan cleanup shared context yang mempertahankan konteks lain.
- Event duplikat, objek request yang digunakan ulang, stream tanpa eksekusi callback, file penuh/range, HEAD, 204, dan 304.
- Tidak ada payload/query/token/User-Agent/isi exception sintetis pada row telemetry.

Tes PublicFormLogging dan fault injection telemetry dari poin 2 diperbarui untuk memakai HTTP kernel; error asli tetap tersedia pada response exception, sedangkan status akhir tetap sama ketika pencatatan gagal. Initial RED: 13 gagal dan 8 lulus; setelah implementasi dan perluasan skenario: **24 kasus baru lulus**, full suite **379 lulus** (18,60 detik), syntax **24 file PHP lulus**, dan diff check bersih.

```sh
APP_CONFIG_CACHE=/tmp/partner-no-config-cache.php DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --filter=RequestTelemetryTest
APP_CONFIG_CACHE=/tmp/partner-no-config-cache.php DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test
git diff --check
```
