<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\QuestionTypeEnum;
use App\Models\Exam;
use App\Models\ExamKeystrokeLog;
use App\Models\ExamQuestion;
use App\Models\ExamResultDetail;
use App\Models\ExamSession;
use App\Models\User;
use App\Models\UserTypingBaseline;
use App\Services\KeystrokeAnalysisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class KeystrokeAnalysisServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_short_text_is_bypassed_without_metrics(): void
    {
        [$session, $detail] = $this->makeAnswerContext();

        $result = app(KeystrokeAnalysisService::class)->analyze(
            $session,
            $detail,
            'short answer',
            null
        );

        $this->assertSame('bypassed_short_text', $result->status);
        $this->assertNull($result->anomalyScore);
        $this->assertDatabaseHas('exam_keystroke_logs', [
            'exam_result_detail_id' => $detail->id,
            'status' => 'bypassed_short_text',
        ]);
    }

    public function test_valid_metrics_build_baseline_then_analyze_without_raw_keys(): void
    {
        [$session, $detail] = $this->makeAnswerContext();
        $service = app(KeystrokeAnalysisService::class);
        $metrics = $this->metrics();

        for ($sample = 0; $sample < 3; $sample++) {
            $service->analyze($session, $detail, str_repeat('a', 160), $metrics);
        }

        $result = $service->analyze(
            $session,
            $detail,
            str_repeat('a', 160),
            array_merge($metrics, [
                'avg_dwell_time_ms' => 1000,
                'avg_flight_time_ms' => 1000,
            ])
        );

        $this->assertSame('analyzed', $result->status);
        $this->assertNotNull($result->anomalyScore);
        $this->assertGreaterThanOrEqual(0, $result->anomalyScore);
        $this->assertLessThanOrEqual(100, $result->anomalyScore);
        $this->assertSame(3, UserTypingBaseline::firstOrFail()->sample_count);
        $this->assertSame(
            null,
            ExamKeystrokeLog::firstOrFail()->metrics_payload['key'] ?? null
        );
    }

    public function test_invalid_metrics_do_not_prevent_result_metadata_from_being_saved(): void
    {
        [$session, $detail] = $this->makeAnswerContext();

        $result = app(KeystrokeAnalysisService::class)->analyze(
            $session,
            $detail,
            str_repeat('a', 160),
            [
                'schema_version' => 1,
                'is_analyzed' => true,
                'total_keystrokes' => INF,
            ]
        );

        $this->assertSame('invalid_metrics', $result->status);
        $this->assertSame('invalid_metrics', $detail->fresh()->metadata['anti_cheating']['status']);
    }

    public function test_disabled_analytics_does_not_store_metrics_payload(): void
    {
        [$session, $detail] = $this->makeAnswerContext();
        $detail->examSession->exam->update(['enable_keystroke_analytics' => false]);

        $result = app(KeystrokeAnalysisService::class)->analyze(
            $session,
            $detail,
            str_repeat('a', 160),
            $this->metrics()
        );

        $this->assertSame('disabled', $result->status);
        $this->assertNull(ExamKeystrokeLog::firstOrFail()->metrics_payload);
    }

    /**
     * @return array{0: ExamSession, 1: ExamResultDetail}
     */
    private function makeAnswerContext(): array
    {
        $exam = Exam::factory()->create([
            'enable_keystroke_analytics' => true,
            'min_char_keystroke_threshold' => 150,
        ]);
        $question = ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'question_type' => QuestionTypeEnum::ESSAY,
        ]);
        $user = User::factory()->create();
        $session = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $user->id,
        ]);
        $detail = ExamResultDetail::factory()->create([
            'exam_session_id' => $session->id,
            'exam_question_id' => $question->id,
        ]);

        return [$session->load('exam'), $detail];
    }

    /**
     * @return array<string, int|float|bool|array<int, int>>
     */
    private function metrics(): array
    {
        return [
            'schema_version' => 1,
            'is_analyzed' => true,
            'total_keystrokes' => 160,
            'avg_dwell_time_ms' => 80.0,
            'avg_flight_time_ms' => 140.0,
            'backspace_count' => 1,
            'delete_count' => 0,
            'correction_ratio' => 0.01,
            'long_pauses_count' => 1,
            'pause_positions' => [12],
            'wpm_estimated' => 42.0,
            'capture_duration_ms' => 10000,
        ];
    }
}
