<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\QuestionTypeEnum;
use App\Models\Exam;
use App\Models\ExamKeystrokeLog;
use App\Models\ExamQuestion;
use App\Models\ExamResultDetail;
use App\Models\ExamSession;
use App\Models\UserTypingBaseline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;
use UnexpectedValueException;

final class KeystrokeAnalysisService
{
    private const SCHEMA_VERSION = 1;

    /**
     * @param  string|array<mixed>|null  $answer
     * @param  array<string, mixed>|null  $metrics
     */
    public function analyze(
        ExamSession $session,
        ExamResultDetail $detail,
        string|array|null $answer,
        ?array $metrics,
    ): KeystrokeAnalysisResult {
        $now = now();
        $text = $this->extractText($answer);
        $exam = Exam::query()->findOrFail($session->exam_id);
        $question = ExamQuestion::query()->findOrFail($detail->exam_question_id);
        $enabled = (bool) config('cbt.keystroke_analytics.enabled', true)
            && (bool) $exam->enable_keystroke_analytics;

        if (! $enabled || $text === null || ! $this->isTextQuestion($question->question_type)) {
            return $this->persist($session, $detail, $text === null ? 0 : mb_strlen($text), null, 'disabled', false, null, $now, null);
        }

        $answerLength = mb_strlen($text);
        if ($answerLength < $exam->effective_keystroke_threshold) {
            return $this->persist(
                $session,
                $detail,
                $answerLength,
                null,
                'bypassed_short_text',
                false,
                'short_text',
                $now,
                null
            );
        }

        $normalized = $this->validateAndNormalizeMetrics($metrics, $answerLength);
        if ($normalized === null) {
            return $this->persist(
                $session,
                $detail,
                $answerLength,
                null,
                $metrics === null ? 'missing_metrics' : 'invalid_metrics',
                false,
                $metrics === null ? 'missing_metrics' : 'invalid_metrics',
                $now,
                null
            );
        }

        $baseline = UserTypingBaseline::query()->where('user_id', $session->user_id)->first();
        $minimumSamples = $this->configInt('cbt.keystroke_analytics.baseline_min_samples', 3);
        if ($baseline === null || $baseline->sample_count < $minimumSamples) {
            $result = $this->persist(
                $session,
                $detail,
                $answerLength,
                null,
                'insufficient_baseline',
                false,
                'insufficient_baseline',
                $now,
                $normalized
            );
            $this->updateBaseline($session->user_id, $normalized);

            return $result;
        }

        $score = $this->score($normalized, $baseline);
        $isFlagged = $score >= $this->configFloat('cbt.keystroke_analytics.anomaly_threshold_score', 50);
        $reasonCode = $isFlagged ? $this->reasonCode($normalized, $baseline) : null;
        $result = $this->persist(
            $session,
            $detail,
            $answerLength,
            $score,
            'analyzed',
            $isFlagged,
            $reasonCode,
            $now,
            $normalized
        );

        if (! $isFlagged) {
            $this->updateBaseline($session->user_id, $normalized);
        }

        return $result;
    }

    /**
     * @param  string|array<mixed>|null  $answer
     */
    private function extractText(string|array|null $answer): ?string
    {
        if (is_string($answer)) {
            return $answer;
        }

        if (! is_array($answer)) {
            return null;
        }

        foreach (['answer', 'text', 'value'] as $key) {
            if (isset($answer[$key]) && is_string($answer[$key])) {
                return $answer[$key];
            }
        }

        return null;
    }

    private function isTextQuestion(?QuestionTypeEnum $questionType): bool
    {
        return in_array($questionType, [
            QuestionTypeEnum::SHORT_ANSWER,
            QuestionTypeEnum::ESSAY,
            QuestionTypeEnum::ARABIC_RESPONSE,
            QuestionTypeEnum::JAVANESE_RESPONSE,
        ], true);
    }

    /**
     * @param  array<string, mixed>|null  $metrics
     * @return array<string, mixed>|null
     */
    private function validateAndNormalizeMetrics(?array $metrics, int $answerLength): ?array
    {
        if ($metrics === null || (($metrics['schema_version'] ?? null) !== self::SCHEMA_VERSION)) {
            return null;
        }

        if (($metrics['is_analyzed'] ?? false) !== true) {
            return null;
        }

        $numericBounds = [
            'total_keystrokes' => [0, 100000, true],
            'avg_dwell_time_ms' => [0, 10000, false],
            'avg_flight_time_ms' => [0, 10000, false],
            'backspace_count' => [0, 100000, true],
            'delete_count' => [0, 100000, true],
            'correction_ratio' => [0, 1, false],
            'long_pauses_count' => [0, 100000, true],
            'wpm_estimated' => [0, 300, false],
            'capture_duration_ms' => [0, 86400000, false],
        ];

        $normalized = [
            'schema_version' => self::SCHEMA_VERSION,
            'is_analyzed' => true,
        ];

        foreach ($numericBounds as $key => [$min, $max, $integer]) {
            $value = $metrics[$key] ?? null;
            if ($key === 'wpm_estimated' && $value === null) {
                $normalized[$key] = null;
                continue;
            }
            if (! is_int($value) && ! is_float($value)) {
                return null;
            }
            $numericValue = (float) $value;
            if (! is_finite($numericValue) || $numericValue < $min || $numericValue > $max) {
                return null;
            }
            if ($integer && ! is_int($value)) {
                return null;
            }
            $normalized[$key] = $integer ? (int) $value : $numericValue;
        }

        $pausePositions = $metrics['pause_positions'] ?? [];
        if (! is_array($pausePositions) || count($pausePositions) > 100) {
            return null;
        }
        foreach ($pausePositions as $position) {
            if (! is_int($position) || $position < 0 || $position > $answerLength) {
                return null;
            }
        }
        $normalized['pause_positions'] = array_values($pausePositions);

        if (isset($metrics['capture_started_at'])) {
            $captureStartedAt = $metrics['capture_started_at'];
            if (! is_string($captureStartedAt)) {
                return null;
            }
            try {
                Carbon::parse($captureStartedAt);
            } catch (Throwable) {
                return null;
            }
            $normalized['capture_started_at'] = $captureStartedAt;
        }

        $payload = json_encode($normalized, JSON_THROW_ON_ERROR);
        if (mb_strlen($payload) > $this->configInt('cbt.keystroke_analytics.max_payload_bytes', 16384)) {
            return null;
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function score(array $metrics, UserTypingBaseline $baseline): float
    {
        $dwell = $this->normalizedDeviation($this->metric($metrics, 'avg_dwell_time_ms'), (float) $baseline->avg_dwell_time_ms);
        $flight = $this->normalizedDeviation($this->metric($metrics, 'avg_flight_time_ms'), (float) $baseline->avg_flight_time_ms);
        $correction = $this->normalizedDeviation($this->metric($metrics, 'correction_ratio'), (float) $baseline->avg_correction_ratio);

        return round(max(0, min(100, 0.40 * $dwell + 0.35 * $flight + 0.25 * $correction)), 2);
    }

    private function normalizedDeviation(float $value, float $baseline): float
    {
        return min(100, abs($value - $baseline) / max(abs($baseline), 1) * 100);
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function reasonCode(array $metrics, UserTypingBaseline $baseline): string
    {
        $deviations = [
            'dwell_deviation' => $this->normalizedDeviation($this->metric($metrics, 'avg_dwell_time_ms'), (float) $baseline->avg_dwell_time_ms),
            'flight_deviation' => $this->normalizedDeviation($this->metric($metrics, 'avg_flight_time_ms'), (float) $baseline->avg_flight_time_ms),
            'correction_deviation' => $this->normalizedDeviation($this->metric($metrics, 'correction_ratio'), (float) $baseline->avg_correction_ratio),
        ];

        arsort($deviations);

        return (string) array_key_first($deviations);
    }

    /**
     * @param  array<string, mixed>|null  $metrics
     */
    private function persist(
        ExamSession $session,
        ExamResultDetail $detail,
        int $answerLength,
        ?float $score,
        string $status,
        bool $isFlagged,
        ?string $reasonCode,
        Carbon $analyzedAt,
        ?array $metrics,
    ): KeystrokeAnalysisResult {
        $result = new KeystrokeAnalysisResult($status, $score, $isFlagged, $reasonCode, $analyzedAt);
        $metadata = $detail->metadata ?? [];
        $metadata['anti_cheating'] = $result->toMetadata();
        $detail->metadata = $metadata;
        $detail->save();

        ExamKeystrokeLog::query()->updateOrCreate(
            ['exam_result_detail_id' => $detail->id],
            [
                'exam_session_id' => $session->id,
                'exam_question_id' => $detail->exam_question_id,
                'answer_length' => $answerLength,
                'metrics_payload' => $metrics,
                'anomaly_score' => $score,
                'is_flagged' => $isFlagged,
                'status' => $status,
                'reason_code' => $reasonCode,
                'analyzed_at' => $analyzedAt,
            ]
        );

        return $result;
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function updateBaseline(string $userId, array $metrics): void
    {
        DB::transaction(function () use ($userId, $metrics): void {
            $baseline = UserTypingBaseline::query()->lockForUpdate()->firstOrCreate(
                ['user_id' => $userId],
                [
                    'avg_dwell_time_ms' => 0,
                    'avg_flight_time_ms' => 0,
                    'avg_correction_ratio' => 0,
                    'sample_count' => 0,
                ]
            );
            $count = $baseline->sample_count;
            $baseline->avg_dwell_time_ms = (($baseline->avg_dwell_time_ms * $count) + $this->metric($metrics, 'avg_dwell_time_ms')) / ($count + 1);
            $baseline->avg_flight_time_ms = (($baseline->avg_flight_time_ms * $count) + $this->metric($metrics, 'avg_flight_time_ms')) / ($count + 1);
            $baseline->avg_correction_ratio = (($baseline->avg_correction_ratio * $count) + $this->metric($metrics, 'correction_ratio')) / ($count + 1);
            $baseline->sample_count = $count + 1;
            $baseline->last_sample_at = now();
            $baseline->save();
        });
    }

    private function configInt(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_int($value) ? $value : $default;
    }

    private function configFloat(string $key, float $default): float
    {
        $value = config($key, $default);

        return is_int($value) || is_float($value) ? (float) $value : $default;
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function metric(array $metrics, string $key): float
    {
        $value = $metrics[$key] ?? null;

        if (! is_int($value) && ! is_float($value)) {
            throw new UnexpectedValueException("Validated metric [{$key}] is missing.");
        }

        return (float) $value;
    }
}
