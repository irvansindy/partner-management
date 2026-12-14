# Laporan evaluasi vendor

Implementasi 9 Desember 2026.

## Menu dan laporan

- `/admin/vendor-evaluations`: daftar dan ringkasan evaluasi, modal pengajuan/edit/detail, laporan melalui modal.
- `/admin/vendor-evaluation-reports`: tab hasil/peringkat dan analisis; filter vendor, versi template, periode, area, jenis pengadaan, kategori.
- `/admin/vendor-evaluation-reports/{id}`: laporan HTML; `?pdf=1` menghasilkan PDF.
- Dashboard utama menampilkan jumlah vendor selesai dievaluasi, distribusi hasil berskor, serta lima skor tertinggi dan terendah per kelompok. Tiga kelompok periode terbaru ditampilkan; seluruh hasil tersedia melalui tautan laporan.

## Perhitungan

Contoh lengkap tersedia melalui `VendorEvaluationExampleSeeder`: template dan form berlabel SIMULASI, dengan nilai serta keputusan hipotetis (bukan aksi PIC sebenarnya). `is_simulation` memisahkan contoh dari hasil nyata, dashboard, ringkasan jumlah evaluasi nyata, dan antrean tugas. Pilih sumber data Simulasi pada tab laporan untuk membukanya. Seeder idempotent dan tidak mengubah evaluasi lama.

Template menyimpan `scoring_policy` (batas minimum excellent/good/fair) dan parameter menyimpan `weight`, `direction`, `score_target`.

- Rating 1–5 dikonversi menjadi 20–100.
- Higher: `min(100, actual / score_target * 100)`.
- Lower: `min(100, score_target / actual * 100)`; actual nol mendapatkan 100. Target harus positif.
- Setiap parameter menggunakan rata-rata semua PIC yang ditugaskan pada tahapnya. Rata-rata parameter kemudian dibobotkan dengan bobot relatif seluruh parameter. Jumlah PIC tidak menaikkan bobot tahap.
- Narasi ditampilkan utuh tanpa dimasukkan ke skor.
- Skor tidak lengkap/aturan lama tidak mendapat kategori atau peringkat. Template terbit tetap tidak dapat diubah; gunakan salinan versi baru untuk evaluasi berikutnya.
- Rekomendasi otomatis mengikuti kategori dan diberi keterangan bahwa keputusan bisnis harus ditinjau Purchasing.

## Pembandingan

Peringkat hanya untuk status approved dengan seluruh keputusan PIC approved dan skor lengkap. Kelompok pembanding harus sama persis untuk `rubric_id`, `period_start`, dan `period_end`. Duplikat vendor dalam kelompok menggunakan ID evaluasi terbaru. Skor seri mendapat peringkat sama. Filter vendor tidak mengubah posisi relatif dalam kelompok.

Perubahan skor dibanding periode sebelumnya yang tidak tumpang tindih, untuk vendor dan versi template yang sama dalam filter aktif. Tidak ada angka perubahan jika pembanding tidak tersedia. Distribusi menghitung hasil evaluasi, bukan vendor unik lintas periode.

## Akses

- Divisi ATAU departemen bernama Purchasing (trim, case-insensitive) dapat membuka daftar, laporan, PDF, dan ringkasan dashboard.
- Pembuatan/pengeditan evaluasi dan pengelolaan template hanya Purchasing dengan role `super-user`.
- Purchasing `admin` tidak mendapat akses CRUD tersebut. `super-admin` tidak mendapat bypass.
- Gate pembatasan didaftarkan sebelum pemeriksaan permission Spatie agar permission lama tidak melewati pembatasan organisasi.
- Form yang sudah memiliki keputusan PIC atau sudah final tidak dapat diedit, termasuk oleh super-user.

### Akses PIC yang dikonfirmasi pengguna

PIC Warehouse/Finance tetap menilai sesuai penugasan dari Pengaturan Persetujuan. Tugas tersedia di Persetujuan Saya. PIC di luar Purchasing hanya melihat review miliknya, tidak mendapat daftar umum, laporan, PDF, atau jawaban PIC lain. Backend memverifikasi penugasan, tahap aktif dan keputusan yang belum selesai pada setiap submit. Semua PIC satu tahap harus menyetujui sebelum maju.

Purchasing admin tidak membuat/mengedit evaluasi. Jika secara eksplisit ditunjuk sebagai PIC pada alur approval, ia dapat mengisi tugas tersebut; ini terpisah dari hak pengelolaan form.

## Verifikasi

- Pengujian rumus, bobot multi-PIC, data lama, otorisasi Purchasing/role, peringkat terpisah, nilai seri, duplikat, filter vendor, rendering laporan, PDF, dan aturan semua PIC sebelum maju tahap.
- Render daftar, hasil, analisis, ringkasan dashboard, laporan serta PDF diuji pada Docker lokal.
- Pemeriksaan visual interaktif browser belum dilakukan.

### Kantor dan departemen template

Area pembelian menggunakan master kantor (MasterOffice), dengan pilihan departemen dari MasterDepartment. Keduanya wajib untuk membuat atau menyimpan draft; backend memvalidasi ID master. Template menyimpan ID serta nama saat disimpan agar laporan versi terbit tidak berubah mengikuti perubahan nama master. Filter laporan menggunakan ID kantor dan departemen.

Template lama tetap mempertahankan area sebelumnya; tidak ada pemetaan otomatis dari Sales/Factory/ICT/HR. Saat memperbarui draft atau menyalin ke versi baru, pilih kantor dan departemen yang sesuai.

Setelah deployment, jalankan `php artisan migrate --force` untuk menambahkan office_id, department_id, dan department_name sebelum menggunakan formulir baru.
