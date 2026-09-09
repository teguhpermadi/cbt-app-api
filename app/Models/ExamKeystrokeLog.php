<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ExamKeystrokeLog extends Model
{
    protected $fillable = [
        'exam_session_id',
        'exam_result_detail_id',
        'exam_question_id',
        'answer_length',
        'metrics_payload',
        'anomaly_score',
        'is_flagged',
        'status',
        'reason_code',
        'analyzed_at',
    ];

    protected $casts = [
        'metrics_payload' => 'array',
        'anomaly_score' => 'float',
        'is_flagged' => 'boolean',
        'analyzed_at' => 'datetime',
    ];

    public function examSession(): BelongsTo
    {
        return $this->belongsTo(ExamSession::class);
    }

    public function examResultDetail(): BelongsTo
    {
        return $this->belongsTo(ExamResultDetail::class);
    }

    public function examQuestion(): BelongsTo
    {
        return $this->belongsTo(ExamQuestion::class);
    }
}
