# Screening observability — 24 November 2026

Baseline kode: `37a0bb2`. Scope: pemeriksaan repository dan pengujian lokal; tidak melakukan deployment, perubahan database operasional, atau perbaikan kode aplikasi.

> Tindak lanjut: laporan ini merekam baseline sebelum perbaikan. Implementasi terbaru dipantau melalui [breakdown lanjutan](superpowers/plans/2026-11-24-observability-follow-up.md); kebijakan penulisan log baru ada di [kebijakan data](observability-data-policy.md). Temuan dan jumlah tes di bawah adalah hasil screening awal.

> Poin 1–6 kini memiliki hasil implementasi/verifikasi lokal pada [laporan rilis akhir](observability-release-verification-2026-11-24.md). Pemeriksaan production yang masih terbuka dicatat di sana; status baseline berikut tidak boleh dibaca sebagai status implementasi terbaru.

**Kesimpulan:** fondasi Wave 1 sudah diimplementasikan, tetapi belum layak dinyatakan tuntas. Pengujian yang ada lulus; masih ada celah privasi, isolasi kegagalan, cakupan telemetry, dan pembuktian operasional.

Rujukan: [rencana Wave 1](superpowers/plans/2026-11-05-observability-wave-1.md) dan [desain Wave 1](superpowers/specs/2026-11-05-observability-wave-1-design.md). Checklist lama belum dicentang; itu bukan bukti bahwa seluruh implementasi belum dikerjakan. Riwayat RED/TDD masa lalu tidak dapat dibuktikan melalui screening ini.

## Status per task

| Task | Sudah ada dan terverifikasi lokal | Sisa / batas verifikasi | Status |
| --- | --- | --- | --- |
| 1. Schema dan model | Migration expand, `audit_events`, `audit_event_changes`, `operation_runs`; kolom kompatibilitas request/master activity/blocked request; tes apply, resume, dan rollback SQLite | Rollback SQLite tidak menghapus kolom tambahan; rollback MySQL dan schema aktual server belum diverifikasi; kolom yang sudah ada sebelum migration berisiko terhapus saat down | Sebagian selesai |
| 2. Request correlation | UUID dibuat, UUID valid diterima, input invalid diganti, konteks logger dan response header; Handler menambahkan header saat render error | Belum ada bukti end-to-end proxy/server atau korelasi lintas queue/job; error response header baru diperiksa lewat kode | Implementasi dasar selesai |
| 3. Layanan audit | AuditContext, AuditRedactor, AuditDiff, AuditLogger; persist event/diff dan kasus kegagalan DB diuji | Nested diff belum disamarkan; alias sensitif kurang; context/fallback logger masih dapat melempar exception; afterCommit belum diuji; belum ada caller runtime AuditLogger | Sebagian selesai |
| 4. Request telemetry | Method, route, actor, ID, status, duration, response size; response 422 dan exception 500 diuji tanpa payload PII | Penolakan awal middleware belum masuk RequestLog; response size streaming tidak akurat; authenticated actor dan alur error lain belum memiliki pengujian telemetry menyeluruh | Sebagian selesai |
| 5. Security logging | Channel security daily; compatibility `blocked_requests.time`; wrapper sink DB/file/notification/broadcast | Test security sink masih memeriksa teks kode, belum fault injection; fallback warning belum terlindungi; event menulis log mentah tambahan tanpa rotasi dan kehilangan request ID | Sebagian selesai |
| 6. Verifikasi rilis | 14 tes relevan dan 320 tes keseluruhan lulus; 17 file PHP terkait lolos syntax | MySQL Docker/server, Blade compilation khusus audit ini, deployment/rollback rehearsal belum dilakukan; runbook command belum lengkap | Sebagian selesai |

“Selesai” di tabel berarti cakupan yang disebutkan saja, bukan klaim implementasi production sudah terpasang atau seluruh skenario telah diuji.

## Temuan yang perlu dituntaskan dalam Wave 1

### OBS-01 — tinggi: penyamaran data belum mencakup seluruh jalur

- `app/Audit/AuditDiff.php` hanya memeriksa nama field terluar. Perubahan `profile.password` tetap berisi nilai asli di old/new ketika field induknya `profile`.
- `config/audit.php` belum memasukkan `current_password`, `access_token`, dan `refresh_token`; `AuditRedactor` memakai pencocokan key persis. Nested array metadata sudah disamarkan untuk key yang dikenal, tetapi nested diff tidak memanggil redactor rekursif.
- `app/Observers/GenericModelObserver.php` dan `app/Helpers/UserActivityLogger.php` masih menyimpan data model lama/baru mentah ke `activity_logs`. Contoh konkret: CompanyBank terdaftar pada observer dan `account_number` tidak disembunyikan model. Konfigurasi redactor baru tidak dipakai pada jalur legacy ini.
- `app/Events/SecurityAlertEvent.php` membangun ulang URL dengan `fullUrl()` dan menulisnya ke `storage/logs/blocked_requests.log`. Query token yang sudah dihilangkan middleware dapat masuk kembali; URL path form publik juga dapat mengandung token. Event tersebut juga menyimpan IP serta User-Agent mentah.

Probe dengan data sintetis mereproduksi nested password yang tetap utuh, current_password yang tidak disamarkan, dan query token yang kembali pada payload event. Ini membuktikan perilaku kode, bukan pemeriksaan isi log production.

Tindak lanjut: tetapkan allowlist metadata dan kebijakan privasi konsisten pada audit baru, legacy, file, notifikasi, serta event; samarkan nested diff; hindari full URL/token dan payload/header mentah. Tambahkan tes yang membaca hasil tersimpan, bukan sekadar tes keberadaan metode.

### OBS-02 — tinggi: fail-open belum menyeluruh

- `AuditLogger::log()` mengambil konteks sebelum blok try. Probe context yang melempar exception membuktikan kegagalannya keluar ke pemanggil.
- Warning pada catch AuditLogger dan `reportSecuritySinkFailure()` sendiri belum terlindungi. Kegagalan storage logger dapat menghentikan sink berikutnya atau menutupi respons penolakan yang seharusnya.
- `SanitizeInputMiddleware::logRequest()` menyiapkan metadata di luar try.
- `UserActivityLogger` legacy menulis database secara sinkron tanpa perlindungan kegagalan. Observer masih memanggilnya pada perubahan data bisnis.

Tindak lanjut: lindungi pembangunan konteks, tiap sink, dan jalur fallback; buktikan dengan fault injection bahwa status bisnis/rejection tidak berubah ketika DB/channel/notifikasi/broadcast/fallback gagal. Uji commit/rollback untuk `afterCommit()` secara terpisah.

### OBS-03 — sedang: telemetry belum merekam semua request

- Penolakan header, rate limit, User-Agent, dan Content-Type terjadi sebelum try `$next` di `SanitizeInputMiddleware`. Penolakan ini memanggil security logging, tetapi tidak melewati `logRequest()`.
- Maintenance dan validasi ukuran POST berada sebelum middleware tersebut di `app/Http/Kernel.php`. Respons awal dari middleware lain juga perlu dipetakan.
- `strlen($response->getContent())` bukan ukuran transfer yang benar untuk streamed/binary response, dan bukan ukuran setelah kompresi proxy. Durasi saat ini mengukur bagian pipeline middleware, bukan keseluruhan waktu jaringan.
- Catch menghitung non-HttpException sebagai 500. Uji kesesuaian dengan respons akhir yang dirender Handler; jangan mengasumsikan semua ValidationException salah tercatat karena pipeline Laravel dapat lebih dahulu mengubahnya menjadi response.

Tindak lanjut: tempatkan pencatatan pada batas response yang mencakup penolakan awal, definisikan arti duration/size, lalu uji 200/302/401/403/404/413/415/422/429/500/503, actor public/user, dan response streaming.

### OBS-04 — sedang: security channel belum menjadi satu jalur yang konsisten

- `config/logging.php` sudah menyediakan channel `security` dengan rotasi harian, retensi default 30 hari.
- `SecurityAlertEvent` tetap melakukan `file_put_contents()` ke `blocked_requests.log`, di luar rotasi tersebut. Payload event dan row BlockedRequest belum membawa request ID secara eksplisit.
- Event mempunyai metode broadcast tetapi tidak mengimplementasikan `ShouldBroadcast`; otorisasi channel `super-admin.alerts` tidak ditemukan di `routes/channels.php`. Pemanggilan wrapper broadcast belum membuktikan alert real-time terkirim.

Tindak lanjut: rapikan jalur security event sesuai kebutuhan alert yang benar-benar dipakai, bawa correlation ID, uji otorisasi dan pengiriman bila fitur real-time dipertahankan. Rotasi channel security tidak berarti file tambahan dan tabel DB sudah memiliki retensi.

### OBS-05 — sedang: kontrak migrasi dan rollback perlu dipertegas

- `up()` mendukung kolom yang sudah ada serta pengulangan setelah partial run, sesuai tes SQLite.
- `down()` melewati penghapusan kolom pada SQLite; tes saat ini hanya membuktikan tabel legacy tetap ada, bukan restorasi schema penuh.
- Pada driver selain SQLite, `down()` menghapus `blocked_requests.time` dan kolom kompatibilitas tanpa membedakan apakah kolom sudah ada sebelum Wave 1. Tabel audit juga di-drop meskipun `up()` sebelumnya melewati tabel yang sudah ada.
- Klaim “No legacy ... column is removed” pada desain perlu diperjelas: kode down memang menghapus kolom tambahan dan dapat mengenai kolom yang sudah ada sebelumnya.

Tindak lanjut: tetapkan schema yang didukung saat rollback dan uji pada MySQL disposable dengan database baru serta schema parsial/preexisting. Jangan menjalankan rollback produksi sebagai pengujian. Status append-only saat ini berupa niat desain; model audit belum melarang update/delete.

## Fondasi yang ada, integrasi lanjutan yang belum ada

Screening awal menemukan belum ada pemanggilan runtime `AuditLogger`/`OperationRun`. Tindak lanjut 26 November menambahkan operation run di batas `PostalCodeImportService` dan `ValteraRegionImportService`; pencatatan ini mencakup command import dan unggah admin kode pos tanpa menyimpan baris CSV atau path. Belum ada integrasi `AuditLogger` pada alur domain/CRUD; CRUD yang ada tetap memakai observer legacy. Geocoding per alamat dan operasi lain juga belum masuk ke `operation_runs`.

Ini berbeda dari bug redaction/fail-open Wave 1. Integrasi spesifik setiap modul dinyatakan di luar scope Wave 1 pada desain asli. Jangan menyebutnya selesai, tetapi juga jangan memperlakukan seluruh integrasi tersebut sebagai janji Wave 1 yang terlewat.

Bagian berikut belum disediakan dalam fondasi Wave 1 dan perlu persetujuan scope lanjutan:

- Instrumentasi audit domain/module, import/export/maintenance, dan operasi background melalui operation_runs.
- UI penelusuran audit serta kontrol aksesnya.
- Retensi/pruning tabel DB dan pembersihan file legacy. Channel daily hanya mengatur file channel itu sendiri.
- Export ke provider monitoring/log eksternal; dashboard metrik, alert operasional, dan monitoring worker/job.
- Penghentian atau migrasi data tabel activity legacy.

## Bukti pengujian screening ini

Semua pengujian dijalankan dengan cache konfigurasi alternatif; full suite memakai SQLite `:memory:`. Tidak menjalankan migration ke database aplikasi/server.

```sh
APP_CONFIG_CACHE=/tmp/partner-no-config-cache.php php artisan test --filter='AuditLoggerTest|RequestIdMiddlewareTest|ObservabilityMigrationExecutionTest|AuditFoundationTest|ObservabilityMigrationTest|SecurityObservabilityTest|SecurityLogSanitizerTest|PublicFormSecurityHeadersTest'
APP_CONFIG_CACHE=/tmp/partner-no-config-cache.php php artisan test --filter=PublicFormLoggingTest
APP_CONFIG_CACHE=/tmp/partner-no-config-cache.php DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test
git diff --check
```

- Kelompok pertama: **12 passed**; PublicFormLoggingTest: **2 passed**. Keempat belas tes ini juga termasuk dalam full suite, bukan tambahan di luar 320.
- Full suite: **320 passed**, 17,96 detik.
- Syntax PHP: **17 file terkait lulus**.
- Probe sementara `/tmp/partner-observability-probe.php`: empat perilaku bermasalah direproduksi memakai data sintetis (nested diff, alias current_password, kegagalan context, query token di event). Probe event tidak menulis file log.
- PHP 8.5 menampilkan deprecation pada dependensi Laravel/Collision dan konstanta PDO. Tidak menyebabkan kegagalan tes; kompatibilitas dependensi tetap perlu dipertimbangkan terpisah.
- Belum menjalankan inspeksi MySQL Docker/production, compilation Blade khusus screening, uji browser/proxy, atau simulasi deployment/rollback. Status server tidak disimpulkan dari keberhasilan SQLite.

## Urutan pekerjaan berikut yang disarankan

1. **Privasi:** OBS-01, termasuk jalur legacy dan security event; tulis tes reproduksi sebelum patch.
2. **Ketahanan logger:** OBS-02, fault injection seluruh sink dan afterCommit/rollback.
3. **Cakupan request dan korelasi:** OBS-03 serta correlation ID untuk security event; uji middleware/Handler sesungguhnya.
4. **Konsistensi security dan schema:** OBS-04/05, termasuk keputusan apakah alert real-time dipertahankan.
5. **Penutupan Wave 1:** MySQL disposable, Blade, pemeriksaan rilis, runbook command deployment/rollback yang cocok dengan Docker, dan smoke test server sesuai akses yang tersedia.
6. **Scope lanjutan:** pilih integrasi audit domain/operation_runs, UI, retensi, serta monitoring operasional berdasarkan kebutuhan pengguna.

Jangan mengganti checklist historis RED/GREEN menjadi selesai tanpa bukti. Laporan ini menjadi titik lanjut screening. Tidak ada perbaikan kode aplikasi yang dilakukan dalam tahap ini.
