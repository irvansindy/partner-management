# Kontrak schema dan rollback observability

Status: poin 5 selesai pada 24 November 2026. [Rencana lanjutan](superpowers/plans/2026-11-24-observability-follow-up.md).

## Keputusan rollback

Migration `2026_11_05_000002_expand_observability_foundation.php` menambah tabel audit/operation dan kolom kompatibilitas pada tabel legacy. `up()` memeriksa keberadaan objek sebelum membuatnya. Tidak ada riwayat kepemilikan yang dapat membedakan kolom/tabel buatan migration ini dari objek yang sudah ada sebelum deployment atau sebelum partial run.

Karena itu kontraknya adalah **rollback kode dengan schema dan data tetap dipertahankan**. `down()` sengaja tidak menjalankan DDL pada SQLite maupun MySQL. Tabel/kolom baru yang dibuat migration juga tetap ada, termasuk row audit dan operation history. Ini bukan restorasi struktur database ke kondisi sebelum migration.

Menghapus hanya berdasarkan nama tabel/kolom berisiko menghilangkan data yang sudah ada. Tidak ditambahkan ledger kepemilikan retroaktif yang menebak asal objek lama. Penghapusan schema/contraction harus menjadi migration terpisah dengan inventaris dependency, kepemilikan, dan kebijakan retensi yang ditinjau.

## Alur maju dan kompatibilitas

1. Tabel legacy `request_logs`, `master_activity_logs`, dan `blocked_requests` harus sudah tersedia dari migration dasarnya. Reader `activity_logs` tetap dipertahankan.
2. Migration menambah `audit_events`, `audit_event_changes`, `operation_runs`, serta kolom telemetry/korelasi yang belum ada.
3. Kolom atau tabel yang sudah ada tidak diganti. Definisi yang sudah ada harus kompatibel dengan reader/writer aplikasi; pemeriksaan keberadaan bukan validasi menyeluruh atas tipe, index, atau schema kustom.
4. Jika forward migration gagal setelah sebagian DDL selesai, perbaiki prasyarat yang menyebabkan kegagalan lalu jalankan kembali. Tes membuktikan kasus tabel blocked_requests belum tersedia: langkah sebelumnya tetap ada dan dapat dilanjutkan tanpa duplikasi/kehilangan row audit.
5. Reader/writer legacy tetap dapat bekerja sebelum expansion, setelah expansion, dan setelah rollback kode karena kolom tambahan nullable/default dan tabel legacy tidak dihapus.

Tidak ada perubahan baru pada kontrak `up()` di poin 5; perbaikannya ada pada kebijakan `down()`. Instalasi yang migration-nya sudah applied tidak membutuhkan migration forward tambahan hanya untuk menerima perbaikan rollback ini. File migration dengan implementasi down yang aman harus ikut versi kode yang digunakan operator.

## Migration history berbeda dari schema

Laravel tetap menghapus entry migration history ketika perintah rollback menjalankan down dengan sukses. Dengan kontrak ini, tabel/kolom tetap ada walaupun entry tersebut sudah tidak tercatat sebagai applied. Menjalankan migrate lagi akan memakai pemeriksaan keberadaan pada up dan mendaftarkan migration kembali.

Pengujian melalui Artisan membuktikan urutan migrate → rollback terarah → migrate ulang, termasuk perubahan entry history dan row audit yang tetap tersimpan. Pemanggilan down berulang juga tidak gagal.

Untuk operasional, gunakan pengembalian versi aplikasi yang kompatibel sebagai rollback standar dan biarkan expansion tetap ada. **Jangan menjalankan implementasi down dari revisi lama** yang masih berisi dropColumn/dropTable. Instruksi lama “deploy kode sebelumnya lalu rollback schema” digantikan oleh kontrak ini. Runbook rilis lengkap dilanjutkan pada poin 6.

Perintah migrate:rollback pada tes hanya diarahkan ke satu migration dalam database disposable; itu bukan instruksi untuk menjalankannya pada database operasional atau satu batch migration aplikasi secara umum.

## Batas append-only

AuditLogger membuat event dan perubahan baru; append-only saat ini adalah konvensi writer aplikasi. Model Eloquent maupun database tidak melarang update/delete melalui pemanggil lain atau SQL langsung. Foreign key audit_event_changes juga masih memiliki cascade delete dari parent. Jadi storage ini belum merupakan sistem immutable/tamper-proof.

`operation_runs` dirancang untuk status, statistik, dan waktu eksekusi yang dapat diperbarui. Tabel activity legacy juga tetap dapat memperbarui ringkasan master. Kebijakan immutability, hak akses DB yang lebih ketat, dan pruning merupakan scope terpisah.

## Pengujian yang dapat dijalankan ulang

SQLite memakai kontrak yang sama dengan MySQL:

```sh
APP_CONFIG_CACHE=/tmp/partner-no-config-cache.php DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --filter='ObservabilityMigrationExecutionTest|ObservabilityMigrationTest'
```

Untuk MySQL:

```sh
bash scripts/test-observability-migrations.sh
```

Runner memerlukan Docker serta image yang sudah tersedia: `mysql:8.0` dan `partner-management-php:latest`. Nama image dapat diatur melalui `OBSERVABILITY_MYSQL_IMAGE`/`OBSERVABILITY_PHP_IMAGE`. Runner memakai `--pull never`; tidak mengunduh atau membangun image secara otomatis.

Isolasi runner:

- Container MySQL baru dengan label `codex.task=observability-wave1-migration`, network none, tanpa published port, dan data pada tmpfs.
- PHP test berjalan di container sementara dengan namespace jaringan MySQL tersebut; project di-mount read-only, cache/berkas sementara di /tmp.
- Bootstrap default database diarahkan ke SQLite memory. Test kemudian membuat koneksi khusus ke database `observability_scratch_contract` di MySQL sementara.
- `ObservabilityMySqlMigrationTest` menolak berjalan tanpa flag disposable dan nama database berawalan observability_scratch_. Nama database aktif diverifikasi sebelum fixture dibersihkan.
- Fixture dropAllTables hanya berlaku pada database scratch tersebut. Shared_mysql dan database aplikasi tidak menjadi target.
- Trap runner menghentikan container MySQL miliknya setelah selesai/gagal; --rm dan tmpfs membersihkan penyimpanannya. Hasil run ini diverifikasi tidak menyisakan container uji berlabel tersebut.

Test integration MySQL berada di `tests/Integration` dan dijalankan secara eksplisit oleh runner, bukan secara otomatis dalam suite Unit/Feature biasa. Full suite tetap aman menggunakan SQLite memory.

## Bukti penyelesaian

Sebelum patch: SQLite **3 gagal / 3 lulus**; MySQL **3 error / 2 gagal / 1 lulus**. Kegagalan mereproduksi hilangnya tabel/data audit, terhapusnya kolom preexisting, serta rollback berulang yang melempar error MySQL.

Setelah patch, tujuh kontrak yang sama lulus pada SQLite dan **MySQL 8.0.46**:

1. Expansion baru → down berulang → up ulang mempertahankan schema dan data audit/operation.
2. Kolom legacy yang sudah ada beserta nilainya dipertahankan.
3. Tabel observability, kolom kustom, dan row dari versi sebelumnya tetap ada.
4. Forward yang gagal sebagian dapat dilanjutkan.
5. Reader/writer legacy berfungsi pada tiga tahap.
6. Down tanpa informasi ownership tidak mengubah schema lama.
7. Artisan memperbarui history rollback/reapply tanpa kehilangan audit.

Hasil akhir: **8 tes SQLite terarah lulus** (7 kontrak + 1 pemeriksaan schema), **7 tes MySQL lulus / 132 assertions**, serta **390 tes suite lokal lulus** (20,05 detik). Syntax **29 file PHP lulus**, bash syntax runner lulus, dan diff check bersih. Dua tes migration lama diperluas menjadi tujuh kontrak, sehingga suite lokal bertambah lima kasus. Tujuh eksekusi MySQL dilaporkan terpisah dari 390 tes lokal.

Verifikasi ini hanya untuk foundation observability dengan fixture schema legacy yang kompatibel. Ini tidak membuktikan seluruh migration historis aplikasi, perilaku concurrency bisnis pada MySQL, atau kondisi database/server production. Tidak ada migration/rollback yang dijalankan pada data operasional; pemeriksaan rilis/proxy/server tetap berada pada poin 6.
