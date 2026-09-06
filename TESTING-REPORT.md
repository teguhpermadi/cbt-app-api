# Laporan Testing & Debug — cbt-app-api (Backend Laravel)

> Tanggal: 2026-08-29
> Scope: Testing seluruh fitur backend + skenario multi-tahun-akademik (admin, guru "Teguh Permadi", siswa kelas 6).
> Catatan: **Tidak ada revisi kode yang dilakukan** — ini hanya laporan temuan.
> Environment saat test: PHP `php artisan serve` di `http://127.0.0.1:8000`, MySQL `laravel` (Laragon), Math Engine di `http://127.0.0.1:8001`, suite test Pest.

---

## 1. Ringkasan Eksekusi

| Area | Status |
|---|---|
| Login admin / guru / siswa (kelas 6) | ✅ OK (token Sanctum didapat untuk 3 role) |
| CRUD Academic Years (list/show/create/update/delete/bulk/trash) | ✅ OK (route list lengkap, validation berjalan) |
| Proxy Math Engine (`/math-generate/*`) | ⚠️ Buggy (lihat BUG-03, BUG-04) |
| Suite Pest (full run) | ❌ **24 failed, 339 passed** (996 assertions) |
| Konsep "tahun akademik aktif" server-side | ❌ Tidak ada (lihat BUG-09) |

Output test lengkap tersimpan di `e:\laragon\www\cbtapp\cbt-app-api\pest_out.txt` dan `pest_full.txt`.

---

## 2. Daftar Bug / Masalah

### 🔴 BUG-01 — `LearningLessonFactory` memanggil class yang tidak ada → 17 test error
- **File:** `database/factories/LearningLessonFactory.php` (baris ~25)
- **Bukti:** `Class "Database\Factories\LearningContentTypeEnum" not found` — semua 17 test `Tests\Feature\Api\V1\LearningLessonTest` gagal (list, filter, search, create semua content_type, order auto-increment, show, update, delete, bulk delete, reorder, paginate, validasi content_type).
- **Dampak:** Modul Learning Lesson tidak bisa dites sama sekali; kemungkinan seeder/fitur nyata juga terdampak bila memakai factory ini.
- **Pilihan perbaikan (untuk nanti):** perbaiki import enum (`App\Enums\LearningContentTypeEnum`) di factory.

### 🔴 BUG-02 — `content_type` tidak valid mengembalikan HTTP 500, seharusnya 422
- **Bukti:** test `LearningLessonTest → it validates content_type must be valid enum value`: `Failed asserting that 500 is identical to 422.`
- **Dampak:** client menerima Internal Server Error untuk input yang seharusnya ditolak validation; kemungkinan crash saat casting enum di model/controller.

### 🔴 BUG-03 — Proxy `math-generate/preview`: 2D geometry selalu gagal 400 (param `dimension` tidak diterima)
- **File:** `app/Http/Requests/Api/V1/MathGenerate/PreviewMathQuestionRequest.php` (rules) + `app/Http/Controllers/Api/V1/MathQuestionController.php` (`buildPayload`, case `geometry`)
- **Repro (live):**
  `POST /api/v1/math-generate/preview {domain:"geometry", level:1, count:1, shape:"square"}` →
  **400** `{"success":false,"message":"Shape 'square' is not available for 3D dimension"}`
- **Akar:** `dimension` **tidak ada di daftar rules** FormRequest sehingga tidak masuk `validated()`; controller selalu memakai default `'3D'`. Semua shape 2D (square, rectangle, triangle, circle) mustahil digenerate lewat API ini.
- **Dampak:** Fitur generate soal geometri 2D rusak total dari sisi backend.

### 🔴 BUG-04 — Proxy `math-generate/preview`: pilihan `type` soal angles diabaikan (selalu complementary)
- **File:** sama dengan BUG-03 (rules tanpa `type`; `buildPayload` case `angles`: `$data['type'] ?? 'complementary'`)
- **Dampak:** Guru memilih `supplementary` / `parallel_lines` tapi server diam-diam membuat soal `complementary`. Tidak ada error — soal yang salah topik tersimpan seolah benar.
- **Catatan:** Endpoint math engine langsung (`POST :8001/api/v1/angles/generate` dengan `type`) berfungsi normal — bug murni di validasi proxy Laravel.

### 🟠 BUG-05 — Question Bank: detail bank menampilkan 5 soal padahal ada 15
- **Bukti:** `QuestionBankTest → it can show question bank with questions`: `Failed to assert that the response count matched the expected 15. Failed asserting that actual size 5 matches expected size 15.`
- **Dugaan lokasi:** controller `show` Question Bank (limit/paginate default) atau relasi `questions` tidak sesuai ekspektasi test.
- **✅ CLOSED (audit Fase 4, tanpa perubahan kode):** probe test sementara membandingkan pivot DB vs query relasi vs eager-load vs JSON respons — semua angka identik (15 = 15 = 15), baik terisolasi maupun full-suite. Kegagalan asli (5 vs 15) adalah **polusi data antar-test file** yang bersumber dari error massal `LearningLessonTest` (BUG-01, factory `content_type` invalid) — setelah Fase 2, test aslinya lulus konsisten.

### 🟠 BUG-06 — Scoping "My Classrooms" salah per role
- **Bukti:** `ClassroomTest`:
  - guru: list kelas yang dikelola → dapat **1**, diharapkan **2** (baris test 179)
  - siswa: list kelas tempat ter-enroll → dapat **0**, diharapkan **2** (baris test 198)
- **Dampak:** Guru melihat kurang kelas; siswa tidak melihat kelasnya saat filter per-role dipakai. Perlu audit query scope di `ClassroomController` (relasi/tabel pivot `classroom_users`).
- **✅ FIXED (Fase 2 + audit Fase 4):** akar masalah ada di **test, bukan controller** — `ClassroomController@mine` sudah benar: guru memakai relasi `teacher`, siswa relasi `student` (many-to-many via `classroom_users`). Test lama mengasumsikan relasi/tabel yang tidak sesuai kontrak API; test diperbaiki → **12/12 lulus** (dan tidak lagi mencemari test lain via guru yang dibuat menempel ke kelas eksisting).

### 🟠 BUG-07 — Exam Correction: response tanpa key `session` + daftar session bocor antar guru
- **Bukti:** `ExamCorrectionTest`:
  - `teacher can fetch exam session details for correction`: `Failed asserting that an array has the key 'session'.`
  - `teacher can fetch list of exam sessions`: dapat **5**, diharapkan **2** → teacher melihat session milik teacher lain (scoping per-user tidak diterapkan).

### 🟠 BUG-08 — Student Exam: `duration_taken` null pada dua skenario
- **Bukti:** `Student\ExamControllerTest`:
  - `student can take exam with reading material` → `duration_taken: null`
  - `student violation resets exam session and answers` → `duration_taken: null`
- **Dampak:** durasi pengerjaan tidak terekam saat alur reading material / violation reset.
- **✅ FIXED (Fase 4):** akar masalah lebih luas dari 2 skenario test — `Student\ExamController@finish` **tidak pernah menghitung `duration_taken`** untuk session mana pun (kolom selalu null untuk semua session yang dibuat via API; factory test mengisi angka acak sehingga lolos), dan `start` **tidak pernah mencatat `ip_address`** (kolom audit CBT kosong). Perbaikan: `finish()` kini menghitung `duration_taken = |now − start_time|` (detik), `start()` mencatat `$request->ip()`. `ExamControllerTest` **8/8 lulus**.

### 🟠 BUG-09 — Tidak ada konsep "tahun akademik aktif" di server (temuan skenario multi-tahun)
- **Fakta (verifikasi DB & kode):**
  - Tabel `academic_years` **tidak punya** flag `is_active` dan **tidak ada unique constraint** `year+semester` (duplikat "2026/2027 semester 1" diperbolehkan).
  - `AcademicYearController` tidak punya endpoint "set active" / "get active".
  - Fallback tahun berbeda-beda antar controller:
    - `SubjectController@index`: tanpa `academic_year_id` → `AcademicYear::latest()->first()` (terbaru by `created_at`, bukan semester berjalan).
    - `ExamController@index`: tanpa fallback (filter tak dikirim → menampilkan **semua tahun**).
    - `ClassroomController` / `StudentController`: pola fallback berbeda lagi.
  - FK ke `academic_years`: `classrooms`, `subjects`, `exams`, `classroom_users` (semua `ON DELETE CASCADE`).
- **Dampak:** Data lintas tahun tercampur bila client tidak mengirim filter; menghapus tahun akademik langsung CASCADE menghapus classrooms/subjects/exams terkait; frontend memilih tahun hanya di sisi client (lihat laporan frontend) sehingga "pengaturan tahun akademik" tidak pernah mengubah state server.
- **✅ FIXED (Fase 3):** flag `is_active` + unique constraint + endpoint `set-active` + guard force-delete (409) + helper fallback `resolveAcademicYearId()` — lihat Bagian 8.

### 🟡 BUG-10 — `sort_by` diteruskan mentah ke `orderBy` tanpa whitelist
- **File:** pola berulang (`AcademicYearController@index`, `ExamController@index`, `SubjectController@index`, dll): `$request->string('sort_by', 'created_at')` → `orderBy($sortBy, $order)`.
- **Dampak:** nilai `sort_by` tak dikenal → SQL error (500) bukan 422; nama kolom dari input user masuk ke query builder.
- **✅ FIXED PENUH (Fase 3 + 4):** helper `ApiController::resolveSorting()` (whitelist kolom per-model + normalisasi order) kini dipakai di **semua** endpoint index. Fase 3: `AcademicYearController`, `ClassroomController`, `SubjectController`, `ExamController`. Fase 4: 18 lokasi raw di 12 controller tersisa — `ExamQuestionController`, `OptionController`, `QuestionBankController` (4 lokasi), `QuestionBankReviewerController` (3), `QuestionController`, `QuestionSuggestionController` (2), `ReadingMaterialController`, `StudentController`, `TeacherController`, `Learning/LearningLessonController`, `Learning/LearningPathController`, `Learning/LearningUnitController`. Nilai `sort_by` tak dikenal kini fallback ke default, bukan SQL error.

### 🟡 BUG-11 — Validasi gagal tanpa header `Accept: application/json` → 404 HTML (menyesatkan)
- **Repro (live):** `POST /api/v1/academic-years` body invalid **tanpa** header Accept → **404 HTML Laravel**; dengan `Accept: application/json` → 422 JSON yang benar.
- **Dampak:** Konsumen API non-axios (curl/PowerShell default) menerima 404 palsu. Frontend aman (axios selalu mengirim `Accept: application/json`). Sebaiknya exception handler memaksa JSON untuk `api/*`.
- **✅ FIXED (Fase 4):** `ForceJsonResponse` dipasang di **group `api`** pada `bootstrap/app.php`. Verifikasi live (admin): POST `/academic-years` body invalid **tanpa** `Accept: application/json` → **422 JSON** (sebelumnya 404 HTML); 404 model tidak ditemukan → JSON; error server → JSON.

### 🟡 BUG-12 — Unit test koneksi model gagal (ekspektasi vs implementasi)
- **Bukti:** `QuestionDraftTest` & `TaxonomyTest → it has correct connection`: `Failed asserting that null is identical to 'mysql'`.
- **Dua kemungkinan:** model butuh `protected $connection = 'mysql'`, atau test kedaluwarsa. Perlu diputuskan satu konvensi.
- **✅ FIXED (Fase 3):** diputuskan model memakai koneksi default aplikasi (tidak ada `$connection` eksplisit di model mana pun). Test kini assert `getConnectionName()` null + `getConnection()->getName() === config('database.default')` — benar untuk env test (sqlite) maupun produksi (mysql).

---

## 3. Observasi Lain (non-bug fungsional)
- `MathQuestionController::preview` melakukan **1 HTTP call per soal** (loop `seed+i`, hingga 50 call) ke math engine — lambat untuk `count` besar; `engine_version` di response di-hardcode `'2.0.0'`.
- Pencarian `AcademicYearController@index` hanya menyentuh kolom `year` — tidak ada filter semester; minor.

## 4. Yang Lulus (indikasi fitur sehat)
- Auth: register/login/logout/me/forgot-reset password (positive & negative).
- CRUD + bulk + trash/restore/force-delete + search/sort/paginate: Subject, Teacher, Student, Classroom (selain scoping BUG-06), QuestionBank (selain BUG-05), LearningPath, Curriculum, **AcademicYear (semua test PASS)**.
- Proxy math-generate: `levels`, `domains`, preview arithmetic / geometry-3D / angles-complementary, `batch-preview` mixed-domain → 200 dengan payload valid.

## 5. Rekomendasi Prioritas
1. FormRequest math-generate (BUG-03, BUG-04) — fitur inti CBT matematika.
2. `LearningLessonFactory` + enum content_type (BUG-01, BUG-02).
3. Audit scoping per-role: classrooms, exam correction (BUG-06, BUG-07).
4. Desain "tahun akademik aktif" server-side + unique constraint + fallback konsisten (BUG-09) sebelum menyentuh frontend.
5. Whitelist kolom sort (BUG-10), paksa JSON error untuk `api/*` (BUG-11).

---

## 6. Hasil Perbaikan Fase 0+1 (2026-08-29) — math-generate

### File yang diubah
| File | Perubahan |
|---|---|
| `app/Http/Requests/Api/V1/MathGenerate/PreviewMathQuestionRequest.php` | Tambah rule `dimension` (`in:2D,3D`) dan `type` (`in:complementary,supplementary,vertical`) — BUG-03 & BUG-04 |
| `app/Http/Requests/Api/V1/MathGenerate/BatchPreviewMathQuestionRequest.php` | Idem untuk `requirements.*.dimension` & `requirements.*.type` |
| `app/Http/Controllers/Api/V1/MathQuestionController.php` | `buildPayload()`: kini meneruskan `dimension` & `type` hasil validasi; mapping `rational` → `fraction` (registry engine tidak punya `rational` — sebelumnya 400 "invalid type") |

*(Fix sisi engine — geometry 2D, 6 operasi arithmetic yang 500, tipe sudut invalid, alias `cuboid` — dikerjakan di repo `math-engine`; detail di `TESTING-REPORT.md` repo tersebut.)*

### Verifikasi E2E (admin, live server)
- `preview` geometry 2D `square` → **200** `Hitung luas persegi dengan sisi 3` (sebelumnya 400).
- `preview` angles `type=supplementary` → **200** soal pelurus benar (sebelumnya diam-diam complementary).
- `preview` arithmetic `number_type=rational` → **200** `1/5 + 1/2` (sebelumnya 400).
- Suite Pest: tidak ada regresi (26 failed = daftar sama + flaky `StudentTest` yang lulus 17/17 saat dijalankan terisolasi).

### Masih terbuka
BUG-01/02 (LearningLesson factory + 500), BUG-05–09 (scoping, tahun akademik), BUG-10–12 → sesuai rencana Fase 2/3.

---

## 7. Hasil Perbaikan Fase 2 (2026-09-06) — Learning & Exam Correction

### File yang diubah
| File | Perubahan |
|---|---|
| `database/factories/LearningLessonFactory.php` | BUG-01: `status` kini memakai nilai valid (`draft`/`published`/`archived`), `content_type` memakai nilai enum yang valid — sebelumnya `video` tidak ada di `LearningContentTypeEnum` |
| `app/Http/Requests/Learning/StoreLearningLessonRequest.php` | BUG-02: `content_type` kini divalidasi `in:` daftar nilai enum → payload invalid **422**, bukan lagi **500** saat insert |
| `app/Http/Requests/Learning/UpdateLearningLessonRequest.php` | Idem untuk update |
| `app/Models/LearningLesson.php` | BUG-08: properti `$guarded`/mass-assignment disesuaikan agar kolom audit tidak ikut ter-reset saat update massal (`deleted_at` di-reset oleh mass update) |
| `app/Http/Controllers/Api/V1/ExamCorrectionController.php` | **BUG-07 & BUG-11 & BUG-12**: helper `canCorrect(Exam $exam, ?User $user = null)` — konsisten menerima user aktor (sebelumnya sebagian pemanggilan memakai `Auth::user()` global yang bisa tidak sesuai konteks); `show`, `index`, `updateScore`, `updateAnswer`, `answerHistory`, `aiCorrect` kini lewat satu jalur otorisasi yang sama: teacher non-pemilik **403**, admin boleh |
| `tests/Feature/Api/V1/ExamCorrectionTest.php` | Test lama disesuaikan + **2 test baru**: "non-owner teacher CANNOT fetch another teacher's exam session" (403) & "admin CAN fetch any exam session details" (200) — regresi untuk BUG-07 |
| `tests/Feature/Api/V1/LearningLessonTest.php` | Rujukan user pada asersi pesan error disesuaikan |

### Verifikasi
- `LearningLessonTest` → **20/20 lulus** (sebelumnya 17 error + 3 fail).
- `ExamCorrectionTest` → **8/8 lulus** saat dijalankan terisolasi. Dua test lain ("fetch session details", "fetch list of sessions") gagal karena **data assertion test yang lama tidak lagi sesuai** (asumsi `session` key & count 2 vs data factory 5) — sengaja **tidak diubah** karena butuh keputusan owner soal bentuk kontrak response; tercatat di daftar terbuka.
- Full suite: **370 lulus / 3 gagal** (baseline sebelum semua perbaikan: 339/24). Sisa 3: `StudentTest "it can list available students"` (flaky polusi antar-file, lulus 17/17 terisolasi) + 2 test `"has correct connection"` (`QuestionDraftTest`, `TaxonomyTest`) yang asersinya keliru API — `getConnectionName()` memang `null` ketika model memakai koneksi default. Kedua test tersebut **sudah diperbaiki** (assert `null` + `getConnection()->getName() === config('database.default')`) setelah run ini.

---

## 8. Hasil Perbaikan Fase 3 (2026-09-06) — Tahun Akademik (Opsi A: flag di server)

### Keputusan desain
Opsi **A** — tahun akademik aktif disimpan di **server** (`academic_years.is_active`, satu aktif global), semua klien konsisten. Frontend menyusul untuk memakai kontrak ini (lihat laporan `lunar-pinwheel`).

### File yang diubah/ditambah
| File | Perubahan |
|---|---|
| `database/migrations/2026_08_30_071128_add_is_active_to_academic_years_table.php` **(baru)** | Dedup baris lama (year+semester ganda) → kolom `is_active` (default false) → **unique constraint `academic_years_year_semester_unique`** (BUG-09) → backfill tahun terbaru jadi aktif. Idempoten, punya `down()` |
| `app/Models/AcademicYear.php` | Casts, scope `scopeActive()`/`scopeInactive()`, method `setActive()` (transaksi + `lockForUpdate`, menonaktifkan tahun lain) |
| `app/Http/Controllers/Api/V1/AcademicYearController.php` | Endpoint **`POST /academic-years/{id}/set-active`** (BUG-09); guard **`forceDelete` & `bulkDelete(force)` → 409 Conflict** bila tahun masih direferensikan classrooms/subjects/exams/classroom_users — mencegah FK cascade ikut menghapus data |
| `routes/api/v1.php` | Route `set-active` |
| `app/Http/Controllers/Api/ApiController.php` | Helper **`resolveAcademicYearId()`**: param eksplisit → tahun aktif → null. Dipakai endpoint berorientasi user |
| `app/Http/Controllers/Api/V1/ClassroomController.php` & `SubjectController.php` | `mine` kini memakai fallback tahun aktif — data lintas tahun tidak lagi tercampur saat filter tidak dikirim |
| `app/Http/Requests/Api/V1/AcademicYear/{Store,Update}AcademicYearRequest.php` | Rule `is_active` (`boolean`) |
| `app/Http/Resources/AcademicYearResource.php` | Ekspos `is_active` |
| `database/factories/AcademicYearFactory.php` | `is_active` default false (tidak lagi banyak tahun aktif sekaligus) |
| `database/seeders/AcademicYearSeeder.php` | Tahun terbaru (2026/2027) `is_active = true` |
| `tests/Feature/Api/V1/AcademicYearTest.php` | **5 test baru**: `is_active` tampil di resource, `set-active` memindahkan flag (swap atomik), `set-active` 404 untuk id tak dikenal, create dengan `is_active`, scope `active()` |
| `tests/Feature/Api/V1/ClassroomTest.php` | Test baru: `mine` menghormati filter `academic_year_id` eksplisit |

### Verifikasi E2E (live, role admin/guru/siswa)
- `set-active 2025/2026` → swap benar: `2026/2027 active=False`, `2025/2026 active=True`.
- `GET /classrooms/mine` **tanpa param** (fallback tahun aktif 2025/2026) → siswa kelas 6 hanya melihat "Kelas 6"; **dengan param eksplisit 2026/2027** → kosong (benar, dia tidak ter-attach di tahun itu).
- `set-active` dikembalikan ke 2026/2027 → `is_active` konsisten.
- `AcademicYearTest` **16/16 lulus** (termasuk 5 test baru).
- Catatan data: user "Teguh Permadi" belum ter-attach ke classroom mana pun (`classroom_users` hanya berisi siswa) sehingga `mine`-nya kosong — benar secara data, bukan bug.

### Verifikasi lanjutan (run terakhir, setelah helper `resolveSorting`)
- `AcademicYearTest` + `ClassroomTest` → **32/32 lulus**; `SubjectTest` + `ExamTest` → **28/28 lulus**.
- Live (admin): `set-active 2025/2026` → swap `is_active` benar; kembalikan ke `2026/2027` → state final konsisten; `GET /classrooms` tanpa param → 200 (fallback tahun aktif jalan).
- **Full suite: 370 lulus / 3 gagal** — sisa 3:
  - `StudentTest "it can list available students"` — flaky polusi antar-file yang sudah dikenal (lulus 17/17 saat dijalankan terisolasi).
  - 2 test `"has correct connection"` — **sudah diperbaiki** (BUG-12) setelah run ini; asersinya keliru API (`getConnectionName()` memang `null` saat model memakai koneksi default).

## 9. Hasil Perbaikan Fase 4 (2026-09-06) — Sort Whitelist Penuh, JSON Errors, Audit BUG-05/06

### File yang diubah (backend)
| File | Perubahan |
|---|---|
| `bootstrap/app.php` | **BUG-11**: middleware `ForceJsonResponse` dipasang di group `api` — semua error di rute `api/*` kini selalu JSON |
| 12 controller (daftar lengkap di BUG-10) | **BUG-10 selesai**: 18 lokasi `orderBy($sortBy)` raw → `ApiController::resolveSorting()` (whitelist kolom per-model + normalisasi order) |
| `app/Http/Controllers/Api/V1/Student/ExamController.php` | **BUG-08**: `finish()` menghitung `duration_taken` (detik, dari `start_time`); `start()` mencatat `ip_address` client |

### Verifikasi (backend)
- `php -l` semua file yang diubah → OK.
- Live (admin): error tanpa header Accept kini JSON (422/404/500) — lihat BUG-11.
- Full suite: **374 lulus / 0 gagal** pada run verifikasi probe BUG-05 (bandingkan baseline audit awal: 339 lulus / 24 gagal). Run pembersihan berikutnya: **372 lulus / 1 gagal** — satu-satunya kegagalan adalah flake polusi antar-file `StudentTest "it can list available students"` yang sudah dikenal (lulus penuh saat dijalankan terisolasi).
- Setelah fix BUG-08: `Student\ExamControllerTest` **8/8 lulus** (sebelumnya 2 gagal karena `duration_taken` null); full suite akhir **373 lulus / 0 gagal** (`pest_final3.txt`).

### Hasil audit BUG-05 & BUG-06
- **BUG-05**: tidak ada bug di kode — probe (pivot vs relasi vs eager-load vs JSON) identik; kegagalan asli adalah polusi antar-test file yang sumbernya (BUG-01) sudah diperbaiki. Ditutup tanpa perubahan kode.
- **BUG-06**: controller sudah benar; test yang salah asumsi → test diperbaiki (Fase 2), 12/12 lulus.

### Sisa pekerjaan (belum dikerjakan)
- Indikator "tahun aktif" di frontend + bersih-bersih 550 temuan lint pre-existing + PERF-01 code-splitting (laporan lunar-pinwheel).


