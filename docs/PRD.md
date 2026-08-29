# Product Requirements Document (PRD)
# CBT-App API (CBT - Computer Based Testing Application)

| Field | Detail |
|-------|--------|
| **Product Name** | CBT-App API (cbt-app-api) |
| **Repository** | `https://github.com/teguhpermadi/cbt-app-api` (fork dari `Grazulex/laravel-api-kit`) |
| **Type** | Backend API (Headless REST API, tanpa frontend) |
| **Basis Teknologi** | Laravel 12.x, PHP 8.3+ |
| **Document Version** | 1.0 |
| **Tanggal** | 2026-08-29 |
| **Status** | Pembangunan aktif (`main`) |

---

## 1. Ringkasan Produk (Executive Summary)

**CBT-App API** adalah sistem backend (REST API) untuk mendukung pelaksanaan **Ujian Berbasis Komputer (Computer Based Testing/CBT)** di lingkungan sekolah. Sistem ini dikembangkan dengan menambahkan berbagai modul bisnis di atas fondasi *Laravel API Kit* (starter kit API-only yang mengikuti praktik terbaik ekosistem REST API 2024–2025).

Sistem menangani seluruh siklus ujian digital: manajemen data akademik (tahun ajaran, mata pelajaran, kelas, guru, siswa), pengelolaan bank soal dengan berbagai tipe soal, pembuatan dan publikasi ujian, pelaksanaan ujian oleh siswa secara *real-time*, koreksi jawaban (otomatis untuk soal objektif, manual maupun berbasis **AI** untuk soal esai), penyajian hasil, rekapitulasi nilai, serta modul tambahan berupa **Learning Paths (Materi Belajar)** dan **Gamification**.

Aplikasi bersifat **API-only** — tidak membundel tampilan (frontend) sehingga dapat dikonsumsi oleh aplikasi mobile, SPA, atau microservice. Dokumentasi API dibuat otomatis menggunakan **Scramble (Swagger UI)**.

### 1.1 Tujuan Produk
1. Menyediakan platform digital untuk menyelenggarakan ujian sekolah secara terpusat dan terkelola.
2. Mengotomasi koreksi soal objektif secara akurat dan mendukung koreksi soal esai (manual & AI).
3. Mendukung deteksi pelanggaran/tindakan mencurigakan selama ujian berlangsung.
4. Menyediakan data analitik (skor langsung/live score, analisis butir soal/item analysis, peringkat/leaderboard).
5. Memungkinkan import/export soal dan impor peserta (guru/siswa) secara masal (Excel & Word).

### 1.2 Pengguna Target
| Peran | Deskripsi |
|-------|-----------|
| **Admin** | Pengelola platform, mengelola data akademik, bank soal, ujian, backup, dan aktivitas. |
| **Teacher (Guru)** | Membuat soal & ujian, melakukan koreksi, memantau ujian, melihat hasil, membuat materi belajar. |
| **Student (Siswa)** | Mengerjakan ujian yang ditugaskan, melihat hasil, mengakses materi belajar & gamification. |

### 1.3 Nilai Bisnis
- **Efisiensi**: Otomasi koreksi & rekapitulasi menggantikan proses koreksi manual.
- **Integritas**: Beragam tipe soal, mekanisme token, kontrol waktu, dan deteksi pelanggaran menjaga kejujuran ujian.
- **Skalabilitas**: Arsitektur API versioned, queue (antrean) untuk tugas berat (koreksi AI), WebSocket (Reverb) untuk pembaruan real-time.

---

## 2. Teknologi & Arsitektur

### 2.1 Stack Teknologi
| Komponen | Teknologi |
|----------|-----------|
| Bahasa | PHP 8.3+ |
| Framework | Laravel 12.x |
| Autentikasi | Laravel Sanctum (token-based untuk mobile/SPA) |
| API Documentation | Dedoc Scramble (OpenAPI 3.1, di `/docs/api`) |
| Testing | Pest PHP + Laravel HTTP testing |
| Kualitas Kode | PHPStan (max level), Rector, Pint |
| Query & DTO | Spatie Laravel Query Builder, Spatie Laravel Data |
| Media | Spatie Laravel Media Library |
| Activity Log | Spatie Laravel Activitylog |
| Tags | Spatie Laravel Tags |
| Import/Export | Maatwebsite Excel, PHPOffice PHPWord |
| AI / LLM | Prism PHP (`prism-php/prism`) — penyedia Gemini, OpenRouter, LM Studio, Ollama |
| Realtime | Laravel Reverb (WebSocket) |
| Queue / Cache | Redis (predis), Queue Monitor (`romanzipp/laravel-queue-monitor`) |
| Versi API | `grazulex/laravel-apiroute` (URI-based versioning) |

### 2.2 Struktur Proyek (Ringkas)
```
app/
├── Enums/            # Enumerasi domain (tipe user, tipe soal, tipe ujian, dll.)
├── Events/           # Event realtime (LiveScoreUpdated, TimerSynchronized, dll.)
├── Http/
│   ├── Controllers/Api/
│   │   ├── V1/       # Controller admin/guru (V1)
│   │   └── V1/Student/  # Controller khusus siswa (Exam, ExamResult, Dashboard)
│   ├── Requests/     # Form Requests per versi
│   └── Resources/    # API Resources (transformasi respon)
├── Jobs/             # Queue jobs (koreksi AI per provider, generate soal, dll.)
├── Models/           # Model Eloquent
├── Notifications/    # Notifikasi (mis. AI correction selesai)
└── Services/         # Service layer (scoring, export, math engine, AI, dll.)
routes/
├── api.php           # Loader route versi
└── api/v1.php        # Seluruh route API versi 1
docs/                 # Dokumentasi fitur (termasuk file PRD ini)
```

### 2.3 Versioning & Auth
- Semua endpoint terautentikasi menggunakan middleware `auth:sanctum`.
- Public rate limiter (`throttle:10,1`) untuk login/register (proteksi brute-force).
- Authenticated rate limiter (`throttle:authenticated`, default 120/min).
- Rate limiter khusus `exam-submit` untuk submit jawaban/violation/finish.
- Format respons terstandarisasi:
  - Sukses: `{ "success": true, "message": "...", "data": {...} }`
  - Error: `{ "success": false, "message": "...", "errors": {...} }`
---

## 3. Peran & Manajemen Pengguna (Authentication & Authorization)

Sistem menggunakan tiga tipe pengguna (`UserTypeEnum`):

| Tipe | Nilai Enum | Keterangan |
|------|-----------|------------|
| Admin | `admin` | Administrator platform |
| Teacher | `teacher` | Guru |
| Student | `student` | Siswa |

**Model `User`:**
- Memakai ULID sebagai primary key.
- Mendukung `SoftDeletes` (penghapusan lunak).
- Mengimplementasikan `MustVerifyEmail` (wajib verifikasi email).
- Menggunakan Sanctum personal access tokens.
- Menyimpan `avatar`, `username`, `user_type`.

### 3.1 Alur Autentikasi
1. **Registrasi** — `POST /api/v1/register` (public, rate limit 10/min). Membuat user & token, mengirim email verifikasi.
2. **Login** — `POST /api/v1/login` (public). Mengembalikan token Bearer.
3. **Verifikasi Email** — `POST /api/v1/email/verify/{id}/{hash}` (signed URL) & `POST /api/v1/email/resend`.
4. **Logout** — `POST /api/v1/logout` (revoke token aktif).
5. **Profil** — `GET /api/v1/me`.
6. **Reset Password** — `POST /api/v1/forgot-password` & `POST /api/v1/reset-password`. Setelah reset, seluruh token user dicabut.

### 3.2 Manajemen Guru (TeacherController)
- CRUD lengkap (`/api/v1/teachers`).
- `POST /teachers/import` — impor masal via Excel.
- `GET /teachers/export/template` — unduh template impor.
- Soft delete, restore, force-delete, bulk-delete, bulk-update.

### 3.3 Manajemen Siswa (StudentController)
- CRUD lengkap (`/api/v1/students`).
- `POST /students/import` & `GET /students/export/template`.
- `GET /students/available` — daftar siswa yang tersedia (untuk penugasan kelas).
- Soft delete, restore, force-delete, bulk-delete, bulk-update.

---

## 4. Modul Manajemen Akademik (Academic Management)

Modul ini mengelola struktur organisasi sekolah: **Tahun Ajaran, Mata Pelajaran, dan Kelas/Rombel**.

### 4.1 Tahun Ajaran (AcademicYearController)
- CRUD lengkap (`/api/v1/academic-years`).
- Soft delete, restore, force-delete, bulk-delete, bulk-update.
- Tahun ajaran merepresentasikan periode (mis. 2025/2026) yang dipakai sebagai konteks data.

### 4.2 Mata Pelajaran (SubjectController)
- CRUD lengkap (`/api/v1/subjects`).
- `GET /subjects/mine` — daftar mata pelajaran milik pengguna (guru).
- Soft delete, restore, force-delete, bulk-delete, bulk-update.
- Relasi: `Subject` dimiliki oleh `User` (guru) dan terkait dengan `Classroom`.

### 4.3 Kelas / Rombongan Belajar (ClassroomController)
- CRUD lengkap (`/api/v1/classrooms`).
- `GET /classrooms/mine` — kelas milik pengguna.
- `POST /classrooms/{classroom}/sync` — sinkronisasi anggota siswa (sync student list).
- Soft delete, restore, force-delete, bulk-delete, bulk-update.
- Relasi many-to-many `User ↔ Classroom` melalui `classroom_users` (dengan pivot `academic_year_id`).
- Relasi satu-ke-banyak `Classroom → Subject` dan `Classroom → Exam`.
---

## 5. Modul Manajemen Soal (Question Management)

Modul paling kaya, mencakup bank soal, tipe-tipe soal, import/export, generator soal matematika, saran/sugesti soal, kurikulum, dan alur review.

### 5.1 Tipe Soal (QuestionTypeEnum)
Sistem mendukung tipe soal berikut:

| Tipe | Keterangan |
|------|-----------|
| `multiple_choice` | Pilihan ganda (satu jawaban benar) |
| `multiple_selection` | Pilihan ganda (beberapa jawaban benar) |
| `true_false` | Benar/Salah (mendukung alasan opsional) |
| `short_answer` | Isian singkat |
| `essay` | Esai (jawaban panjang) |
| `math_input` | Input matematika |
| `matching` | Menjodohkan |
| `sequence` | Menyusun urutan |
| `arrange_words` | Menyusun kata (word cloud) |
| `categorization` | Mengelompokkan ke kategori |
| `arabic_response` | Jawaban bahasa Arab |
| `javanese_response` | Jawaban bahasa Jawa |
| `survey` | Pertanyaan survei |

### 5.2 Soal (QuestionController)
- CRUD lengkap (`/api/v1/questions`).
- **Import Word**: `POST /questions/import-word` — impor soal dari dokumen Word (`.docx`) via `WordToDatabaseParserService`.
- `GET /questions/import-template` — unduh template impor.
- **Media**: upload, replace, delete media soal (`POST/DELETE /questions/{question}/media...`).
- **Tingkat kesulitan** (`QuestionDifficultyLevelEnum`): easy/medium/hard.
- **Skor** (`QuestionScoreEnum`): 1–5 poin.
- **Waktu** (`QuestionTimeEnum`): pengaturan timer per soal.
- **Metadata Matematika** (`math metadata`) untuk soal yang berasal dari generator.
- Soft delete, restore, force-delete, bulk-delete, bulk-update.
- Relasi: `Question` memiliki banyak `Option`, `tags` (Spatie), `reading_material`, dan `bank`.

### 5.3 Opsi Jawaban (OptionController)
- CRUD lengkap (`/api/v1/options`).
- Mendukung media (gambar) pada opsi.
- Digunakan untuk pilihan ganda, multiple selection, true/false, dll.

### 5.4 Materi Bacaan (ReadingMaterialController)
- CRUD lengkap (`/api/v1/reading-materials`).
- Memback-end soal berbasis wacana/teks bacaan.
- Terkait dengan `question_bank` dan disnapshot ke `ExamReadingMaterial` saat ujian dibuat.
- Mendukung media (gambar/audio).

### 5.5 Bank Soal (QuestionBankController)
- CRUD lengkap (`/api/v1/question-banks`).
- `GET /question-banks/mine` — bank milik pengguna.
- `GET /question-banks/public` — bank publik.
- `GET /question-banks/{id}/export` & `POST /question-banks/{id}/import` — ekspor/impor bank.
- `GET /question-banks/{id}/suggestions` — daftar saran perubahan untuk bank.
- **Backup asset**: `GET /question-banks/assets/backup` (unduh ZIP semua file `storage/app/public`) & `POST /question-banks/assets/restore`.
- Soft delete, restore, force-delete.
- Properti `is_public` menandakan bank dapat dibagikan/digunakan lintas pengguna.
### 5.6 Tag (TagController & Spatie Tags)
- `GET /tags` — daftar tag untuk kategorisasi soal.
- Soal & materi dapat diberi tag.

### 5.7 Saran Perubahan Soal (QuestionSuggestionController)
Fitur kolaboratif: pengguna bisa mengusulkan perbaikan soal, pemilik soal menyetujui/menolak.

| Endpoint | Deskripsi |
|----------|-----------|
| `GET /question-suggestions` | Daftar semua saran (guru/admin) |
| `GET /question-suggestions/mine` | Saran milik user |
| `POST /question-suggestions` | Buat saran baru |
| `PUT /question-suggestions/{id}` | Update (owner, pending saja) |
| `DELETE /question-suggestions/{id}` | Hapus |
| `POST /question-suggestions/{id}/approve` | Setujui & terapkan perubahan |
| `POST /question-suggestions/{id}/reject` | Tolak saran |

**State**: `pending`, `approved`, `rejected`.
**Struktur data** saran memuat field soal (content, type, difficulty, timer, score, hint, dst.) dan perubahan opsi (`options.create/update/delete`). Saat di-**approve**, perubahan diterapkan ke soal (hapus->buat->update opsi, lalu update field soal).

### 5.8 Reviewer Bank Soal (QuestionBankReviewerController)
- `GET /question-bank-reviewers/mine` & `/public`.
- `POST /question-bank-reviewers/{id}/approve` & `/reject`.
- State: `pending`, `approved`, `rejected`.
- Digunakan untuk alur review kualitas soal dalam bank soal sebelum dipakai ujian.

### 5.9 Kurikulum (CurriculumController)
- CRUD lengkap (`/api/v1/curricula`).
- `GET /curricula/phases`, `/levels`, `/grades` — referensi metadata Kurikulum Merdeka (fase/tingkat/kelas).
- `GET /curricula/{id}/subjects` — daftar mata pelajaran.
- `GET /curricula/{id}/subjects/{subjectCode}/outcomes` — capaian pembelajaran (CP).
- `GET /curricula/{id}/subjects/{subjectCode}/objectives` — tujuan pembelajaran (TP).
- Digunakan untuk menyelaraskan soal dengan kurikulum (memetakan CP/TP).
- Model pendukung: `Taxonomy` (taksonomi/KD), `Curriculum`.

### 5.10 Generator Soal Matematika (MathQuestionController)
Integrasi dengan **Math Engine** (service matematika, `/math-generate`):
- `POST /math-generate/preview` — generate pratinjau soal tanpa simpan DB.
- `POST /math-generate/batch-preview` — generate banyak soal dari beberapa domain sekaligus (deterministik via seed).
- `POST /math-generate/save` — simpan soal hasil generator ke DB (ke bank soal/pilihan).
- `GET /math-generate/levels` & `/domains` — metadata level & domain soal.
- Berbasis `MathEngineService` & `MathQuestionTransformer`; mendukung parameter `count`, `seed` (deterministik), `score`, `timer`, `hint`, `tags`.
- Publisher: job `GenerateQuestionJob`, `GenerateQuestionTagsJob`.

### 5.11 Draf Soal (QuestionDraft)
- Model `QuestionDraft`, workflow approvia via `ApproveQuestionDraftJob` & `RejectQuestionDraftJob`.
- Mendukung proses penyusunan soal bertahap sebelum disetujui menjadi soal resmi.

---
## 6. Modul Manajemen Ujian (Exam Management)

Modul inti untuk menyusun, mendistribusikan, dan mengelola pelaksanaan ujian.

### 6.1 Tipe Ujian (ExamTypeEnum)
| Tipe | Label |
|------|-------|
| `daily` | Ulangan Harian |
| `midterm` | Ulangan Tengah Semester (UTS) |
| `final` | Ulangan Akhir Semester (UAS) |
| `tryout` | Tryout |

### 6.2 Pengaturan Waktu (ExamTimerTypeEnum)
- Mendukung mode timer: per-ujian, per-soal, atau kombinasi.
- `ExamSession` memiliki `extra_time` untuk penambahan waktu.

### 6.3 Ujian (ExamController)
- CRUD lengkap (`/api/v1/exams`).
- Saat **membuat ujian** (`store`):
  - Menghasilkan token akses 6 digit acak jika tidak disediakan.
  - Menetapkan kelas sasaran (sync `classroom_ids`).
  - **Snapshot soal & materi bacaan** dari bank soal ke `ExamQuestion` & `ExamReadingMaterial` (penyimpanan salinan mandiri agar soal tidak berubah saat bank diubah).
- `GET /exams/{id}/live-score` — skor langsung realtime.
- `POST /exams/{id}/reset` — reset ujian.
- `POST /exams/{id}/add-time` — tambah waktu.
- `POST /exams/{id}/force-finish` — paksa selesai (menghentikan sesi aktif).
- `POST /exams/{id}/reopen` — buka kembali ujian.
- `POST /exams/{id}/regenerate-token` — buat ulang token.
- `GET /exams/{id}/export-results` — unduh hasil (Excel) via `ExamResultExportService`.
- Pengaturan integritas: `is_paste_allowed` (izin menempel/paste), `is_open_other_apps_allowed` (izin membuka aplikasi lain).
- Soft delete, restore, force-delete, bulk-delete, bulk-update.

### 6.4 Soal Ujian (ExamQuestionController)
- CRUD lengkap (`/api/v1/exam-questions`), bulk-delete, bulk-update.
- `ExamQuestion` adalah snapshot soal yang diambil saat ujian dibuat (berisi salinan content, options, key_answer, score_value, question_type, media_path, hint).

### 6.5 Sesi Ujian (ExamSession)
- Dibuat saat siswa mulai ujian (Section 7 menghasilkan `ExamSession`).
- Mencatat `attempt_number`, `start_time`, `is_finished`, `total_max_score`, `total_score`, `extra_time`.
- Setiap sesi menghasilkan `ExamResult` & `ExamResultDetail` (jawaban per soal) dan riwayat jawaban (`ExamResultDetailAnswerHistory`).

### 6.6 Hasil Ujian
- `ExamResult`: ringkasan hasil per sesi siswa — total skor, status lulus/gagal (`is_passed`).
- `ExamResultDetail`: detail jawaban siswa per soal — student_answer, is_correct, score_earned, answered_at, metadata (alasan pada True/False).
- `ExamResultDetailAnswerHistory`: riwayat versi jawaban (untuk audit & koreksi).

### 6.7 Pengaturan Hasil
- `is_show_result`: kontrol apakah siswa dapat melihat detail hasil.
- `is_token_visible`: kontrol apakah token harus dimasukkan siswa.

---

## 7. Modul Pelaksanaan Ujian Siswa (Student Exam Module)

Area khusus siswa: daftar ujian, mengerjakan, menyimpan jawaban, melaporkan pelanggaran, menyelesaikan, dan melihat hasil.

### 7.1 Student ExamController
- `GET /students/exams` — daftar ujian yang tersedia untuk siswa (filter: published + terkait kelas siswa `forStudent()`). Menampilkan `attempts_count`, `latest_session`, `best_result`.
- `GET /students/exams/history` — riwayat ujian telah dikerjakan siswa.
- `GET /students/exams/{exam}` — detail ujian (validasi published, hak akses).
- `POST /students/exams/{exam}/start` — mulai ujian (pembuatan/resume sesssi).
- `GET /students/exams/{exam}/take` — ambil/kerjakan ujian (mengembalikan soal & sesi).
- `POST /students/exams/{exam}/answer` — simpan jawaban (rate limit `exam-submit`). Mendukung jawaban True/False dengan alasan opsional:
  ```json
  { "question_id": "detail_id", "answer": { "option_key": "T", "reason": "..." } }
  ```
- `POST /students/exams/{exam}/violation` — laporkan pelanggaran selama ujian.
- `POST /students/exams/{exam}/finish` — selesaikan ujian (rate limit `exam-submit`).

### 7.2 Alur Detail Saat Mulai Ujian (`start`)
1. Validasi ujian published & akses.
2. Validasi jendela waktu (`start_time`/`end_time`).
3. Validasi token bila `is_token_visible`.
4. Jika ada sesi aktif yang belum selesai → **resume** sesi tersebut.
5. Validasi batas percobaan (`max_attempts`).
6. Membuat `ExamSession` baru + snapshot soal ke `ExamResultDetail`.
7. (Jika `ExamQuestion` kosong namun ujian punya bank soal, snapshot dibuat saat itu juga.)

### 7.3 Student ExamResultController
- `GET /students/exam-results` — daftar hasil ujian siswa.
- `GET /students/exam-results/leaderboard` — peringkat (leaderboard).

### 7.4 Student DashboardController
- `GET /students/dashboard` — ringkasan dashboard siswa (ujian aktif, riwayat, statistik).

---
## 8. Modul Koreksi & Penilaian (Correction / Grading)

Modul ini menangani koreksi jawaban baik otomatis (objektif), manual, maupun berbasis AI untuk esai.

### 8.1 ExamCorrectionController
Berbagai endpoint di bawah prefix `/exams` (admin/guru):

| Endpoint | Deskripsi |
|----------|-----------|
| `GET /exams/{exam}/sessions` | Daftar sesi & status koreksi, statistik lulus/gagal/belum-dinilai |
| `GET /exams/{exam}/sessions/{session}/correction` | Detail koreksi per sesi |
| `GET /exams/{exam}/questions/{qid}/correction` | Koreksi per soal |
| `GET /exams/{exam}/item-analysis` | Analisis butir soal (item analysis) |
| `POST /exams/{exam}/bulk-correction` | Koreksi massal (update jawaban & skor) |
| `POST /exams/{exam}/recalculate-all` | Hitung ulang seluruh skor |
| `POST /exams/{exam}/ai-correct` | Picu koreksi AI untuk esai |
| `POST /exams/{exam}/reset-objective-correction` | Reset koreksi objektif |
| `GET /exams/{exam}/correction-progress` | Progress koreksi AI (untuk polling) |
| `PUT .../sessions/{s}/details/{d}/answer` | Update jawaban siswa (admin/guru) |
| `GET .../sessions/{s}/details/{d}/history` | Riwayat jawaban |
| `POST .../details/{d}/restore` & `.../{versionId}` | Pulihkan jawaban / versi tertentu |
| `POST .../sessions/{s}/reopen` & `.../reopen-by-detail` | Buka kembali sesi/detail untuk koreksi ulang |
| `POST .../sessions/{s}/recalculate` | Hitung ulang per sesi |
| `POST .../sessions/{s}/finish-correction` | Finalisasi koreksi |
| `DELETE /exams/{exam}/sessions/{session}` | Hapus sesi |

### 8.2 Koreksi Objektif
- Soal objektif (pilihan ganda, multiple selection, true/false, short answer, dll.) dikoreksi otomatis menggunakan `ExamScoringService`.
- `CalculateExamScoreJob` menghitung skor secara asinkron.

### 8.3 Koreksi AI (AI Correction)
- Mendukung penyedia AI: **Gemini**, **OpenRouter**, **LM Studio**, **Ollama** (via Prism PHP).
- Job koreksi per penyedia: `CorrectExamQuestionJob`, `CorrectExamQuestionOpenRouterJob`, `CorrectExamQuestionLMStudioJob`, `CorrectExamQuestionOllamaJob`, `RecalculateSpecificQuestionScoreJob`.
- `AiCorrectionStat` mencatat statistik kinerja (rata-rata waktu) untuk estimasi sisa waktu.
- Event & notifikasi: `AiCorrectionFinished`, `AiScoreUpdated`, `AiCorrectionFinishedNotification`.
- **Progress tracking**: `GET /exams/{exam}/correction-progress` mengembalikan `progress_percentage`, `estimated_remaining_seconds`, status `processing/completed/failed`, serta progress per soal. Frontend melakukan polling hingga selesai.

### 8.4 Update Jawaban oleh Guru/Admin
- `PUT /exams/{exam}/sessions/{s}/details/{d}/answer` hanya untuk `user_type !== STUDENT`. Siswa ditolak (403).
- Metode ini hanya meng-update jawaban, tidak menghitung ulang skor — perlu panggil `recalculate` atau `bulk-correction`.

---

## 9. Modul Learning Paths (Materi Belajar / Gamified Learning)

Modul tambahan untuk menyusun materi ajar berjenjang yang terintegrasi dengan gamifikasi.

### 9.1 Struktur Hirarki
- **Learning Path** → **Learning Unit** → **Learning Lesson** (diurutkan via properti `order`).
- Learning Path terkait `subject` & `classroom`, memiliki `is_published`.
- Learning Unit & Lesson memiliki `is_published`.

### 9.2 LearningPathController
- CRUD (`/api/v1/learning-paths`), bulk-delete, restore, force-delete, trashed.
- `POST /learning-paths/reorder` — urutkan jalur belajar.

### 9.3 LearningUnitController
- CRUD (`/api/v1/learning-units`), bulk-delete, reorder.

### 9.4 LearningLessonController
- CRUD (`/api/v1/learning-lessons`), bulk-delete, reorder.
- Tipe konten (`LearningContentTypeEnum`): teks, video, audio, kuis survei, dll.
- **Media**: upload, replace, delete (`POST/DELETE /learning-lessons/{id}/media...`).

### 9.5 Progress Belajar & Gamifikasi (GamificationService)
- `UserLearningProgress` — melacak progres siswa per unit/lesson.
- **Badge** & `UserBadge` — penghargaan yang diperoleh siswa.
- `UserGamificationStats` — statistik poin/level siswa.
- `GamificationSetting` — konfigurasi aturan gamifikasi.

---
---

## 10. Modul Monitoring, Admin & Utilitas

### 10.1 Dashboard (DashboardController)
- `GET /dashboard` — ringkasan untuk admin/guru: jumlah siswa, jumlah kelas, jumlah ujian berlangsung (`ongoing_exams`), dan aktivitas terbaru (activity log).

### 10.2 Activity Log (ActivityLogController)
- `GET /activity-logs` — daftar aktivitas.
- `GET /activity-logs/mine` — aktivitas milik user.
- Berbasis Spatie Activitylog; mencatat operasi pada user, soal, ujian, dll.

### 10.3 Queue Monitor (QueueMonitorController)
- `GET /queue-monitor` & `/{id}` — pantau antrean job.
- `POST /queue-monitor/{id}/retry` — coba ulang job gagal.
- `POST /queue-monitor/{id}/cancel` — batalkan job.
- `POST /queue-monitor/purge` — bersihkan antrean.
- `DELETE /queue-monitor/{id}` — hapus job.
- Berbasis `romanzipp/laravel-queue-monitor`.

### 10.4 Backup & Restore (BackupController & Admin)
- `POST /admin/backup/exam-answers/restore` — restorasi jawaban ujian.
- Di `routes`, prefix `admin` khusus untuk operasi backup.

### 10.5 Realtime (Laravel Reverb / WebSocket)
- Event: `LiveScoreUpdated`, `TimerSynchronized`, `ExamForceFinished`, `AiCorrectionFinished`, `AiScoreUpdated`.
- Memungkinkan pembaruan skor langsung & sinkronisasi timer antar peserta ujian secara real-time.

---

## 11. Alur Kerja Utama (End-to-End Workflows)

### 11.1 Workflow Pembuatan & Pelaksanaan Ujian

```
[Admin/Guru]  [Academic Mgmt]         [Bank Soal]          [Ujian]            [Siswa]              [Koreksi]
   |                 |                      |                   |                  |                     |
   ├─ Setup tahun ajaran, mapel, kelas, teacher, siswa ──►  (data master siap)
   │
   ├─ Susun bank soal (impor Word/Excel, generator matematika, tag, kurikulum)
   │        │
   │        └─► Buat Ujian: set tipe, timer, token, klasifikasi (kelas), bank soal
   │                 │
   │                 └─ SNAPSHOT soal & materi → ExamQuestion / ExamReadingMaterial
   │                 │
   │                 └─ Terbitkan (is_published = true), atur is_show_result
   │
   │                                                    │
   │                Siswa melihat daftar ujian (filter kelas siswa)
   │                                                    │
   │                Siswa mulai ujian (token + jendela waktu + max_attempts)
   │                                                    │
   │                Resume sesi / buat ExamSession + ExamResultDetail baru
   │                                                    │
   │                Siswa mengerjakan & menyimpan jawaban (per soal, realtime)
   │                (deteksi pelanggaran; timer sinkron via Reverb)
   │                                                    │
   │                Siswa selesai (finish) / force-finish oleh guru
   │                                                    │
   └─ Koridor: koreksi objektif otomatis + koreksi esai (manual / AI)
      → hitung skor, item analysis, live score, export hasil, leaderboard
```

### 11.2 Workflow Kolaborasi Soal
```
1. User membuat saran perubahan soal (QuestionSuggestion, state = PENDING)
2. Pemilik soal meninjau:
   - Approve → terapkan perubahan (content + opsi create/update/delete), state = APPROVED
   - Reject → tanpa perubahan, state = REJECTED
```

### 11.3 Workflow Koreksi AI
```
1. Guru memicu POST /exams/{exam}/ai-correct (pilih provider: gemini/openrouter/lmstudio/ollama)
2. Sistem mengirim batch job ke queue (per soal / per sesi)
3. Job memanggil LLM via Prism, menyimpan skor & metadata ke ExamQuestionCorrection
4. Frontend polling GET /exams/{exam}/correction-progress tiap ±3 dtk
   → tampil progress %, estimasi sisa waktu, status (processing/completed/failed)
5. Saat selesai → event AiCorrectionFinished + notifikasi ke guru
6. Opsional: recalculate-all / bulk-correction untuk finalisasi
```

### 11.4 Workflow Import Soal & Peserta
```
- Guru:  GET template → isi Excel/Word → POST /questions/import-word atau
         POST /question-banks/{id}/import → soal terparsing & tersimpan.
- Admin: POST /teachers/import & POST /students/import (Excel)
```

---
## 12. Daftar Endpoint Utama (Ringkasan /api/v1)

| Grup | Metode & Path |
|------|----------------|
| Auth | `POST register`, `login`, `logout`, `forgot-password`, `reset-password`; `GET me`; `POST email/verify`, `email/resend` |
| Teachers | `apiResource teachers` + `import`, `export/template`, `trashed`, `{id}/restore`, `bulk-delete`, `bulk-update` |
| Students | `apiResource students` + `students/import`, `export/template`, `available`, `trashed`, `bulk-*` |
| Student Exams | `GET students/exams`, `.../history`, `.../{exam}`, `POST .../start`, `GET .../take`, `POST .../answer`, `.../violation`, `.../finish` |
| Student Results | `GET students/exam-results`, `.../leaderboard`, `GET students/dashboard` |
| Subjects | `apiResource subjects` + `subjects/mine`, `trashed`, `bulk-*` |
| Academic Years | `apiResource academic-years` + `trashed`, `bulk-*` |
| Classrooms | `apiResource classrooms` + `classrooms/mine`, `{id}/sync`, `bulk-*` |
| Questions | `apiResource questions` + `import-word`, `import-template`, `trashed`, `{id}/media`, `bulk-*` |
| Options | `apiResource options` + `{id}/media` |
| Reading Materials | `apiResource reading-materials` + `{id}/media`, `bulk-delete` |
| Question Banks | `apiResource question-banks` + `mine`, `public`, `export/import`, `suggestions`, `assets/backup|restore` |
| Question Suggestions | `apiResource question-suggestions` + `mine`, `{id}/approve|reject` |
| Question Bank Reviewers | `apiResource question-bank-reviewers` + `mine`, `public`, `{id}/approve|reject` |
| Tags | `GET tags` |
| Math Generator | `POST math-generate/preview|batch-preview|save`; `GET math-generate/levels|domains` |
| Curricula | `apiResource curricula` + `phases`, `levels`, `grades`, `{id}/subjects`, `.../outcomes`, `.../objectives` |
| Exams | `apiResource exams` + `trashed`, `{id}/live-score`, `reset`, `add-time`, `force-finish`, `reopen`, `regenerate-token`, `export-results`, `bulk-*` |
| Exam Correction | banyak endpoint di bawah `exams` (lihat Bagian 8.1) |
| Exam Questions | `apiResource exam-questions` + `bulk-*` |
| Learning | `apiResource learning-paths|units|lessons` + `reorder`, `bulk-delete`, media lesson |
| Monitoring | `GET activity-logs|mine`; `GET dashboard`; `queue-monitor` CRUD + retry/cancel/purge |
| Admin | `POST admin/backup/exam-answers/restore` |

---

## 13. Persyaratan Non-Fungsional (NFR)

| Aspek | Persyaratan |
|-------|-------------|
| Keamanan | Autentikasi Sanctum token; rate limiting (brute-force protection); verifikasi email; signed URL; sanitasi/validasi input via Form Requests. |
| Kualitas Kode | PHPStan level maksimum, Pint (format), Rector; uji otomatis dengan Pest (`composer test` = lint + types + unit). |
| Kinerja | Tugas berat (koreksi AI, scoring, generate soal) diproses via queue (Redis/queue monitor); rekap hasil via export service. |
| Skalabilitas | Arsitektur API-versioned (`/api/v1`), layered (Controllers → Services → Models), stateless. |
| Realtime | Laravel Reverb untuk event skor langsung, sinkronisasi timer, force-finish, AI selesai. |
| Backup | Export/import soal & backup/restore asset storage (ZIP). |

---
## 14. Ruang Lingkup Masa Depan (Backlog / Future Scope)

- Tipe soal lanjutan (drawing, graph, hotspot, voice/image/video response) — telah dikomentari pada enum.
- API idempotensi & smart rate-limiting (package opsional `grazulex/laravel-api-idempotency`, `grazulex/laravel-api-throttle-smart`).
- Analisis butir soal yang lebih dalam / psikometri (item response theory).
- Notifikasi realtime lebih lengkap per role.
- Integrasi SIS/LMS eksternal.

---

## 15. Referensi & Asumsi

- Dokumen ini disusun berdasarkan inspeksi kode pada repositori (routes, controllers, models, enums, services, jobs, docs).
- Spesifik endpoint & respons valid mengacu pada implementasi aktual; lihat dokumentasi API otomatis di `/docs/api` (Scramble) saat aplikasi berjalan.
- Bahasa pada beberapa dokumentasi fitur (AI correction, suggestion, backup assets, true-false) berbahasa Indonesia, sesuai audiens pengguna (sekolah Indonesia).
- Asumsi: aplikasi digunakan sebagai backend untuk frontend terpisah (mobile/web).

---

*Dokumen PRD ini disusun dari analisis repositori `e:\laragon\www\cbtapp\cbt-app-api` dan disimpan di folder `docs/`.*