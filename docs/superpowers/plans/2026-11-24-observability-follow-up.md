# Observability Follow-up Implementation Plan

> Status pekerjaan: **HOLD sesuai permintaan pengguna** setelah penutupan verifikasi lokal poin 1–6. Deployment dan pemeriksaan production belum dijalankan. Pembahasan aktif kembali ke rancangan modul evaluasi vendor.

> Pelaksanaan inline menggunakan workflow executing-plans dan TDD. Checklist mencatat hasil yang sudah dibuktikan, tanpa mengubah checklist historis Wave 1.

**Goal:** Menuntaskan temuan Wave 1 dari [screening 24 November](../../observability-screening-2026-11-24.md).

**Architecture:** Pertahankan tabel dan kontrak bisnis yang ada. Gunakan redactor rekursif untuk data audit serta allowlist metadata pada security event. Perbaikan tiap tahap disertai tes perilaku dan dapat ditinjau terpisah.

**Tech stack:** Laravel 8, PHP, PHPUnit, SQLite untuk pengujian lokal; MySQL disposable untuk verifikasi migrasi lanjutan.

## 1. Privasi dan penyamaran data (OBS-01)

Scope: `config/audit.php`, `app/Audit/AuditContext.php`, `AuditRedactor.php`, `AuditDiff.php`, `UserActivityLogger.php`, `SecurityLogSanitizer.php`, `SecurityLogHelper.php`, `SecurityAlertEvent.php`, dan `SanitizeInputMiddleware.php`.

- [x] Tambahkan tes gagal untuk nested diff, alias credential, objek/file, dan persistence log legacy.
- [x] Tambahkan tes gagal yang memeriksa security database/file/notification/event tanpa token URL, header, payload, atau IP mentah.
- [x] Terapkan redactor konsisten tanpa mengubah data sumber/model bisnis.
- [x] Terapkan allowlist security metadata pada jalur normal maupun fallback; hindari full URL dan User-Agent mentah pada alasan kejadian.
- [x] Jalankan tes terarah, suite lengkap, PHP syntax, dan diff check; catat batas perubahan.

Acceptance: data sensitif sintetis tidak ditemukan pada hasil tersimpan; perubahan nama/status dan correlation ID tetap dapat ditelusuri. Penanganan gagal sink masuk tahap 2. Tidak membersihkan log historis secara otomatis.

Kebijakan hasil implementasi: [data observability](../../observability-data-policy.md), termasuk sentinel IP untuk schema legacy, User-Agent null, allowlist security context, dan batas redaction free text.

**Status poin 1: selesai secara lokal, 24 November 2026.** Red phase membuktikan kebocoran pada alias/nested audit, snapshot rekening legacy, dan security event; dua tes tambahan juga membuktikan kebocoran lewat User-Agent pada audit/telemetry. Setelah patch: 20 tes observability terarah lulus, suite lengkap 326 lulus (17,86 detik), syntax 14 file PHP lulus, dan diff check bersih. Enam tes baru ditambahkan; tes lama diperluas. Pengujian persistence memakai SQLite in-memory dan file log sementara, bukan database/server operasional. Hasil tahap selanjutnya dicatat pada bagian masing-masing di bawah.

## 2. Ketahanan logger (OBS-02)

- [x] Reproduksi kegagalan context, persistensi DB, channel, notifikasi, broadcast, serta fallback logger lewat fault injection.
- [x] Lindungi batas fondasi observability agar kegagalannya tidak mengubah status/hasil proses bisnis atau penolakan request.
- [x] Uji audit afterCommit, rollback, serta logger legacy pada transaksi dan beberapa request berurutan.
- [x] Verifikasi tes terarah dan suite lengkap.

Acceptance: hasil bisnis/rejection tetap sama ketika sink observability gagal; tidak terjadi rekursi fallback.

**Status poin 2: selesai secara lokal, 24 November 2026.** Red phase: 25 gagal dan 6 lulus pada skenario kegagalan konteks/fallback, rollback state legacy, dan sink security. Setelah patch dan tambahan cek pemulihan/privasi fallback/rate limit: 34 tes terarah lulus; suite lengkap **355 lulus** (18,15 detik); syntax **20 file PHP lulus** dan diff check bersih. Tahap ini menambahkan 29 test case terhadap baseline 326.

Implementasi dan bukti:

- `app/Support/ObservabilityFailure.php`: warning hanya berisi kelas exception, request ID, dan metadata aplikasi; kegagalan fallback dihentikan tanpa rekursi. Pesan exception/SQL tidak disalin.
- `AuditLogger`: konteks masuk blok try; persistensi gagal mengembalikan null; registrasi callback afterCommit juga terlindungi.
- `SanitizeInputMiddleware`: konteks telemetry ikut terlindungi; kegagalan tiap sink security tidak melewati sink lainnya atau mengganti exception/respons bisnis.
- `RequestIdMiddleware`: shared logging context tidak memblokir request bila channel gagal; state legacy dibersihkan pada awal dan finally akhir request, termasuk exception.
- `UserActivityLogger`: detail dan ringkasan master ditulis dalam transaksi/savepoint audit; kegagalan audit ditangani tanpa menggagalkan write bisnis. Ringkasan dibaca kembali dari DB agar aksi yang sudah di-rollback tidak muncul kembali. Cache master direset setelah kegagalan dan per-request.
- Tes membuktikan commit luar/nested, pembatalan callback saat rollback, kegagalan audit setelah bisnis committed, pemulihan log setelah error sementara, serta beberapa request dengan objek request baru maupun yang dipakai ulang.
- Tes fault injection mencakup context, database, file/channel, notification, broadcast, seluruh sink sekaligus, dan fallback yang turut gagal. Respons 201/422, exception bisnis yang sama, 403, serta 429 dengan Retry-After dipertahankan.

```sh
APP_CONFIG_CACHE=/tmp/partner-no-config-cache.php DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --filter='AuditLoggerTest|RequestIdMiddlewareTest|ObservabilityResilienceTest|LegacyActivityResilienceTest'
APP_CONFIG_CACHE=/tmp/partner-no-config-cache.php DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test
git diff --check
```

Batas: verifikasi ini menggunakan SQLite in-memory dan file sementara, belum MySQL/server. Saat semua sink gagal, audit dapat tidak tercatat; proses bisnis tetap menjadi prioritas. Perbaikan ini mencakup audit baru/legacy dan middleware telemetry/security, bukan refactor seluruh pemanggilan Log ad hoc pada setiap modul. Pengukuran/cakupan telemetry dilanjutkan pada poin 3 di bawah. Integrasi worker dan lifecycle lintas job masih mengikuti scope lanjutan.

## 3. Cakupan telemetry dan korelasi (OBS-03)

- [x] Uji request public/user dan status 200/302/401/403/404/413/415/422/429/500/503 pada pipeline sesungguhnya.
- [x] Pastikan penolakan sebelum controller tetap tercatat dengan request ID dan status akhir yang sesuai.
- [x] Tetapkan arti duration/response size, termasuk streamed/binary response.
- [x] Uji propagasi header error dan normal serta konteks lintas request; verifikasi suite.

Acceptance: satu catatan telemetry per request dalam cakupan aplikasi, tanpa payload; batas pengukuran terdokumentasi.

**Status poin 3: selesai secara lokal, 24 November 2026.** Pencatatan dipindahkan ke listener `RecordRequestTelemetry` pada event Laravel `RequestHandled`, bukan menambahkan logger kedua di middleware. Status dan ukuran diambil setelah Handler menghasilkan respons akhir. Marker per-request mencegah duplikasi; RequestIdMiddleware mengukur durasi dan mengosongkan ID pada shared logger saat selesai tanpa menghapus konteks lain.

Initial RED: 13 gagal dan 8 lulus. Hasil akhir: **24 tes baru melalui HTTP kernel lulus**, suite lengkap **379 lulus** (18,60 detik), syntax **24 file PHP lulus**, dan diff check bersih. Tes telemetry/fault injection lama diperbarui ke batas kernel agar perilaku fail-open poin 2 tetap dibuktikan. Cakupan tambahan meliputi 400, penolakan User-Agent, CORS preflight, error HTML, range file, HEAD/204/304, ID invalid, actor berurutan, event duplikat, dan route dengan sanitizer tambahan.

Definisi pengukuran, semantik null, serta batas cakupan tersedia di [telemetry request dan korelasi](../../observability-request-telemetry.md). Streaming tidak dijalankan demi logging; ukuran yang belum diketahui bernilai null. Penolakan Nginx sebelum PHP dan verifikasi deployment/cache event masih perlu pemeriksaan server pada tahap rilis. Status tahap selanjutnya dicatat di bawah.

## 4. Konsistensi security event (OBS-04)

- [x] Putuskan kebutuhan alert real-time berdasarkan reader/UI yang benar-benar dipakai.
- [x] Satukan jalur file/channel agar rotasi berlaku konsisten dan hindari pencatatan ganda.
- [x] Pastikan korelasi antarsink; bila broadcast dipertahankan, uji ShouldBroadcast dan otorisasi channel super-admin.
- [x] Dokumentasikan retensi file vs tabel DB dan uji kontrak pembacanya.

Acceptance: sink yang dipertahankan berfungsi dan memiliki kontrak jelas; data aman dari tahap 1 tetap terjaga.

**Status poin 4: selesai secara lokal, 24 November 2026.** Tidak ditemukan consumer real-time aktif: Echo dikomentari, provider broadcast aplikasi tidak aktif, channel security belum diotorisasi, dan event sebelumnya tidak implements ShouldBroadcast. Keputusan: pertahankan event lokal dan simpanan notifikasi; alur security tidak menggunakan broadcaster. Tidak ada endpoint/subscription baru sehingga uji otorisasi channel tidak diperlukan pada tahap ini. Tes membuktikan BroadcastFactory tidak dipanggil dan subscriber lokal tetap menerima event.

Penulisan file disatukan pada channel security daily; constructor event tidak lagi menulis `blocked_requests.log` atau membaca request global. File, BlockedRequest, notifikasi, dan event menggunakan snapshot aman serta request ID yang sama, termasuk fallback. Request ID ditambahkan pada message notifikasi tanpa migration schema. Retensi file/DB dan kontrak reader dijelaskan pada [security event dan retensi](../../observability-security-events.md).

Initial RED: **5 gagal**. Setelah implementasi: **6 tes baru**, **23 tes terarah lulus**, full suite **385 lulus** (18,17 detik), syntax **25 file PHP lulus**, dan diff check bersih. Rotasi handler nyata diuji di direktori sementara dengan batas dua file; file legacy historis tetap utuh. Uji HTTP kernel memastikan korelasi respons 403/telemetry/semua sink. Fault injection event lokal tetap menjaga hasil bisnis. Status pengujian MySQL disposable dilanjutkan pada poin 5; verifikasi production masih perlu tahap rilis.

## 5. Kontrak schema dan rollback (OBS-05)

- [x] Uji up/down pada MySQL disposable serta schema parsial/preexisting.
- [x] Tetapkan perilaku rollback SQLite dan kepemilikan kolom/tabel yang sudah ada.
- [x] Perbaiki migration/desain tanpa menghapus data operasional; jelaskan batas append-only.
- [x] Verifikasi migrasi maju, partial resume, rollback, serta kompatibilitas reader lama.

Acceptance: rollback tidak menghapus kolom legacy yang bukan milik Wave 1. Jangan memakai rollback produksi sebagai tes.

**Status poin 5: selesai, 24 November 2026.** Kontrak yang dipilih adalah rollback kode dengan schema/data expansion tetap dipertahankan. Down sengaja tidak menjalankan DDL pada kedua driver, karena ownership objek preexisting tidak tercatat dan tabel baru dapat sudah berisi audit. Ini bukan restorasi schema awal; contraction harus menjadi migration terpisah. Tidak ditambahkan ledger retroaktif atau penghapusan data. Desain lama diperbarui, termasuk batas append-only yang masih berupa konvensi writer.

Initial RED: SQLite 3 gagal/3 lulus; MySQL 3 error/2 gagal/1 lulus. Tujuh kontrak kini lulus pada SQLite dan MySQL **8.0.46**, termasuk Artisan migrate/rollback/reapply, partial failure/resume, preexisting columns/tables/data, dan reader/writer lama. **8 tes SQLite terarah**, **7 tes MySQL / 132 assertions**, serta full suite **390 lulus** (20,05 detik). Syntax **29 file PHP**, bash syntax runner, dan diff check lulus. Contract MySQL berada di folder Integration dan dihitung terpisah dari suite lokal.

Runner [test-observability-migrations.sh](../../../scripts/test-observability-migrations.sh) menggunakan MySQL tanpa jaringan eksternal/port host, data tmpfs, dan PHP dengan project read-only. Container uji dibersihkan dan pengecekan label menunjukkan tidak ada sisa; shared_mysql dan data aplikasi tidak disentuh. Detail kontrak, cara menjalankan ulang, serta perbedaan rollback history/schema ada di [schema dan rollback](../../observability-schema-rollback.md). Penutupan pemeriksaan lokal dilanjutkan pada poin 6; deployment production belum dijalankan.

## 6. Penutupan Wave 1 dan runbook rilis

- [x] Jalankan suite lengkap, syntax, compilation Blade, dan diff check.
- [x] Tulis command deploy, verifikasi, dan rollback sesuai Docker yang dipakai; bedakan rollback kode/schema.
- [x] Verifikasi MySQL, header lewat proxy, persistensi telemetry, izin storage, dan rotasi pada lingkungan yang tersedia.
- [x] Perbarui status akhir serta keterbatasan yang masih perlu verifikasi server.

Acceptance: bukti lokal dan server dipisahkan; tidak mengklaim deployment yang belum dilakukan.

**Status poin 6: selesai untuk lingkungan lokal yang tersedia, 24 November 2026.** Full suite **390 lulus** (18,34 detik), kompilasi/lint **263 Blade view**, syntax **483 file PHP**, shell syntax, dan diff check lulus. Stack sementara Nginx/PHP-FPM/MySQL memakai source public/index.php dan template Nginx asli, cache config/event/view, serta UID www-data 82. Delapan respons yang masuk kernel masing-masing memiliki satu row telemetry dan ID yang cocok; tiga security event berkorelasi pada seluruh sink. Rotasi nyata mempertahankan dua file dengan tiga record hari berjalan. Nginx-size rejection dan maintenance pra-render terbukti berada di luar kernel. Seluruh resource test dibersihkan.

[Runbook deployment/rollback](../../observability-release-runbook.md) dan [hasil verifikasi akhir](../../observability-release-verification-2026-11-24.md) memisahkan bukti lokal dari pemeriksaan production yang belum dilakukan. Compose production terdeteksi tidak valid; runbook memakai container existing, bukan recreate stack dari file tersebut. TLS/subpath/proxy luar, schema/data production, dan kebijakan log proxy tetap harus diperiksa operator. Tidak ada deployment production, restart container existing, atau migration terhadap data aplikasi yang dijalankan.

## Scope sesudah Wave 1

- **Sebagian selesai, 26 November 2026:** `operation_runs` kini mencatat satu eksekusi pada `PostalCodeImportService` dan `ValteraRegionImportService`, termasuk pemanggilan command dan unggah admin kode pos. Detail dan tes ada di [desain dan implementation plan](2026-11-26-observability-operation-runs.md).
- **Masih terbuka:** instrumentasi operasi background selain import tersebut, audit domain per modul, UI audit, pruning DB/file legacy, provider monitoring eksternal, dan monitoring worker/job. Perlu scope dan kebijakan retensi tersendiri.
- Geocoding satu job per alamat belum dicatat agar tabel tidak tumbuh tanpa agregasi dan retensi yang disepakati.

Modul evaluasi vendor tetap HOLD sesuai dokumennya.
