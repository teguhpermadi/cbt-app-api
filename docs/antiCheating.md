# Spesifikasi Teknis Anti-Cheating

## Keystroke Dynamics dan Behavioral Typing Analytics

**Modul:** Integrity dan Anti-Cheating CBT  
**Platform:** React (frontend) dan Laravel 12 (backend)  
**Status:** Toggleable, configurable, dan advisory (bukan auto-disqualification)

Dokumen ini adalah blueprint implementasi untuk backend `cbt-app-api`. Semua
nama model, tabel, endpoint, dan identifier di bawah mengikuti struktur backend
yang sudah ada, bukan struktur generik dari rancangan awal.

---

## 1. Tujuan dan Batasan

Fitur ini mendeteksi pola pengetikan yang tidak lazim pada jawaban teks
panjang, misalnya kemungkinan didiktekan atau diketikkan oleh orang lain.
Sistem hanya merekam sinyal perilaku pengetikan dari browser; sistem tidak
menggunakan kamera, audio, keylogger, atau isi tombol secara mentah.

Hasil analisis adalah **indikator untuk ditinjau guru/admin**, bukan bukti
tunggal dan bukan keputusan otomatis bahwa siswa melakukan kecurangan.

### Di luar cakupan

- Mendeteksi aplikasi lain secara absolut dari browser.
- Menjamin identitas orang yang mengetik.
- Menghapus sesi atau jawaban hanya karena anomaly score tinggi.
- Menganggap payload frontend sebagai bukti yang tidak dapat dimanipulasi.

Fitur `violation` yang sudah ada tetap digunakan untuk pelanggaran aturan
ujian yang eksplisit. Keystroke analytics hanya menyimpan flag dan log.

---

## 2. Pemetaan ke Arsitektur Backend Saat Ini

| Konsep dokumen | Implementasi aktual |
|---|---|
| Attempt | `App\Models\ExamSession` |
| Question snapshot | `App\Models\ExamQuestion` |
| Jawaban per soal | `App\Models\ExamResultDetail` |
| Jawaban frontend | field `answer` pada endpoint save answer |
| Metadata anti-cheating | field JSON `exam_result_details.metadata` |
| Identitas siswa | `ExamSession.user_id` |
| Ujian | `App\Models\Exam` |
| Endpoint mulai ujian | `POST /api/v1/students/exams/{exam}/start` |
| Endpoint mengambil soal | `GET /api/v1/students/exams/{exam}/take` |
| Endpoint menyimpan jawaban | `POST /api/v1/students/exams/{exam}/answer` |
| Endpoint selesai | `POST /api/v1/students/exams/{exam}/finish` |
| Endpoint pelanggaran eksplisit | `POST /api/v1/students/exams/{exam}/violation` |

`question_id` pada endpoint answer adalah ID `ExamResultDetail`, bukan ID
`ExamQuestion`. Backend wajib tetap memeriksa bahwa detail tersebut milik
session aktif milik user yang sedang login.

Semua foreign key baru yang mengarah ke data ujian harus menggunakan ULID,
bukan `foreignId()` integer.

---

## 3. Konfigurasi

### 3.1 Konfigurasi global

Buat `config/cbt.php`:

```php
return [
    'keystroke_analytics' => [
        'enabled' => (bool) env('CBT_KEYSTROKE_ENABLED', true),
        'min_char_threshold' => (int) env('CBT_KEYSTROKE_MIN_CHARS', 150),
        'anomaly_threshold_score' => (float) env('CBT_KEYSTROKE_ANOMALY_THRESHOLD', 50),
        'long_pause_ms' => (int) env('CBT_KEYSTROKE_LONG_PAUSE_MS', 2000),
        'baseline_min_samples' => (int) env('CBT_KEYSTROKE_BASELINE_MIN_SAMPLES', 3),
        'max_payload_bytes' => (int) env('CBT_KEYSTROKE_MAX_PAYLOAD_BYTES', 16384),
    ],
];
```

Tambahkan ke `.env.example` dan environment deployment:

```env
CBT_KEYSTROKE_ENABLED=true
CBT_KEYSTROKE_MIN_CHARS=150
CBT_KEYSTROKE_ANOMALY_THRESHOLD=50
CBT_KEYSTROKE_LONG_PAUSE_MS=2000
CBT_KEYSTROKE_BASELINE_MIN_SAMPLES=3
CBT_KEYSTROKE_MAX_PAYLOAD_BYTES=16384
```

Konfigurasi global adalah master switch. Jika bernilai `false`, frontend tidak
perlu mengirim metrics dan backend tidak menjalankan analisis.

### 3.2 Konfigurasi per ujian

Tambahkan ke tabel `exams`:

```php
$table->boolean('enable_keystroke_analytics')->default(true);
$table->unsignedInteger('min_char_keystroke_threshold')->default(150);
```

Tambahkan kedua field ke:

- `App\Models\Exam::$fillable`
- `App\Models\Exam::$casts`
- `StoreExamRequest`
- `UpdateExamRequest`
- `App\Http\Resources\ExamResource`

Nilai threshold harus divalidasi, misalnya `integer|min:50|max:5000`.

Keputusan konfigurasi:

1. Global `enabled = false` selalu menonaktifkan fitur.
2. Global aktif dan `exam.enable_keystroke_analytics = false` menonaktifkan
   fitur hanya untuk ujian tersebut.
3. Jika threshold ujian tidak valid atau null, gunakan default config.
4. Perubahan setting hanya berlaku pada jawaban yang disimpan setelah
   perubahan; log yang sudah ada tidak dihitung ulang otomatis.

---

## 4. Kontrak Payload Frontend

Endpoint yang digunakan adalah endpoint answer yang sudah ada:

```http
POST /api/v1/students/exams/{exam}/answer
Content-Type: application/json
Authorization: Bearer <token>
```

Payload minimum yang tetap kompatibel:

```json
{
  "question_id": "01...",
  "answer": "Pendapatan nasional adalah ...",
  "is_flagged": false
}
```

Payload ketika analytics aktif:

```json
{
  "question_id": "01...",
  "answer": "Pendapatan nasional adalah ...",
  "typing_metrics": {
    "schema_version": 1,
    "is_analyzed": true,
    "total_keystrokes": 184,
    "avg_dwell_time_ms": 82.4,
    "avg_flight_time_ms": 145.1,
    "backspace_count": 3,
    "delete_count": 0,
    "correction_ratio": 0.016,
    "long_pauses_count": 4,
    "pause_positions": [12, 45, 88],
    "wpm_estimated": 42.5,
    "capture_started_at": "2026-09-09T12:00:00Z",
    "capture_duration_ms": 265000
  }
}
```

### Aturan payload

- `typing_metrics` nullable; jawaban non-esai tetap boleh tidak mengirimnya.
- `answer` adalah sumber kebenaran untuk panjang teks; jangan memakai panjang
  yang dikirim di metrics.
- Angka harus finite, tidak negatif, dan berada dalam batas wajar.
- `pause_positions` dibatasi jumlah dan nilainya tidak boleh melebihi panjang
  jawaban.
- Backend mengabaikan metrics jika fitur efektif sedang nonaktif.
- Backend menyimpan payload yang sudah dinormalisasi, bukan payload mentah
  tanpa batas.
- Jangan menyimpan karakter tombol, isi clipboard, atau data pribadi lain.

---

## 5. Alur Backend

1. User memanggil `start`; backend membuat `ExamSession`.
2. User mengambil soal melalui `take`; `ExamResource` mengirim setting ujian.
3. Frontend mengumpulkan metrics hanya pada textarea jawaban teks.
4. Frontend memanggil `saveAnswer`.
5. Backend memvalidasi session, detail soal, tipe jawaban, dan payload.
6. Backend menyimpan `student_answer` seperti biasa.
7. Jika analytics efektif:
   - jawaban di bawah threshold dicatat sebagai `bypassed_short_text`;
   - metrics tidak ada/tidak valid dicatat sebagai `missing_or_invalid_metrics`;
   - metrics valid dianalisis terhadap baseline jika baseline mencukupi;
   - hasil disimpan ke log dan ringkasan integrity pada detail.
8. Proses penilaian yang sudah ada tetap berjalan tanpa perubahan semantik.
9. `finish` tidak menghapus log analytics dan tidak mengubah flag secara
   otomatis.

Analisis boleh synchronous untuk versi awal karena payload kecil. Jika beban
meningkat, perhitungan dapat dipindahkan ke queue, tetapi penyimpanan jawaban
harus tetap berhasil walaupun job analisis gagal.

---

## 6. Skema Database yang Direncanakan

### 6.1 Kolom ringkasan pada `exam_result_details`

Field `metadata` sudah tersedia. Gunakan namespace agar tidak bertabrakan
dengan metadata paste/tab-switch yang sudah ada:

```json
{
  "anti_cheating": {
    "status": "analyzed",
    "anomaly_score": 28.5,
    "is_flagged": false,
    "reason_code": null,
    "analyzed_at": "2026-09-09T12:04:25Z"
  }
}
```

Status yang diperbolehkan:

- `disabled`
- `bypassed_short_text`
- `missing_metrics`
- `invalid_metrics`
- `insufficient_baseline`
- `analyzed`

### 6.2 Tabel `user_typing_baselines`

Baseline menyimpan statistik agregat, bukan event pengetikan:

```php
Schema::create('user_typing_baselines', function (Blueprint $table) {
    $table->id();
    $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
    $table->decimal('avg_dwell_time_ms', 10, 3)->default(0);
    $table->decimal('avg_flight_time_ms', 10, 3)->default(0);
    $table->decimal('avg_correction_ratio', 8, 5)->default(0);
    $table->unsignedInteger('sample_count')->default(0);
    $table->timestamp('last_sample_at')->nullable();
    $table->timestamps();
    $table->unique('user_id');
});
```

Baseline hanya diperbarui dari sampel yang valid dan tidak flagged. Jangan
menggunakan jawaban yang sudah dicurigai untuk memperbarui baseline.

### 6.3 Tabel `exam_keystroke_logs`

Satu log merepresentasikan analisis terbaru untuk satu detail jawaban. Jika
dibutuhkan audit setiap perubahan jawaban, tambahkan `revision` atau gunakan
tabel history yang terpisah; jangan membuat duplikasi tanpa batas dari autosave.

```php
Schema::create('exam_keystroke_logs', function (Blueprint $table) {
    $table->id();
    $table->foreignUlid('exam_session_id')->constrained()->cascadeOnDelete();
    $table->foreignUlid('exam_result_detail_id')
        ->constrained('exam_result_details')
        ->cascadeOnDelete();
    $table->foreignUlid('exam_question_id')->constrained()->cascadeOnDelete();
    $table->unsignedInteger('answer_length');
    $table->json('metrics_payload')->nullable();
    $table->decimal('anomaly_score', 6, 2)->nullable();
    $table->boolean('is_flagged')->default(false);
    $table->string('status', 40);
    $table->string('reason_code', 80)->nullable();
    $table->timestamp('analyzed_at')->nullable();
    $table->timestamps();
    $table->unique('exam_result_detail_id');
    $table->index(['exam_session_id', 'is_flagged']);
});
```

Jika `exam_result_details` dihapus ketika `violation` diproses, log ikut
terhapus melalui cascade. Log untuk pelanggaran eksplisit yang membutuhkan
retensi audit harus berada di tabel violation terpisah, bukan tabel ini.

---

## 7. Service Layer

Buat `App\Services\KeystrokeAnalysisService` dengan kontrak konseptual:

```php
public function analyze(
    ExamSession $session,
    ExamResultDetail $detail,
    string|array|null $answer,
    ?array $metrics
): KeystrokeAnalysisResult;
```

Service harus:

1. mengambil `Exam` melalui session;
2. memastikan jawaban adalah teks yang dapat dianalisis;
3. membaca konfigurasi global dan setting ujian;
4. menentukan status bypass secara eksplisit;
5. memvalidasi dan menormalisasi metrics;
6. mengambil baseline user;
7. menghitung score dan reason code;
8. melakukan upsert pada `exam_keystroke_logs`;
9. memperbarui namespace `metadata.anti_cheating`;
10. memperbarui baseline hanya untuk sampel valid yang tidak flagged.

Jangan mengembalikan `null` tanpa status karena caller perlu membedakan
`disabled`, `short text`, dan `invalid metrics`.

---

## 8. Algoritma Anomaly Score Versi 1

Score berada pada rentang `0..100`. Score tinggi berarti lebih berbeda dari
baseline, bukan berarti kecurangan telah terbukti.

### Prasyarat

- fitur global dan ujian aktif;
- jawaban berupa string;
- panjang jawaban memenuhi threshold;
- `is_analyzed = true`;
- metrics lolos validasi;
- baseline memiliki minimal `baseline_min_samples`.

Tanpa baseline yang cukup, status adalah `insufficient_baseline` dan score
adalah null. Sistem tidak boleh melakukan flag hanya karena siswa belum punya
baseline.

### Komponen awal

Versi pertama menggunakan tiga komponen yang dapat diuji dan dijelaskan:

```text
dwell_score      = normalized_deviation(avg_dwell_time_ms, baseline.avg_dwell_time_ms)
flight_score     = normalized_deviation(avg_flight_time_ms, baseline.avg_flight_time_ms)
correction_score = normalized_deviation(correction_ratio, baseline.avg_correction_ratio)

score = clamp(
    0.40 * dwell_score +
    0.35 * flight_score +
    0.25 * correction_score,
    0,
    100
)
```

`long_pauses_count`, pause positions, dan WPM disimpan sejak awal tetapi tidak
menjadi penentu flag sampai definisi statistik dan data uji mencukupi.

Reason code contoh:

- `dwell_deviation`
- `flight_deviation`
- `correction_deviation`
- `multiple_deviations`
- `short_text`
- `insufficient_baseline`
- `invalid_metrics`

Flag dilakukan jika `score >= anomaly_threshold_score`. Threshold ini harus
ditampilkan sebagai konfigurasi, bukan angka hard-coded di controller.

---

## 9. API Response dan Dashboard

`ExamResource` harus menampilkan setting efektif ujian:

```json
{
  "enable_keystroke_analytics": true,
  "min_char_keystroke_threshold": 150
}
```

Resource detail untuk guru/admin dapat menampilkan:

```json
{
  "integrity": {
    "status": "analyzed",
    "anomaly_score": 28.5,
    "is_flagged": false,
    "reason_code": null,
    "analyzed_at": "2026-09-09T12:04:25Z"
  }
}
```

Label UI:

- `disabled`, `bypassed_short_text`, `missing_metrics`,
  `insufficient_baseline`: abu-abu, analisis tidak tersedia;
- `analyzed` dengan score di bawah threshold: hijau, pola tidak mencurigakan;
- `analyzed` dengan score di atas threshold: merah, perlu ditinjau;
- `invalid_metrics`: kuning, data tidak dapat dipercaya.

Endpoint siswa tidak boleh membocorkan detail baseline atau formula scoring.

---

## 10. Keamanan, Privasi, dan Integritas Data

- Otorisasi tetap mengikuti session user; jangan percaya `user_id` dari request.
- Validasi `question_id` terhadap session aktif.
- Batasi ukuran request dan jumlah elemen `pause_positions`.
- Terapkan batas numeric untuk mencegah overflow atau score palsu.
- Jangan menyimpan raw keystroke events, karakter tombol, clipboard, atau
  audio/video.
- Log akses dashboard mengikuti authorization guru/admin.
- Tambahkan rate limit khusus answer jika payload metrics meningkatkan biaya.
- Analisis bersifat advisory dan harus memiliki penjelasan yang dapat diaudit.
- Pertimbangkan kebijakan retensi untuk `exam_keystroke_logs` dan baseline.

---

## 11. Rencana Implementasi Bertahap

### Tahap 0 - Kontrak dan keputusan

- Bekukan nama field, status, reason code, dan versi payload.
- Sepakati threshold awal dan kebijakan retensi.
- Pastikan frontend membaca field dari `ExamResource`.

### Tahap 1 - Konfigurasi dan migration

- Buat `config/cbt.php`.
- Tambahkan environment variables.
- Tambahkan dua kolom pada `exams`.
- Tambahkan request validation, model casts, fillable, dan resource.
- Buat model serta migration baseline dan log.

### Tahap 2 - Service dan integrasi answer

- Buat DTO/result object untuk status analisis.
- Buat validator metrics.
- Implementasikan `KeystrokeAnalysisService`.
- Integrasikan ke `saveAnswer()` tanpa mengubah scoring yang sudah ada.
- Pastikan kegagalan analisis tidak menggagalkan penyimpanan jawaban.

### Tahap 3 - Frontend

- Buat hook `useKeystrokeAnalytics`.
- Aktifkan hanya untuk input teks dan setting ujian yang aktif.
- Kirim metrics agregat saat autosave/answer.
- Reset buffer setelah server menerima jawaban.

### Tahap 4 - Dashboard dan operasional

- Tambahkan filter jawaban flagged.
- Tampilkan score, status, dan reason code.
- Tambahkan observability untuk jumlah invalid payload dan bypass.
- Dokumentasikan worker/queue jika analisis dipindahkan asynchronous.

### Tahap 5 - Pengujian dan rollout

- Jalankan migration pada staging.
- Aktifkan global switch secara bertahap.
- Bandingkan false positive sebelum menaikkan cakupan metrics.
- Sediakan rollback dengan mematikan `CBT_KEYSTROKE_ENABLED`.

---

## 12. Acceptance Criteria

Implementasi dianggap siap jika:

1. Fitur dapat dimatikan global tanpa migration rollback.
2. Fitur dapat dimatikan per ujian dan setting muncul pada payload exam.
3. Jawaban pendek tidak diberi anomaly score dan memiliki status bypass.
4. Jawaban tanpa atau dengan metrics invalid tetap dapat disimpan.
5. Detail jawaban selalu terikat pada session dan user yang benar.
6. Baseline belum cukup tidak menghasilkan flag otomatis.
7. Log memiliki foreign key ULID dan tidak menyimpan raw keystroke.
8. Score selalu berada pada rentang `0..100` atau null saat tidak dianalisis.
9. Endpoint `violation` tidak dipicu oleh anomaly score.
10. Guru/admin dapat membedakan normal, flagged, bypass, dan invalid.
11. Migration, validation, service, endpoint, dan resource memiliki test.
12. `php artisan test` dan pemeriksaan lint/type yang sudah ada tetap lulus.

---

## 13. Catatan Evolusi

Versi pertama sengaja konservatif. Setelah tersedia data staging yang cukup,
komponen pause pattern, distribusi jeda, WPM, serta model baseline yang lebih
kuat dapat ditambahkan dengan menaikkan `schema_version`. Perubahan formula
harus menyimpan versi algoritma pada log agar hasil lama tetap dapat
diinterpretasikan.
