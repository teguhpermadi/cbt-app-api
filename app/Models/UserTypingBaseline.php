<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class UserTypingBaseline extends Model
{
    protected $fillable = [
        'user_id',
        'avg_dwell_time_ms',
        'avg_flight_time_ms',
        'avg_correction_ratio',
        'sample_count',
        'last_sample_at',
    ];

    protected $casts = [
        'avg_dwell_time_ms' => 'float',
        'avg_flight_time_ms' => 'float',
        'avg_correction_ratio' => 'float',
        'sample_count' => 'integer',
        'last_sample_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
