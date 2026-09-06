# 🐞 Laporan Bug & Temuan Testing — cbt-app-api (Backend Laravel)

- **Tanggal testing:** 29 Agustus 2026
- **Server:** `php -S 127.0.0.1:8000` (Laravel 12, PHP 8.3.11, MySQL 8.4.6, database `laravel`)
- **Metode:** Pest/PHPUnit test suite, uji endpoint manual (admin, guru "Teguh Permadi" `teguh@example.com`, siswa kelas 6 `student6@miarridlo.sch.id` — semua login **BERHASIL**), uji CRUD Tahun Akademik lintas tahun (2025/2026, 2026/2027, uji buat 2027/2028 — data uji sudah dibersihkan), dan uji proxy ke math-engine.
- **Hasil test suite:** `Tests: 24 failed, 339 passed (996 assertions)` — detail di `pest_out.txt` / `pest_full.txt`.

---

## 🔴 HIGH

### BF-1 — Proxy `math-generate` mendrop parameter `dimension` → semua shape 2D gagal (400)
**File:** `app/Http/Requests/Api/V1/MathGenerate/PreviewMathQuestionRequest.php` (rules, baris 20–38), `app/Http/Controllers/Api/V1/MathQuestionController.php` (`buildPayload()`, baris 258–261)

`PreviewMathQuestionRequest` **tidak punya rule `dimension`** (hanya `shape`), sehingga `$data['dimension'] ?? '3D'` di `buildPayload()` **selalu** jatuh ke default `'3D'`. Akibatnya setiap preview geometry 2D (square, rectangle, triangle, circle) dikirim ke engine dengan `dimension=3D` dan ditolak.

**Bukti (HTTP nyata):**
```
POST /api/v1/math-generate/preview  {"domain":"geometry","level":1,"count":1,"shape":"square"}
→ 400 {"success":false,"message":"Shape 'square' is not available for 3D dimension"}
POST ... shape=cube → 200 OK
```

**Perbaikan yang disarankan (jangan dijalankan dulu):** tambah rule `'dimension' => ['nullable','string','in:2D,3D']` dan pertimbangkan juga `'type'` untuk angles (lihat BF-2).

---

### BF-2 — Proxy `math-generate` mendrop parameter `type` (angles) → tipe soal selalu "complementary"
**File:** sama dengan BF-1 (rules tanpa `type`), `MathQuestionController.php` baris 275–277 (`'type' => $data['type'] ?? 'complementary'`)

Frontend menyediakan pilihan tipe sudut (`lunar-pinwheel/src/pages/admin/questions/math-generator/MathConfigPanel.tsx`, konstanta `ANGLE_TYPES`), tetapi pilihan tersebut **tidak pernah lolos validasi** — selalu diganti `complementary` (terkonfirmasi via HTTP: preview dengan `type: supplementary` tetap menghasilkan soal complementary). Fitur pilihan tipe sudut mati secara fungsional.

---

### BF-3 — 24 test Pest gagal; beberapa mengindikasikan bug produksi nyata
**Sumber:** `pest_out.txt`

| Test | Kegagalan | Penilaian |
|---|---|---|
| `Tests\Unit\Models\QuestionDraftTest`, `Tests\Unit\Models\TaxonomyTest` → `it has correct connection` | `Failed asserting that null is identical to 'mysql'` | Test basi/tidak relevan dengan konfigurasi koneksi |
| `Tests\Feature\Api\V1\ClassroomTest` → `My Classrooms` (guru & siswa) | guru: actual 1 vs expected 2; siswa: actual 0 vs expected 2 | **Kemungkinan bug produksi**: endpoint "kelas milik guru"/"kelas tempat siswa terdaftar" tidak mengembalikan relasi yang diharapkan — perlu investigasi filter `user_id`/`classroom_users` |
| `Tests\Feature\Api\V1\ExamCorrectionTest` → `teacher can fetch exam session details` | Response tidak memiliki key `session` | **Kemungkinan bug produksi**: detail sesi koreksi tidak terkirim |
| `ExamCorrectionTest` → `teacher can fetch list of exam sessions` | actual 5 vs expected 2 | Filter sesi per ujian tidak berjalan / test basi |
| `Tests\Feature\Api\V1\LearningLessonTest` — **SEMUA 17 test gagal** | `Class "Database\Factories\LearningContentTypeEnum" not found` di `database/factories/LearningLessonFactory.php:25` | Factory rusak setelah refactor enum; **bug nyata di factory** |
| `LearningLessonTest` → `it validates content_type must be valid enum value` | `500` bukannya `422` | Validasi `content_type` tidak menangani nilai invalid → meledak 500 |
| `Tests\Feature\Api\V1\QuestionBankTest` → `it can show question bank with questions` | actual 5 vs expected 15 | Batas/pagination relasi questions |
| `Tests\Feature\Api\V1\Student\ExamControllerTest` → `student violation resets exam session and answers`, `student can take exam with reading material` | `duration_taken`/`finish_time` masih null saat diverifikasi | Alur sesi ujian siswa |
