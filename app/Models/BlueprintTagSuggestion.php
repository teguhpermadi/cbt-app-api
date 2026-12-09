<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BlueprintTagSuggestion extends Model
{
    use HasUlids;

    protected $fillable = [
        'question_bank_blueprint_id',
        'question_id',
        'matched_subtopic',
        'matched_indicator',
        'confidence',
        'reason',
        'reviewed_tag',
        'selected',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(BlueprintTagRun::class, 'question_bank_blueprint_id');
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    protected function casts(): array
    {
        return [
            'confidence' => 'integer',
            'selected' => 'boolean',
        ];
    }
}
