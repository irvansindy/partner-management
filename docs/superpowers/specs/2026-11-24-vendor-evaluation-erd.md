# ERD modul evaluasi vendor

Status: **rancangan untuk ditinjau; belum menjadi migration atau kontrak schema final**. Perencanaan implementasi dibuka kembali pada 1 Desember 2026; implementasi menunggu keputusan pada [execution gate](../plans/2026-12-01-vendor-evaluation.md). Status observability terpisah dan tidak mengubah keputusan modul ini.

Rujukan: [rancangan bisnis](2026-11-24-vendor-evaluation-design.md) dan [draft Excel](../../../artifacts/vendor-evaluation/Rancangan_Evaluasi_Vendor_Objektif_v1.xlsx).

File diagram:

- [ERD ringkas SVG](../../../artifacts/vendor-evaluation/erd-evaluasi-vendor.svg) dan [PNG](../../../artifacts/vendor-evaluation/erd-evaluasi-vendor.png).
- [ERD lengkap dalam Mermaid](../../../artifacts/vendor-evaluation/erd-evaluasi-vendor.mmd), dapat dibuka di editor Mermaid. Gambar ringkas menampilkan hubungan inti; rubric, bukti, dan histori dijabarkan pada ERD lengkap.

## Bentuk proses

Admin Purchasing membuat evaluasi → PIC unit penilai memberikan penilaian dan keputusan → Manager Purchasing memberikan penilaian dan keputusan → Direktur Purchasing memberikan penilaian dan keputusan final.

Nomor stage approval adalah 1=UNIT, 2=PCH_MANAGER, 3=PCH_DIRECTOR. Pembuatan oleh Admin merupakan langkah persiapan, bukan stage approval keempat. Setiap penugasan PIC memiliki scorecard dan maksimal satu keputusan dalam satu revisi.

Kewajiban setiap PIC memberikan penilaian sudah dikonfirmasi. Strategi ALL required PIC sebelum tahap berikutnya merupakan rancangan yang direkomendasikan dan perlu dikonfirmasi bersama aturan pergantian PIC, return, dan reject. Schema menyimpan completion_policy agar keputusan tersebut tercatat, tetapi tidak mengesahkan kebijakan quorum baru.

## ERD inti

```mermaid
erDiagram
    COMPANY_INFORMATIONS ||--o{ VE_EVALUATIONS : vendor
    VE_AREAS ||--o{ VE_EVALUATIONS : area_pembelian
    USERS ||--o{ VE_EVALUATIONS : pembuat
    VE_EVALUATIONS ||--|{ VE_REVISIONS : revisi
    VE_TEMPLATES ||--o{ VE_REVISIONS : versi_rubric
    VE_REVISIONS ||--o{ VE_STAGES : urutan_approval
    VE_STAGES ||--o{ VE_ASSIGNMENTS : penugasan_PIC
    USERS ||--o{ VE_ASSIGNMENTS : penilai
    VE_ASSIGNMENTS ||--o{ VE_SCORES : penilaian
    VE_ASSIGNMENTS ||--o| VE_DECISIONS : keputusan
```

Relasi 1:N berarti satu parent dapat memiliki banyak child. `o|` berarti nol atau satu: keputusan belum ada saat draft dan hanya satu setelah PIC memutuskan. Relasi evaluation ke revision minimal satu merupakan invariant aggregate saat membuat draft; FK biasa tidak otomatis menjamin keberadaan child tersebut. Stage/assignment/score dapat kosong ketika draft belum dilengkapi, tetapi wajib lengkap sesuai kebijakan sebelum submit.

## Nama tabel dan tanggung jawab

Alias VE_* dipakai agar diagram terbaca. Usulan nama fisik dan model:

| Alias | Tabel usulan | Model | Fungsi |
| --- | --- | --- | --- |
| VE_AREAS | vendor_evaluation_areas | VendorEvaluationArea | Area pembelian Sales, Factory, ICT, HR; berbeda dari master divisi organisasi |
| VE_TEMPLATES | vendor_evaluation_templates | VendorEvaluationTemplate | Satu row per versi template; kode/version unik; versi published dibekukan |
| VE_SECTIONS | vendor_evaluation_template_sections | VendorEvaluationTemplateSection | Kelompok scorecard per tanggung jawab dan stage, misalnya warehouse, finance, manager, direktur |
| VE_CRITERIA | vendor_evaluation_criteria | VendorEvaluationCriterion | Definisi kriteria, satuan, bobot, aturan pengukuran, syarat bukti dan N/A |
| VE_EVALUATIONS | vendor_evaluations | VendorEvaluation | Identitas evaluasi: vendor, area, periode, pembuat dan unit pemilik |
| VE_REVISIONS | vendor_evaluation_revisions | VendorEvaluationRevision | Versi dokumen evaluasi, template yang dipakai, snapshot konteks, status, hasil akhir |
| VE_STAGES | vendor_evaluation_stages | VendorEvaluationStage | Tahap UNIT → Manager → Direktur dalam satu revisi |
| VE_ASSIGNMENTS | vendor_evaluation_assignments | VendorEvaluationAssignment | PIC pada satu stage dan satu section, scope organisasi, status dan total penilaian |
| VE_SCORES | vendor_evaluation_scores | VendorEvaluationScore | Hasil tiap kriteria untuk satu penugasan PIC |
| VE_DECISIONS | vendor_evaluation_decisions | VendorEvaluationDecision | Keputusan PIC yang immutable untuk penugasannya |
| VE_EVIDENCE | vendor_evaluation_evidence | VendorEvaluationEvidence | Bukti/reference PO, penerimaan, invoice, tiket atau file dalam satu revisi |
| VE_SCORE_EVIDENCE | vendor_evaluation_score_evidence | VendorEvaluationScoreEvidence | Relasi N:M nilai dan bukti; satu bukti dapat mendukung beberapa kriteria |
| VE_HISTORY | vendor_evaluation_histories | VendorEvaluationHistory | Riwayat bisnis: submit, perpindahan tahap, return, revisi, finalisasi, penggantian penugasan |

Tabel existing yang digunakan adalah `company_informations`, `users`, `master_offices`, `master_departments`, dan `master_divisions`. Tidak dibuat master vendor atau master pengguna baru.

## Rubric dan bukti

```mermaid
erDiagram
    VE_TEMPLATES ||--o{ VE_SECTIONS : kelompok
    VE_SECTIONS ||--o{ VE_CRITERIA : parameter
    VE_SECTIONS ||--o{ VE_ASSIGNMENTS : scorecard
    VE_ASSIGNMENTS ||--o{ VE_SCORES : hasil
    VE_CRITERIA ||--o{ VE_SCORES : dinilai
    VE_REVISIONS ||--o{ VE_EVIDENCE : bukti_revisi
    VE_SCORES ||--o{ VE_SCORE_EVIDENCE : menggunakan
    VE_EVIDENCE ||--o{ VE_SCORE_EVIDENCE : mendukung
```

Template memiliki version_no dan scoring_policy; criterion memiliki measurement_rule. Keduanya berupa konfigurasi terstruktur yang tervalidasi, bukan kode PHP/SQL yang dapat dieksekusi dari form. Section Manager dan Direktur dapat memiliki kriteria berbeda; jangan menyalin skor Purchasing sebagai penilaian mereka.

Template draft boleh belum memiliki section/kriteria. Sebelum published, section serta kriteria yang diwajibkan harus lengkap; validasi status tersebut melengkapi cardinality 0:N pada ERD.

Field numerator/denominator hanya dipakai untuk KPI yang sesuai. Skala manual 1–5 maupun rancangan objektif 0–100 harus mengikuti versi rubric yang disepakati. result_status membedakan pending, scored, not_applicable, dan insufficient_evidence; nama enum ini masih usulan. Nilai numerik nullable untuk keadaan tanpa nilai yang sah. N/A membutuhkan alasan; denominator nol/tidak ada data tidak otomatis menghasilkan 0 atau 100.

Total assignment dan hasil revision dihitung backend, bukan dipercaya dari browser. final_score/final_category tetap nullable sampai aturan agregasi dan seluruh penilaian wajib terpenuhi. Bobot kontribusi Manager/Direktur, kategori akhir, dan normalisasi N/A belum disahkan; ERD tidak menetapkan angka bobot.

Evidence merupakan entitas terpisah agar satu dokumen dapat menjadi bukti beberapa kriteria tanpa menggandakan file upload. Link bukti bukan alasan menghitung transaksi yang sama berulang kali dalam satu KPI; identitas observasi/unit pengukuran tetap harus ditentukan pada kebijakan rubric. Tidak diasumsikan tersedia tabel PO/transaksi native di aplikasi ini; source_type/reference_no/metadata menjadi rujukan sampai integrasi sumber transaksi ditentukan.

## Revisi dan histori

Setiap revision menunjuk versi template yang sudah dibekukan serta menyimpan context_snapshot/scoring_policy_snapshot. Snapshot memuat konteks vendor/periode/area/organisasi yang relevan ketika evaluasi diajukan. Rename master dan versi template baru tidak mengubah penilaian terdahulu.

Status evaluasi pada daftar dibaca dari revisi aktif/terbaru; tidak ditambahkan duplikasi status pada header sebagai sumber kebenaran kedua. Identitas vendor tidak diganti untuk memakai ulang evaluasi yang sudah diajukan. Koreksi konteks dan aturan masa berlaku nilai setelah return masih perlu diputuskan sebelum implementasi.

Keputusan final tidak ditimpa. Jika kebijakan mengizinkan revisi, buat revision baru beserta stage/assignment/scorecard yang relevan, lalu simpan keputusan lama. Mana penilaian yang boleh dibawa dan mana yang wajib diulang masih keputusan terbuka; diagram tidak menganggap approval lama otomatis berlaku pada revisi baru.

Decision dan history bisnis disimpan dalam transaksi yang sama dengan perubahan stage/status. History bisnis tidak boleh bergantung hanya pada audit observability yang bersifat best-effort/fail-open. Audit teknis dapat dipakai sebagai pelengkap setelah implementasi modul diaktifkan.

## Scope organisasi dan akses

owner_office_id/owner_department_id pada evaluasi menunjuk unit pemilik Purchasing. office_id/department_id pada assignment menunjuk scope penugasan PIC; keduanya memiliki fungsi berbeda. Finance/Warehouse dapat menilai penugasan yang sah walaupun bukan unit pemilik evaluasi.

```mermaid
erDiagram
    MASTER_OFFICES ||--o{ VE_EVALUATIONS : owner_office
    MASTER_DEPARTMENTS ||--o{ VE_EVALUATIONS : owner_department
    MASTER_OFFICES ||--o{ VE_ASSIGNMENTS : reviewer_office
    MASTER_DEPARTMENTS ||--o{ VE_ASSIGNMENTS : reviewer_department
    MASTER_DIVISIONS ||--o{ MASTER_DEPARTMENTS : division
    USERS ||--o{ VE_ASSIGNMENTS : PIC
```

Warehouse T8 wajib cocok pada **department Warehouse DAN office T8**. Divisi mengikuti relasi master department dan disimpan dalam snapshot reviewer bila diperlukan. Nama unit/PIC tidak menjadi hardcode dalam kriteria atau alasan memberikan akses.

Snapshot organisasi mempertahankan jejak historis, bukan otomatis memberikan hak akses ketika PIC pindah/nonaktif. Backend memeriksa penugasan aktif, stage aktif, scope organisasi yang diizinkan, serta identitas actor pada setiap keputusan. Rincian penggantian/delegasi masih perlu ditetapkan.

## Constraint yang direkomendasikan

| Objek | Constraint |
| --- | --- |
| Template | UNIQUE(code, version_no); published tidak diedit, buat versi baru |
| Section | UNIQUE(template_id, code) |
| Criterion | UNIQUE(section_id, code) |
| Evaluation | UNIQUE(code); company_information_id wajib menunjuk company bertipe vendor |
| Revision | UNIQUE(evaluation_id, revision_no) |
| Stage | UNIQUE(revision_id, stage_order) |
| Assignment | UNIQUE(stage_id, reviewer_id, section_id) |
| Score | UNIQUE(assignment_id, criterion_id) |
| Decision | UNIQUE(assignment_id); actor harus PIC yang berhak, keputusan tersimpan satu kali |
| Score evidence | UNIQUE(score_id, evidence_id) |

Satu assignment adalah satu PIC untuk satu section. PIC yang ditugaskan pada dua section memiliki dua assignment dan harus memenuhi keduanya sesuai aturan wajib yang akhirnya disetujui. Jika nantinya dibutuhkan satu keputusan gabungan per PIC lintas section, model assignment/scorecard perlu disesuaikan sebelum migration dibuat.

FK biasa belum menjamin seluruh invariant lintas tabel. Backend atau constraint komposit yang dirancang saat implementasi harus memastikan:

- Section assignment berasal dari template revision yang sama dan sesuai stage_code.
- Criterion score benar-benar milik section assignment tersebut.
- Evidence dan score berada pada revision yang sama.
- Actor keputusan cocok dengan assignment yang boleh diproses, stage aktif, dan hasil penilaian lengkap.
- Transaksi dan row locking mencegah submit ganda/perubahan final lewat POST langsung.

Jangan memberi cascade delete yang menghapus keputusan/histori hanya karena master vendor/user/template dihapus. Rekomendasi awal memakai pembatasan penghapusan record yang sudah direferensikan serta snapshot historis; integrasinya dengan fitur hapus user/master existing harus diputuskan sebelum DDL final.

Tidak dipasang UNIQUE(vendor, area, periode) karena aturan jumlah evaluasi per kategori/periode belum ditentukan. Dasar top 10 vendor, syarat approved/riwayat transaksi, quorum, return/reject, bobot, dan dampak ke master vendor tetap mengikuti daftar keputusan terbuka pada rancangan bisnis.

## Hubungan dengan approval registrasi existing

Alur evaluasi memiliki tabel stage/assignment/decision tersendiri. `approval_templates`, `approval_processes`, dan `approval_process_steps` registrasi tidak dipakai langsung sebagai runtime evaluasi: layanan existing menandai PIC setahap lain sebagai skipped setelah satu PIC memutuskan.

Menu Setting Approval tetap dapat menjadi pintu konfigurasi yang sama dengan jenis proses berbeda, tetapi penyimpanan/routing evaluasinya harus mendukung aturan penilaian wajib. Usulan ERD ini menyimpan penugasan runtime per evaluasi. Tabel aturan penugasan otomatis/delegasi belum ditambahkan karena kebijakannya belum final; pilihannya dapat dirinci saat spesifikasi implementasi dilanjutkan.

Diagram ini hanya menghasilkan dokumentasi dan artifact visual. Tidak ada model, migration, route, seeder, atau perubahan database yang dijalankan untuk modul evaluasi vendor.

## ERD lengkap dengan atribut

Blok berikut sama dengan file Mermaid yang dapat diunduh di atas. Field bersifat usulan; nullable, enum, dan DDL final diputuskan sebelum implementasi.

```mermaid
erDiagram
    COMPANY_INFORMATIONS ||--o{ VE_EVALUATIONS : vendor
    USERS ||--o{ VE_EVALUATIONS : creates
    VE_AREAS ||--o{ VE_EVALUATIONS : classifies
    VE_EVALUATIONS ||--|{ VE_REVISIONS : versions
    VE_TEMPLATES ||--o{ VE_REVISIONS : pins_version
    VE_TEMPLATES ||--o{ VE_SECTIONS : contains
    VE_SECTIONS ||--o{ VE_CRITERIA : defines
    VE_REVISIONS ||--o{ VE_STAGES : sequences
    VE_STAGES ||--o{ VE_ASSIGNMENTS : assigns
    USERS ||--o{ VE_ASSIGNMENTS : reviews
    VE_SECTIONS ||--o{ VE_ASSIGNMENTS : provides_scorecard
    VE_ASSIGNMENTS ||--o{ VE_SCORES : assesses
    VE_CRITERIA ||--o{ VE_SCORES : measures
    VE_ASSIGNMENTS ||--o| VE_DECISIONS : decides_once
    USERS ||--o{ VE_DECISIONS : acts
    VE_REVISIONS ||--o{ VE_EVIDENCE : owns
    USERS ||--o{ VE_EVIDENCE : uploads
    VE_SCORES ||--o{ VE_SCORE_EVIDENCE : cites
    VE_EVIDENCE ||--o{ VE_SCORE_EVIDENCE : supports
    VE_REVISIONS ||--o{ VE_HISTORY : records
    USERS o|--o{ VE_HISTORY : actor
    MASTER_OFFICES ||--o{ USERS : office
    MASTER_DEPARTMENTS ||--o{ USERS : department
    MASTER_OFFICES ||--o{ MASTER_DIVISIONS : office
    MASTER_DIVISIONS ||--o{ MASTER_DEPARTMENTS : division
    MASTER_OFFICES ||--o{ VE_EVALUATIONS : owner_office
    MASTER_DEPARTMENTS ||--o{ VE_EVALUATIONS : owner_department
    MASTER_OFFICES ||--o{ VE_ASSIGNMENTS : reviewer_office
    MASTER_DEPARTMENTS ||--o{ VE_ASSIGNMENTS : reviewer_department

    COMPANY_INFORMATIONS {
        bigint id PK
        string type
        string name
        string status
    }
    USERS {
        bigint id PK
        string name
        bigint office_id FK
        bigint department_id FK
    }
    MASTER_OFFICES {
        bigint id PK
        string name
    }
    MASTER_DIVISIONS {
        bigint id PK
        bigint office_id FK
        string name
    }
    MASTER_DEPARTMENTS {
        bigint id PK
        bigint division_id FK
        string name
    }
    VE_AREAS {
        bigint id PK
        string code UK
        string name
        boolean is_active
    }
    VE_TEMPLATES {
        bigint id PK
        string code
        int version_no
        string name
        string procurement_kind
        string status
        json scoring_policy
        datetime published_at
    }
    VE_SECTIONS {
        bigint id PK
        bigint template_id FK
        string code
        string stage_code
        string title
        decimal weight
        int sort_order
    }
    VE_CRITERIA {
        bigint id PK
        bigint section_id FK
        string code
        string title
        string unit
        decimal weight
        json measurement_rule
        boolean evidence_required
        boolean na_allowed
    }
    VE_EVALUATIONS {
        bigint id PK
        string code UK
        bigint company_information_id FK
        bigint area_id FK
        bigint created_by FK
        bigint owner_office_id FK
        bigint owner_department_id FK
        date period_start
        date period_end
        datetime created_at
    }
    VE_REVISIONS {
        bigint id PK
        bigint evaluation_id FK
        bigint template_id FK
        int revision_no
        string status
        json context_snapshot
        json scoring_policy_snapshot
        decimal final_score
        string final_category
        datetime submitted_at
        datetime finalized_at
    }
    VE_STAGES {
        bigint id PK
        bigint revision_id FK
        int stage_order
        string stage_code
        string completion_policy
        string status
        datetime opened_at
        datetime closed_at
    }
    VE_ASSIGNMENTS {
        bigint id PK
        bigint stage_id FK
        bigint reviewer_id FK
        bigint section_id FK
        bigint office_id FK
        bigint department_id FK
        json reviewer_snapshot
        boolean is_required
        string status
        decimal total_score
        datetime submitted_at
    }
    VE_SCORES {
        bigint id PK
        bigint assignment_id FK
        bigint criterion_id FK
        string result_status
        decimal numerator
        decimal denominator
        decimal score_value
        text na_reason
        text explanation
    }
    VE_DECISIONS {
        bigint id PK
        bigint assignment_id FK,UK
        bigint actor_id FK
        string action
        text notes
        datetime decided_at
    }
    VE_EVIDENCE {
        bigint id PK
        bigint revision_id FK
        bigint uploaded_by FK
        string source_type
        string reference_no
        datetime occurred_at
        string storage_disk
        string storage_path
        string sha256
        json metadata
    }
    VE_SCORE_EVIDENCE {
        bigint id PK
        bigint score_id FK
        bigint evidence_id FK
    }
    VE_HISTORY {
        bigint id PK
        bigint revision_id FK
        bigint actor_id FK
        string actor_type
        string event_type
        string from_status
        string to_status
        json event_data
        datetime occurred_at
    }
```
