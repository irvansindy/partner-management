# Rancangan modul evaluasi vendor

Tanggal: 24 November 2026. Status: **dibuka kembali untuk perencanaan pada 1 Desember 2026; implementasi menunggu keputusan bisnis pada execution gate**.

Rancangan data tersedia pada [ERD evaluasi vendor](2026-11-24-vendor-evaluation-erd.md), termasuk diagram visual dan source Mermaid. ERD merupakan usulan untuk ditinjau; implementasi belum dimulai karena keputusan bisnis yang terbuka di bawah belum disahkan. Rencana eksekusi bertahap: [implementation plan](../plans/2026-12-01-vendor-evaluation.md).

Pengelolaan parameter dinamis mengikuti [rancangan template rubric dinamis](2026-12-02-vendor-evaluation-dynamic-rubric-design.md): tipe parameter disediakan sistem, pengelolaan memakai permission khusus, dan perubahan template published dibuat sebagai versi baru.

Dokumen ini menyimpan hasil pembahasan dan keputusan terbuka. Persetujuan membuat rancangan/Excel belum merupakan persetujuan atas bobot, rumus, atau kebijakan keputusan akhir. Jangan mulai implementasi database atau workflow sebelum execution gate pada rencana di atas diselesaikan.

## Tujuan dan batas proses

Evaluasi kinerja vendor setelah transaksi, terpisah dari registrasi dan pre-assessment vendor/customer. Vendor dapat memiliki beberapa evaluasi untuk periode dan area pembelian yang berbeda. Hasil evaluasi tidak otomatis mengubah status registrasi vendor; kebijakan dampaknya belum ditentukan.

Swimlane tetap cukup Purchasing, Unit Penilai/User, dan Manajemen. Detail PIC serta unit dijelaskan dalam narasi dan konfigurasi agar tidak bergantung pada struktur organisasi saat ini.

Area pembelian yang dibahas: Sales, Factory, ICT, dan HR. Area pembelian berbeda dari unit yang memberikan penilaian.

## Keputusan yang sudah dikonfirmasi

1. Admin Purchasing membuat form evaluasi vendor.
2. PIC unit penilai memberikan penilaian sekaligus approval, kemudian diteruskan ke Manager Purchasing.
3. Manager Purchasing memberikan penilaian sendiri dan approval.
4. Direktur Purchasing memberikan penilaian sendiri dan approval final.
5. Setiap PIC yang ditugaskan pada approval wajib memberikan penilaian. Approval saja tanpa penilaian tidak cukup.
6. Warehouse T8 berarti kombinasi departemen Warehouse **dan** kantor/lokasi T8, bukan seluruh pengguna departemen Warehouse.
7. Dasar pemilihan “10 vendor” belum diketahui. Jangan mengasumsikan top 10 nilai transaksi, frekuensi, atau kategori.
8. Setiap scorecard wajib memiliki penilaian **kuantitatif dan kualitatif**. Ketentuan ini berlaku untuk PIC unit penilai, Manager Purchasing, dan Direktur Purchasing.

### Bentuk penilaian wajib

- **Kuantitatif:** hasil yang dapat diukur menggunakan angka dan definisi terverifikasi, seperti jumlah, rasio, nilai aktual terhadap target, periode, satuan, serta bukti/sumber data. Kriteria, bobot, metode konversi, dan agregasi tetap menunggu persetujuan rubric.
- **Kualitatif:** penilaian tertulis yang menjelaskan konteks kinerja vendor, hal yang berjalan baik, kekurangan/risiko, dan alasan rekomendasi reviewer. Catatan harus dapat ditautkan ke bukti atau observasi yang relevan. Prompt final dan apakah rating kualitatif memakai skala terstruktur masih menunggu persetujuan rubric.
- Kedua bagian wajib lengkap sebelum PIC dapat mengirim penilaian dan keputusan. Manager dan Direktur mengisi scorecard mereka sendiri; mereka tidak sekadar menyalin skor tahap sebelumnya.
- Skor kuantitatif dan catatan kualitatif ditampilkan berdampingan, tetapi narasi kualitatif tidak otomatis diubah menjadi angka atau dimasukkan ke rumus total. Kebijakan skor gabungan, jika dibutuhkan, harus disetujui terpisah.
- Keputusan approve/reject/return merupakan keputusan workflow yang dicatat terpisah dari dua komponen penilaian.

Purchasing, Warehouse T8, dan Finance/FAT merupakan calon unit penilai awal. Penugasan harus dapat mengikuti jenis barang/jasa, area pembelian, dan perubahan PIC. Jabatan manager/kepala divisi tidak otomatis memberikan akses ke seluruh evaluasi.

Pada tahap unit penilai, semua PIC yang ditugaskan wajib melengkapi scorecard kuantitatif dan kualitatif serta memberi keputusan sebelum proses maju ke Manager Purchasing. Keharusan ini sudah dikonfirmasi, bukan quorum. Aturan mengganti atau mendelegasikan tugas ketika PIC tidak aktif/berhalangan masih perlu ditetapkan.

## Sumber dan rancangan Excel

- Form manual sumber: `/home/ictsindy/Documents/Form Penilaian PT. Bhumidana Indonesia.xlsx`.
- Draft objektif: [Rancangan_Evaluasi_Vendor_Objektif_v1.xlsx](../../../artifacts/vendor-evaluation/Rancangan_Evaluasi_Vendor_Objektif_v1.xlsx).
- Draft memiliki sheet PETUNJUK, IDENTITAS, PARAMETER, LOG_BUKTI, PENILAIAN, REKAP, REVIEW_APPROVAL, SIMULASI, dan KEPUTUSAN_TERBUKA.
- Draft Excel v1 tersebut berfokus pada rancangan kuantitatif dan belum memuat form kualitatif yang eksplisit. Karena itu, v1 adalah bahan usulan, bukan spesifikasi final; rubric/scorecard versi modul harus menyediakan kedua komponen.
- File sumber berada di laptop asal. Bawa salinannya bila pindah laptop. Draft berada di `artifacts/`; pastikan folder tersebut ikut dipindahkan atau dimasukkan ke repository secara sengaja.

Ringkasan form manual:

| Penilai | Komponen | Bobot |
| --- | --- | --- |
| PCH/Purchasing | Pelayanan eksternal, harga, dokumen HSE | 25% + 20% + 5% = 50% |
| USER/Warehouse | Produk, pelayanan teknis, kepatuhan K3 | 25% + 10% + 10% = 45% |
| FNC/Finance | Administrasi transaksi/tagihan | 5% |

Terdapat 20 kriteria aktif: 10 PCH, 7 USER, dan 3 FNC. Nilai menggunakan skala 1–5 dan rata-rata kelompok berbobot. Form manual belum menyediakan penilaian numerik Direktur tersendiri.

Catatan yang perlu diperbaiki saat menentukan kebijakan:

- Deskripsi persentase dan kategori akhir belum konsisten dengan skala input. Contoh: semua nilai 1 menghasilkan kategori Biasa, sedangkan semua nilai 3 menghasilkan Sangat Bagus pada rumus rekap.
- `AVERAGE` mengabaikan sel kosong, sehingga skor dapat muncul meski penilaian belum lengkap.
- PCH memiliki sel rumus tambahan tanpa kriteria yang jelas. Jangan membuat kriteria baru hanya untuk mengikuti sel tersebut.
- Pernyataan “bagus” perlu diterjemahkan menjadi ukuran, bukti, periode, pembilang, dan penyebut yang konsisten.

## Usulan pengukuran objektif — belum disahkan

### Opsi tipe parameter kuantitatif

Parameter kuantitatif sebaiknya dibuat di master template yang sama dengan komponen kualitatif, bukan diketik bebas setiap kali evaluasi dibuat. Setiap kriteria diberi tipe pengukuran dan aturan konversi tervalidasi.

### Format kuantitatif yang sedang digunakan

Tampilan yang dibagikan menggunakan nama kriteria (contoh *Delivery on Schedule* dan *Fulfillment*), status informasi data (contoh *No On-time Delivery Data*), rating bintang, kolom *Factor*, komentar, sakelar aktif/nonaktif, dan tombol *Calculate*. Ini dicatat sebagai format existing untuk dipertimbangkan saat migrasi rubric; belum cukup informasi untuk menyimpulkan arti bisnis *Factor*, perilaku sakelar, rumus hitung, maupun arti setiap jumlah bintang.

Jika format ini dipertahankan, konfigurasi berikut perlu disimpan di master template dan dikunci pada versi yang dipakai evaluasi:

- Definisi kriteria dan sumber datanya, termasuk cakupan periode dan kondisi “tidak ada data”. Kondisi tanpa data harus menjadi status eksplisit seperti `insufficient_evidence`/N/A sesuai aturan; jangan dihitung sebagai nol, nilai sempurna, atau diabaikan diam-diam.
- Anchor bintang 1–5 dengan deskripsi yang membedakan setiap level dan bukti minimum. Sebelum anchor disetujui, bintang adalah rating judgement reviewer, bukan ukuran kuantitatif yang objektif. Untuk KPI yang memiliki data terukur, sistem sebaiknya menghitung nilai kuantitatif dari aktual/pembilang/penyebut; bintang dapat menjadi rating kualitatif terpisah.
- Arti *Factor*. Jika merupakan bobot kriteria, sebaiknya master yang menentukan bobot dan reviewer tidak mengubahnya per pengajuan. Jika merupakan faktor koreksi lain, definisi, rentang, sumber, dan pengaruhnya terhadap rumus harus disetujui sebelum digunakan.
- Perilaku sakelar. Jika menandai kriteria N/A/tidak berlaku, wajib ada alasan dan aturan persetujuan serta normalisasi bobot. Jika hanya mengaktifkan kriteria, konfigurasi applicability sebaiknya berasal dari template/jenis pengadaan, bukan kontrol yang dapat mengubah rubric oleh penilai.
- Rumus `Calculate`, presisi, pembulatan, bobot, dan kategori hasil. Hasil dihitung backend dari versi rubric yang sama; browser hanya menampilkan simulasi/hasil server dan tidak menjadi sumber angka final.

Komentar sebaiknya menjadi penjelasan/evidence kualitatif, dengan kewajiban isi ditentukan per kriteria atau per scorecard. Jangan menggabungkan teks komentar ke dalam angka tanpa rubric konversi yang eksplisit.

| Opsi | Input yang dicatat | Contoh penggunaan | Catatan |
| --- | --- | --- | --- |
| Rasio/persentase keberhasilan | Pembilang dan penyebut dengan satuan, periode, dan bukti | Pengiriman tepat waktu / seluruh pengiriman jatuh tempo; unit lolos inspeksi / unit diperiksa | Cocok untuk KPI yang hasilnya berupa tingkat keberhasilan. Penyebut nol atau data kosong harus menjadi insufficient evidence/N/A sesuai aturan, bukan skor otomatis. |
| Aktual dibanding target | Nilai aktual, target, satuan, periode, arah yang diharapkan (lebih tinggi atau lebih rendah), bukti | Waktu respons dibanding SLA; harga invoice dibanding harga PO | Target dan aturan batas/cap harus dikunci sebelum periode dinilai. Jangan menerima formula bebas dari pembuat form. |
| Kepatuhan checklist | Jumlah butir berlaku dan jumlah butir terpenuhi, plus bukti per butir bila diwajibkan | Kelengkapan dokumen, pemenuhan checklist K3L | Setiap butir harus jelas dan relevan; N/A perlu alasan serta persetujuan. |
| Frekuensi/jumlah kejadian | Jumlah kejadian beserta total transaksi/paparan dan periode | Jumlah keterlambatan atau keluhan | Jangan menilai hitungan mentah tanpa pembagi/paparan; vendor dengan volume transaksi berbeda tidak sebanding. |
| Skala angka manual 1–5 | Pilihan angka dengan definisi perilaku per level | Penilaian mutu layanan ketika data transaksi terukur tidak tersedia | Angka 1–5 tidak otomatis objektif. Gunakan anchor/deskripsi dan contoh bukti tiap level; tempatkan sebagai rating kualitatif terstruktur kecuali definisi kuantitatifnya benar-benar jelas. |

**Rekomendasi:** implementasikan tiga tipe utama—rasio/persentase, aktual-vs-target, dan checklist—dengan frekuensi/jumlah sebagai metrik pendukung yang dinormalisasi. Gunakan opsi skala 1–5 hanya untuk rubric ber-anchor yang disepakati. Perhitungan disediakan oleh tipe yang dikontrol sistem; admin mengisi konfigurasi terstruktur seperti arah, target, cap, unit, dan bobot.

| KPI | Pengukuran berbasis bukti | Calon penilai | Usulan bobot |
| --- | --- | --- | --- |
| K01 Ketepatan waktu | Pengiriman jatuh tempo yang diterima tepat waktu / seluruh pengiriman jatuh tempo yang dinilai | Warehouse | 20% |
| K02 Kualitas/spesifikasi | Unit inspeksi yang lolos pemeriksaan pertama / seluruh unit inspeksi yang dinilai | Warehouse | 25% |
| K03 Pemenuhan jumlah | Jumlah yang dipenuhi sesuai komitmen / jumlah yang wajib dipenuhi, dengan satuan konsisten | Warehouse | 10% |
| K04 Respons | Permintaan dengan respons substantif sesuai SLA / seluruh permintaan yang memenuhi syarat | Purchasing | 10% |
| K05 Penyelesaian keluhan | Keluhan yang selesai dan diterima sesuai SLA / keluhan yang jatuh tempo pada periode | Purchasing + user | 10% |
| K06 Kepatuhan harga/PO | Transaksi yang sesuai harga/ketentuan PO / transaksi yang diperiksa | Purchasing | 10% |
| K07 Kelengkapan tagihan | Paket tagihan lengkap dan benar pada pengajuan pertama / seluruh paket yang diperiksa | Finance | 10% |
| K08 Kepatuhan K3L | Butir checklist yang dipenuhi / butir yang berlaku | PIC terkait | 5% |

Rancangan ini menggunakan pencapaian 0–100, bukan langsung mempertahankan skala manual 1–5. Bobot di atas tidak menggantikan kebijakan perusahaan sampai disetujui. K06 mengukur kepatuhan kontrak, bukan otomatis menilai apakah harga paling kompetitif di pasar.

Aturan pengukuran yang perlu difinalkan:

- Tetapkan unit observasi, periode, SLA, sumber bukti, dan batas tanggal sebelum hasil diketahui. Jangan mencampur kg dan pcs sebagai penyebut yang sama.
- Simpan referensi PO, penerimaan, inspeksi, invoice, atau tiket beserta waktu dan PIC. Hindari bukti ganda dan penalti ganda atas kejadian yang sama tanpa aturan.
- Perubahan jadwal/PO dan pengecualian harus terdokumentasi; jangan mengubah target setelah mengetahui hasil untuk menaikkan skor.
- Tidak ada data berarti bukti belum cukup. Jangan otomatis memberi 0 atau 100.
- N/A hanya untuk kriteria yang tidak berlaku, dengan alasan dan persetujuan. Tidak ada keluhan merupakan calon kondisi N/A, bukan otomatis nilai sempurna.
- Normalisasi N/A: `SUM(pencapaian × bobot yang berlaku) / SUM(bobot yang berlaku)`; jika tidak ada bobot yang berlaku, jangan menghasilkan skor.
- Usulan kategori: >=90 Sangat Bagus Sekali, >=80 Sangat Bagus, >=70 Bagus, >=60 Biasa, <60 Buruk. Seluruh ambang masih usulan.
- Barang dan jasa membutuhkan definisi berbeda. Untuk jasa gunakan milestone, hasil pekerjaan, penerimaan, dan SLA yang relevan.
- Penilaian Manager dan Direktur harus memiliki rubric sendiri yang disepakati. Jangan menduplikasi skor PCH, atau memasukkannya ke rata-rata akhir tanpa bobot yang jelas.
- Setiap rubric stage wajib mencakup komponen kuantitatif dan kualitatif; finalisasi prompt narasi, skala kualitatif, kelengkapan bukti, dan kontribusinya pada ringkasan akhir masih menunggu persetujuan.
- Skor tinggi tidak menggantikan keputusan approval. Aturan temuan kritis seperti K3/fraud dan dampaknya belum ditetapkan.

## Rancangan modul aplikasi — perlu ditinjau saat dilanjutkan

Menu terpisah **Evaluasi Vendor** untuk daftar evaluasi, pembuatan, detail, bukti, tugas penilaian, dan riwayat. Sediakan halaman pengaturan/master template untuk membuat parameter kuantitatif dan kualitatif, mengatur applicability area/jenis barang-jasa, serta menerbitkan versi template. Saat membuat evaluasi, Admin Purchasing memilih template published yang sesuai; sistem menyalin versi/parameter ke evaluasi dan mengunci snapshot-nya. Jika belum ada template published yang cocok, pembuatan evaluasi tidak dapat dilanjutkan. Form mengikuti pola komponen aplikasi yang sudah ada, tetapi evaluasi internal harus memakai login dan penugasan PIC. Jangan menyalin akses token anonim dari form registrasi publik.

Usulan konfigurasi approval tetap dalam Setting Approval, dengan jenis proses Registrasi Vendor, Registrasi Customer, dan Evaluasi Vendor yang terpisah. Persetujuan Saya dapat menampilkan tugas evaluasi dengan filter jenis proses. Penempatan menu ini masih usulan desain.

Entitas konseptual: template/version, evaluation, assigned reviewer/stage, criterion result, evidence reference, approval decision, dan history. Nama tabel serta detail relasi belum merupakan kontrak implementasi. Evaluasi menyimpan versi rubric/bobot dan snapshot penugasan agar perubahan konfigurasi tidak mengubah riwayat.

Backend harus memeriksa pengguna yang ditugaskan, ruang lingkup organisasi, tahap aktif, kelengkapan skor/bukti, dan status final pada setiap submit. Gunakan transaksi dan penguncian untuk mencegah submit ganda serta perubahan lewat POST langsung setelah tombol diaktifkan melalui DevTools. Catat aktor, waktu, alasan, keputusan, dan versi revisi.

**Perbedaan dengan approval registrasi saat ini:** `app/Services/ApprovalService.php` menandai PIC lain pada tahap yang sama sebagai skipped setelah satu PIC memutuskan. Jangan memakai perilaku tersebut untuk aturan ALL PIC evaluasi, dan jangan mengubah perilaku registrasi secara global. Pisahkan strategi proses atau buat layanan khusus yang tetap menjaga kompatibilitas registrasi.

## Keputusan terbuka sebelum implementasi

| Keputusan | Yang perlu ditetapkan |
| --- | --- |
| Pemilihan vendor | Dasar top 10, kategori, periode, pengecualian; apakah pemilihan manual diperbolehkan |
| Vendor yang memenuhi syarat | Harus approved, harus punya transaksi, jumlah transaksi minimum, sumber riwayat transaksi |
| PIC unit penilai | PIC per area dan organisasi yang cocok; aturan penggantian/delegasi jika PIC tidak aktif atau berhalangan |
| Rubric | Tetap memakai manual atau KPI baru; bobot, target, kategori, barang vs jasa; format kuantitatif dan kualitatif |
| Manager/Direktur | Kriteria kuantitatif dan kualitatif masing-masing dan kontribusi angka ke skor akhir |
| Return vs reject | Siapa dapat mengembalikan, tujuan revisi, kapan reject final |
| Revisi | Skor/approval mana yang harus diulang setelah data atau bukti berubah |
| Bukti dan N/A | Standar dokumen, validasi penyebut, persetujuan pengecualian, masa simpan |
| Dampak hasil | Status evaluasi, tindak lanjut, periode evaluasi ulang; dampak pada master vendor |

## Urutan kerja ketika diminta melanjutkan

1. Buka dokumen ini dan draft Excel; selesaikan keputusan terbuka yang memengaruhi alur dan perhitungan bersama pengguna.
2. Susun spec final dan acceptance criteria. Jangan mengisi keputusan yang belum disepakati sebagai asumsi tersembunyi.
3. Implementasikan template/version dan evaluasi draft dengan scope organisasi serta bukti transaksi.
4. Implementasikan penilaian setiap PIC dan validasi skor/bukti/N/A pada backend dan frontend.
5. Implementasikan urutan unit penilai → Manager Purchasing → Direktur Purchasing, termasuk revisi/reject dan histori sesuai kebijakan final.
6. Tambahkan rekap, filter, tugas approval, tampilan ID/EN, dan audit yang sudah disamarkan.
7. Uji salah aktor, salah lokasi/departemen, skor kosong, seluruh PIC wajib, submit bersamaan, perubahan status final, revisi, normalisasi N/A, dan kompatibilitas registrasi.

Dokumen ini menghindarkan pengulangan pembahasan, tetapi belum merupakan spesifikasi siap produksi tanpa penyelesaian keputusan terbuka. Tidak ada migration, route, menu, atau perubahan approval evaluasi yang dijalankan dalam pekerjaan dokumentasi ini.
