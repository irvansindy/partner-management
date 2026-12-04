# Rancangan template evaluasi vendor dinamis

Tanggal: 2 Desember 2026. Status: **rancangan pendekatan disetujui pengguna; menunggu tinjauan dokumen sebelum implementasi**.

## Tujuan

PIC yang mendapat izin pengelolaan template dapat menyusun, mengubah, dan menerbitkan beberapa versi rubric evaluasi vendor tanpa perubahan kode setiap kali daftar parameter berubah. Parameter kuantitatif dan kualitatif berada dalam template yang sama, tetapi tipe input dan aturan penilaiannya tervalidasi oleh aplikasi.

Template berlaku untuk evaluasi pascatransaksi, mendukung Sales, Factory, ICT, dan HR serta jenis barang/jasa, dan menghasilkan scorecard tersendiri untuk PIC unit, Manager Purchasing, dan Direktur Purchasing. Setiap PIC wajib memberi penilaian kuantitatif dan kualitatif serta keputusan.

## Alternatif yang dipertimbangkan

1. **Parameter baku dengan nilai yang dapat diubah.** Mudah dikendalikan, tetapi sulit menambah kriteria baru tanpa perubahan kode.
2. **Template dinamis dengan tipe parameter terkontrol — dipilih.** PIC berwenang dapat menambah, menyunting, mengurutkan, dan mengelompokkan kriteria serta mengatur konfigurasi yang diizinkan. Sistem tetap menentukan tipe data, validasi, dan cara hitung. Pendekatan ini memberi fleksibilitas tanpa formula bebas.
3. **Parameter dan formula bebas.** Paling fleksibel, tetapi validasi, audit, dan perbandingan antarversi menjadi sulit; tidak dipilih.

## Rancangan yang dipilih

### Pengelolaan akses dan template

- Hak pengelolaan template memakai permission khusus, misalnya `vendor-evaluation-template.manage`; jangan memberi hak ini otomatis hanya karena seseorang adalah approver atau PIC penilai.
- Pengguna yang memiliki permission tersebut dapat membuat template, membuat versi draft, mengatur area/jenis pengadaan yang berlaku, menambah dan mengurutkan section serta parameter, menguji contoh perhitungan, lalu menerbitkan versi.
- Daftar awal PIC pemegang permission dan siapa yang menyetujuinya belum ditetapkan. Sampai diputuskan, jangan hardcode jabatan atau nama pengguna sebagai pengelola.
- Draft dapat diedit dan diarsipkan selama belum dipakai. Versi published tidak dapat diedit atau dihapus; perubahan dibuat dengan menyalin ke versi baru.
- Setiap template mempunyai kode stabil dan nomor versi meningkat. Status minimal: draft, published, archived. Archive mencegah penggunaan baru namun tidak menghapus histori.
- Template published yang berlaku dipilih Admin Purchasing saat membuat evaluasi berdasarkan area dan jenis barang/jasa. Evaluasi yang sudah dibuat tetap menunjuk snapshot versi dan kriteria yang dipilih.

### Builder parameter

Setiap parameter mempunyai nama, instruksi, section/PIC stage, urutan, wajib/tidak, applicability, kebutuhan bukti, aturan N/A/insufficient evidence, dan konfigurasi tipe. Tipe tidak berupa input bebas atau ekspresi kode.

Tipe kuantitatif yang disediakan:

- rasio/persentase dengan pembilang, penyebut, periode, dan satuan;
- aktual dibanding target dengan arah lebih tinggi/lebih rendah dan batas konversi;
- checklist dengan butir berlaku dan terpenuhi;
- jumlah/frekuensi kejadian yang dinormalisasi terhadap transaksi/paparan.

Tipe kualitatif yang disediakan:

- catatan naratif dengan prompt terstruktur dan batas panjang;
- rating 1–5 opsional dengan anchor/deskripsi setiap level, disimpan sebagai rating rubric dan tidak otomatis dicampur dengan total kuantitatif.

Parameter dapat berjenis kuantitatif, kualitatif, atau gabungan bila bentuk inputnya jelas. Setiap scorecard stage tetap harus memiliki komponen kuantitatif dan kualitatif wajib. Pilihan bintang tanpa anchor tidak dianggap objektif.

Bobot, target, satuan, aturan konversi, anchor, dan kebijakan bukti/N/A dikonfigurasi pada parameter atau kebijakan template. Bobot dan formula final masih menunggu persetujuan bisnis. Perhitungan hanya menggunakan aturan yang disediakan aplikasi dan berjalan di backend; tidak ada formula PHP, SQL, JavaScript, atau ekspresi arbitrer dari builder.

### Siklus hidup dan integritas histori

```text
Draft → Validasi → Published → Archived
  └──── edit/preview ───┘       └─ tidak bisa dipilih untuk evaluasi baru
Published → salin sebagai versi baru → Draft
```

- Sebelum publish, sistem memvalidasi kelengkapan kedua jenis penilaian, section/stage, applicability, target/bobot yang diwajibkan, anchor rating, serta aturan tanpa data.
- Evaluasi baru memilih satu versi published yang cocok. Simpan `template_id`, `version_no`, dan snapshot konfigurasi rubric pada revision.
- Evaluasi aktif dan historis tidak berubah ketika template baru diterbitkan atau template lama diarsipkan.
- Ubah parameter setelah publish dilakukan dengan versi baru; perubahan tidak menulis ulang skor atau keputusan sebelumnya.
- Audit mencatat aktor, waktu, perubahan draft, publish/archive, dan alasan. Keputusan scorecard dan approval tetap append-only sesuai desain proses.

## Batas dan asumsi

- Rancangan ini menentukan cara konfigurasi dibuat dinamis, bukan menetapkan KPI bisnis, bobot, target, ambang kategori, dasar pemilihan 10 vendor, atau pengaruh hasil terhadap status vendor.
- Nama dan struktur menu pengelolaan mengikuti pola admin aplikasi setelah spesifikasi final.
- Jumlah kriteria/section tidak dibatasi secara artifisial; validasi dan batas ukuran payload ditetapkan saat implementasi.
- Format manual bintang, Factor, toggle, comments, dan Calculate belum disalin mentah. Arti Factor/toggle dan rumus lama perlu dipastikan; hanya konsep yang disetujui dipetakan ke field rubric terkontrol.

## Kriteria penerimaan rancangan

- Pengelola berizin bisa membuat beberapa template dan draft versi baru tanpa mengubah kode.
- Pengguna tanpa permission tidak bisa membuat, mengubah, menerbitkan, atau mengarsipkan template, termasuk melalui request langsung.
- Parameter tersedia dari daftar tipe yang disediakan; formula arbitrer ditolak.
- Template tidak dapat diterbitkan jika scorecard wajib kuantitatif/kualitatif atau konfigurasi pengukuran belum lengkap.
- Published version immutable; aksi “buat versi baru” mempertahankan histori dan memberi ruang perubahan baru.
- Admin Purchasing hanya dapat memilih versi published yang berlaku untuk area/jenis barang-jasa evaluasi.
- Snapshot memastikan perubahan/arsip template tidak mengubah evaluasi yang sudah dibuat.
- Setiap PIC memasukkan scorecard kuantitatif dan kualitatif; narasi tidak otomatis menjadi angka.

## Hubungan ke dokumen modul

Dokumen ini melengkapi [rancangan bisnis](2026-11-24-vendor-evaluation-design.md), [ERD](2026-11-24-vendor-evaluation-erd.md), dan [rencana implementasi](../plans/2026-12-01-vendor-evaluation.md). Implementasi tetap menunggu execution gate kebijakan bisnis pada rencana tersebut dan persetujuan atas rancangan ini.
