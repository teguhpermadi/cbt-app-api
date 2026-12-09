<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class BlueprintTagRun extends Model
{
    use HasUlids;

    protected $fillable = [
        'question_bank_id',
        'user_id',
        'source_filename',
        'markdown',
        'blueprint_rows',
        'status',
        'total_questions',
        'processed_questions',
        'failed_questions',
        'failure_message',
        'started_at',
        'completed_at',
    ];

    public function questionBank(): BelongsTo
    {
        return $this->belongsTo(QuestionBank::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function suggestions(): HasMany
    {
        return $this->hasMany(BlueprintTagSuggestion::class, 'question_bank_blueprint_id');
    }

    protected function casts(): array
    {
        return [
            'blueprint_rows' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
