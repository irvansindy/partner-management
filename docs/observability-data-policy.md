# Kebijakan data observability

Berlaku untuk penulisan log baru setelah implementasi poin 1 pada 24 November 2026. [Breakdown pekerjaan](superpowers/plans/2026-11-24-observability-follow-up.md).

## Konsol observability

Super-admin dapat membuka konsol melalui menu **Observabilitas** atau URL `/admin/observability`. Route memakai middleware autentikasi dan role `super-admin`; role lain menerima 403. Konsol hanya membaca tabel database terstruktur (`request_logs`, audit, operation runs, blocked requests, dan activity history), bukan file log pada `storage/logs`. Query dibatasi 25 baris per halaman; tampilan awal memakai 31 hari kalender terbaru. Pengguna dapat memilih periode lain dengan mengisi tanggal mulai dan akhir, maksimal 31 hari.

Kolom legacy yang berisi URL penuh, IP asli, User-Agent, lokasi, atau deskripsi bebas tidak ditampilkan. Snapshot audit, activity, dan metadata operasi di-redact saat dibaca. Data Security memakai allowlist context dan hash IP.

## Audit dan activity log

- `AuditDiff` menyamarkan old/new secara rekursif sebelum disimpan. Field induk diberi tanda sensitive bila ada nilai di dalamnya yang disamarkan; field aman seperti status dan nama tetap tersedia.
- `AuditLogger` menyamarkan metadata, sedangkan `UserActivityLogger` menyamarkan snapshot model pada jalur legacy. Data asli model dan tabel bisnis tidak diubah.
- Daftar field sensitif ada di `config/audit.php`: password/konfirmasinya, current/new password, access/refresh/remember token, API key/client secret, authorization/cookie, nomor rekening, NIK, dan kontainer header/body/file.
- Nama key dinormalisasi agar perbedaan kapital, camelCase, underscore, dan tanda hubung tidak melewati aturan. Field path bertitik atau bracket juga diperiksa per segmen.
- Objek dan resource disamarkan seluruhnya. Ubah nilai diagnostik yang aman menjadi scalar/array eksplisit sebelum diberikan ke audit; jangan memberikan UploadedFile atau objek model sebagai metadata mentah.
- Deskripsi audit harus berupa pesan aplikasi, bukan salinan request, SQL exception, token, atau dokumen. Redactor bekerja berdasarkan struktur/key, bukan pendeteksi semua rahasia di dalam free text. Pemanggil tetap bertanggung jawab atas nilai scalar di field di luar daftar tersebut.

## Konteks request dan security event

Metadata request dibatasi pada method, nama route, status, request ID, user ID/actor, durasi, ukuran respons, dan hash IP. Kolom User-Agent dipertahankan untuk kompatibilitas schema tetapi bernilai null; menghapus karakter nonprintable saja tidak mencegah credential yang disisipkan dalam header ikut tersimpan.

Poin 3 mencatat telemetry pada event `RequestHandled` setelah respons akhir dibentuk. Metadata menambahkan `response_size_source` untuk membedakan ukuran buffered, Content-Length, body kosong, dan ukuran yang belum diketahui. Detail pengukuran dan batas HTTP/proxy dijelaskan pada [telemetry request](observability-request-telemetry.md).

Security context menggunakan allowlist: request ID, nama route, method, hash IP, alasan aplikasi berdasarkan jenis kejadian, serta attempts integer untuk RATE_LIMIT. Type dan waktu merupakan metadata kejadian dari aplikasi. Header, cookie, payload, URL request, custom extra, dan alasan yang disalin dari User-Agent tidak dimasukkan ke konteks tersebut.

Event tidak membangun ulang `fullUrl()` atau menyalin header request. URL pada record/notifikasi menunjuk root aplikasi, sedangkan URL pada payload event lokal bernilai null; lokasi kejadian ditelusuri melalui nama route dan request ID, sehingga token pada path maupun query tidak ikut tersimpan. GeoIP serta koordinat lokasi IP tidak dikumpulkan lagi oleh helper security.

Hash IP memakai HMAC SHA-256 dengan app key. Kolom `blocked_requests.ip` legacy bersifat NOT NULL, sehingga penulisan baru memakai sentinel `0.0.0.0`; itu **bukan IP sumber**. IP untuk korelasi tersedia sebagai `extra.ip_hash` dan pada payload event/file security. `activity_logs.ip_address` bernilai null. Aturan blokir/rate limit tetap menggunakan IP request asli di memori.

Fallback pembentukan konteks hanya menyimpan metadata minimal dan alasan generik. Poin 2 sudah menambahkan `ObservabilityFailure`: warning berisi request ID, kelas exception, serta event/sink dari aplikasi, tanpa isi pesan exception atau SQL. Jika warning itu sendiri gagal, tidak ada percobaan logging rekursif dan hasil bisnis tetap diteruskan.

Penyimpanan detail dan ringkasan activity legacy memakai transaksi/savepoint audit agar kegagalan salah satu write tidak meninggalkan log parsial. Cache per-request dibersihkan pada awal dan akhir request; ringkasan dibaca dari data yang masih tersimpan setelah rollback. Audit afterCommit menunggu commit terluar dan dibatalkan oleh rollback; kegagalan audit atau registrasi callback tidak mengubah hasil bisnis. Ketika seluruh sink tidak tersedia, pencatatan audit bersifat best-effort.

## Batas penerapan

`operation_runs` saat ini mencatat eksekusi import kode pos (`postal_codes.import`) dan import wilayah Valtera (`regions.valtera_import`). Statistiknya hanya berisi hitungan integer dan penanda dry-run; jumlah kode pos pada dry-run diberi nama `postal_codes_would_insert`, sedangkan `postal_codes_inserted` hanya untuk impor nyata. Path, nama file, isi CSV, nilai baris yang ditolak, serta pesan exception tidak disimpan. Pencatatan best-effort dan tidak mengubah hasil import. Geocoding per alamat belum dicatat karena belum ada agregasi batch atau kebijakan retensi.

Poin 4 menyatukan penulisan file security pada channel daily. Event lokal menerima snapshot internal tanpa I/O; request ID tersedia pada BlockedRequest.extra, file, message notifikasi, dan event. Tidak ada consumer real-time aktif sehingga tidak diaktifkan broadcast/endpoint baru. Rincian keputusan, kontrak, dan retensi ada pada [security event](observability-security-events.md).

Perubahan ini tidak membersihkan isi log/database historis dan tidak menjalankan migration atau deployment server. File legacy tidak lagi ditulis oleh event security tetapi tetap disimpan; pruning DB dan pengarsipan historis merupakan pekerjaan terpisah. Hindari menyalin log lama yang mengandung credential ke tiket atau output diagnostik.

Untuk deployment melalui konfigurasi cache, bangun ulang cache konfigurasi sesuai prosedur rilis agar daftar `audit.sensitive_fields` yang baru terpakai. Jangan hanya mengandalkan konfigurasi yang masih tersimpan sebelum pull.
