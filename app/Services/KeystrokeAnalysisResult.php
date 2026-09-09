<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Carbon;

final readonly class KeystrokeAnalysisResult
{
    public function __construct(
        public string $status,
        public ?float $anomalyScore,
        public bool $isFlagged,
        public ?string $reasonCode,
        public ?Carbon $analyzedAt,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toMetadata(): array
    {
        return [
            'status' => $this->status,
            'anomaly_score' => $this->anomalyScore,
            'is_flagged' => $this->isFlagged,
            'reason_code' => $this->reasonCode,
            'analyzed_at' => $this->analyzedAt?->toIso8601String(),
        ];
    }
}
