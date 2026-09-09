<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExamTimerTypeEnum;
use App\Enums\ExamTypeEnum;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

final class Exam extends Model
{
    /** @use HasFactory<\Database\Factories\ExamFactory> */
    use HasFactory, HasUlids, LogsActivity, SoftDeletes;

    protected $fillable = [
        'academic_year_id',
        'subject_id',
        'user_id',          // Guru yang membuat ujian
        'question_bank_id', // Bank soal yang digunakan (opsional)
        'title',
        'type',        // Tipe ujian (Harian, UTS, UAS, dll.)
        'duration',         // Durasi ujian dalam menit
        'token',            // Token ujian
        'is_token_visible', // Status visibilitas token
        'is_published',     // Status ujian: draft/terbit
        'is_randomized_question',    // Apakah urutan soal diacak
        'is_randomized_answer', // Apakah urutan jawaban diacak
        'is_show_result', // Apakah hasil ditampilkan setelah selesai
        'is_visible_hint', // Apakah hint ditampilkan
        'max_attempts',     // Jumlah maksimal upaya siswa (null = unlimited)
        'timer_type',       // Jenis timer: strict/flexible
        'passing_score',    // Nilai minimum kelulusan
        'start_time',       // Waktu mulai ujian
        'end_time',         // Waktu berakhir ujian
        'is_paste_allowed', // Apakah ujian mengizinkan salin-tempel
        'is_open_other_apps_allowed', // Apakah siswa diizinkan membuka aplikasi/halaman lain
        'enable_keystroke_analytics',
        'min_char_keystroke_threshold',
    ];

    protected $casts = [
        'type' => ExamTypeEnum::class,
        'duration' => 'integer',
        'is_token_visible' => 'boolean',
        'is_published' => 'boolean',
        'is_randomized_question' => 'boolean',
        'is_randomized_answer' => 'boolean',
        'is_show_result' => 'boolean',
        'is_visible_hint' => 'boolean',
        'max_attempts' => 'integer',
        'timer_type' => ExamTimerTypeEnum::class,
        'start_time' => 'datetime',
        'end_time' => 'datetime',
        'is_paste_allowed' => 'boolean',
        'is_open_other_apps_allowed' => 'boolean',
        'enable_keystroke_analytics' => 'boolean',
        'min_char_keystroke_threshold' => 'integer',
    ];

    public function academicYear()
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function questionBank()
    {
        return $this->belongsTo(QuestionBank::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function examResults()
    {
        return $this->hasMany(ExamResult::class);
    }

    public function examQuestions()
    {
        return $this->hasMany(ExamQuestion::class);
    }

    public function examReadingMaterials()
    {
        return $this->hasMany(ExamReadingMaterial::class);
    }

    public function examSessions()
    {
        return $this->hasMany(ExamSession::class);
    }

    public function classrooms()
    {
        return $this->belongsToMany(Classroom::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['title', 'type', 'is_published', 'duration', 'passing_score', 'start_time', 'end_time'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->setDescriptionForEvent(fn (string $eventName) => "Exam has been {$eventName}");
    }

    public function getIsGlobalKeystrokeAnalyticsEnabledAttribute(): bool
    {
        return (bool) config('cbt.keystroke_analytics.enabled', true)
            && (bool) $this->enable_keystroke_analytics;
    }

    public function getEffectiveKeystrokeThresholdAttribute(): int
    {
        $threshold = $this->min_char_keystroke_threshold;

        if (! is_int($threshold) || $threshold < 50 || $threshold > 5000) {
            return (int) config('cbt.keystroke_analytics.min_char_threshold', 150);
        }

        return $threshold;
    }

    /**
     * Scope a query to only include exams belonging to the authenticated user,
     * unless the user is an admin, in which case all exams are included.
     */
    public function scopeForUser($query)
    {
        $user = auth()->user();

        if ($user && ! $user->isAdmin()) {
            return $query->where('user_id', $user->id);
        }

        return $query;
    }

    /**
     * Scope a query to only include exams available to the student based on their classroom.
     */
    public function scopeForStudent($query, $user = null)
    {
        $user = $user ?: auth()->user();

        if (! $user) {
            return $query;
        }

        return $query->whereHas('classrooms.students', function ($q) use ($user) {
            $q->where('users.id', $user->id);
        });
    }
}
