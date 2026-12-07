<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\QuestionTypeEnum;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\ExamResultDetail;
use App\Models\ExamSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

final class BackupControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_restore_finds_the_matching_finished_session_instead_of_the_first_session(): void
    {
        $exam = Exam::factory()->create();
        $student = User::factory()->student()->create();
        $question = $this->createQuestion($exam);

        $otherSession = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'is_finished' => true,
        ]);
        ExamResultDetail::factory()->create([
            'exam_session_id' => $otherSession->id,
            'exam_question_id' => $question->id,
            'question_number' => 1,
        ]);

        $backupSession = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'is_finished' => true,
            'total_score' => 0,
        ]);
        $detail = ExamResultDetail::factory()->create([
            'exam_session_id' => $backupSession->id,
            'exam_question_id' => $question->id,
            'question_number' => 1,
            'student_answer' => null,
            'score_earned' => 0,
        ]);

        $response = $this->restoreBackup([
            'examId' => $exam->id,
            'studentId' => $student->id,
            'questions' => [$this->backupQuestion($detail->id)],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.examSessionId', $backupSession->id)
            ->assertJsonPath('data.restoredCount', 1)
            ->assertJsonPath('data.skippedCount', 0)
            ->assertJsonPath('data.newTotalScore', 10);

        $this->assertSame('A', ExamResultDetail::findOrFail($detail->id)->student_answer);
        $this->assertTrue($backupSession->fresh()->is_finished);
        $this->assertSame(10.0, (float) $backupSession->fresh()->total_score);
    }

    public function test_restore_preserves_an_unfinished_exam_session(): void
    {
        $exam = Exam::factory()->create();
        $student = User::factory()->student()->create();
        $question = $this->createQuestion($exam);
        $session = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'is_finished' => false,
            'total_score' => 0,
        ]);
        $detail = ExamResultDetail::factory()->create([
            'exam_session_id' => $session->id,
            'exam_question_id' => $question->id,
            'question_number' => 1,
            'student_answer' => null,
            'score_earned' => 0,
        ]);

        $response = $this->restoreBackup([
            'examId' => $exam->id,
            'examSessionId' => $session->id,
            'studentId' => $student->id,
            'questions' => [$this->backupQuestion($detail->id)],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.examSessionId', $session->id)
            ->assertJsonPath('data.restoredCount', 1);

        $this->assertSame('A', $detail->fresh()->student_answer);
        $this->assertFalse($session->fresh()->is_finished);
    }

    public function test_restore_uses_question_position_only_when_type_and_content_match(): void
    {
        $exam = Exam::factory()->create();
        $student = User::factory()->student()->create();
        $question = $this->createQuestion($exam);
        $session = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'is_finished' => true,
        ]);
        $detail = ExamResultDetail::factory()->create([
            'exam_session_id' => $session->id,
            'exam_question_id' => $question->id,
            'question_number' => 1,
            'student_answer' => null,
            'score_earned' => 0,
        ]);

        $backupQuestion = $this->backupQuestion('stale-answer-detail-id');
        $response = $this->restoreBackup([
            'examId' => $exam->id,
            'studentId' => $student->id,
            'questions' => [$backupQuestion],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.restoredCount', 1)
            ->assertJsonPath('data.skippedCount', 0);

        $this->assertSame('A', ExamResultDetail::findOrFail($detail->id)->student_answer);
    }

    public function test_restore_matches_questions_by_content_when_session_order_has_changed(): void
    {
        $exam = Exam::factory()->create();
        $student = User::factory()->student()->create();
        $questionA = ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'question_type' => QuestionTypeEnum::MULTIPLE_CHOICE,
            'content' => '<p>Question A</p>',
            'key_answer' => ['answer' => 'A'],
            'score_value' => 10,
        ]);
        $questionB = ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'question_type' => QuestionTypeEnum::MULTIPLE_CHOICE,
            'content' => '<p>Question B</p>',
            'key_answer' => ['answer' => 'B'],
            'score_value' => 10,
        ]);
        $session = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'is_finished' => true,
        ]);
        $detailB = ExamResultDetail::factory()->create([
            'exam_session_id' => $session->id,
            'exam_question_id' => $questionB->id,
            'question_number' => 1,
            'student_answer' => null,
            'score_earned' => 0,
        ]);
        $detailA = ExamResultDetail::factory()->create([
            'exam_session_id' => $session->id,
            'exam_question_id' => $questionA->id,
            'question_number' => 2,
            'student_answer' => null,
            'score_earned' => 0,
        ]);

        $backupA = $this->backupQuestion('stale-question-a');
        $backupA['questionContent'] = '<p>Question A</p>';
        $backupB = $this->backupQuestion('stale-question-b');
        $backupB['index'] = 2;
        $backupB['questionContent'] = '<p>Question B</p>';
        $backupB['studentAnswer'] = 'B';

        $response = $this->restoreBackup([
            'examId' => $exam->id,
            'studentId' => $student->id,
            'questions' => [$backupA, $backupB],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.restoredCount', 2)
            ->assertJsonPath('data.skippedCount', 0);

        $this->assertSame('A', ExamResultDetail::findOrFail($detailA->id)->student_answer);
        $this->assertSame('B', ExamResultDetail::findOrFail($detailB->id)->student_answer);
    }

    public function test_restore_uses_session_and_exam_question_ids_from_new_backup_format(): void
    {
        $exam = Exam::factory()->create();
        $student = User::factory()->student()->create();
        $question = $this->createQuestion($exam);
        $otherSession = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'is_finished' => true,
        ]);
        $otherDetail = ExamResultDetail::factory()->create([
            'exam_session_id' => $otherSession->id,
            'exam_question_id' => $question->id,
            'question_number' => 1,
        ]);
        $targetSession = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'is_finished' => true,
        ]);
        $targetDetail = ExamResultDetail::factory()->create([
            'exam_session_id' => $targetSession->id,
            'exam_question_id' => $question->id,
            'question_number' => 1,
            'student_answer' => null,
            'score_earned' => 0,
        ]);

        $backupQuestion = $this->backupQuestion('stale-answer-detail-id');
        $backupQuestion['examQuestionId'] = $question->id;
        $backupQuestion['index'] = 99;
        $backupQuestion['questionContent'] = '<p>Content changed after export</p>';
        $response = $this->restoreBackup([
            'examId' => $exam->id,
            'examSessionId' => $targetSession->id,
            'studentId' => $student->id,
            'questions' => [$backupQuestion],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.examSessionId', $targetSession->id)
            ->assertJsonPath('data.restoredCount', 1);

        $this->assertSame('A', ExamResultDetail::findOrFail($targetDetail->id)->student_answer);
        $this->assertSame($otherDetail->student_answer, ExamResultDetail::findOrFail($otherDetail->id)->student_answer);
    }

    public function test_restore_recovers_a_soft_deleted_exam_session_with_its_original_id(): void
    {
        $exam = Exam::factory()->create();
        $student = User::factory()->student()->create();
        $question = $this->createQuestion($exam);
        $session = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'is_finished' => true,
        ]);
        $detail = ExamResultDetail::factory()->create([
            'exam_session_id' => $session->id,
            'exam_question_id' => $question->id,
            'question_number' => 1,
            'student_answer' => null,
            'score_earned' => 0,
        ]);
        $session->delete();

        $response = $this->restoreBackup([
            'examId' => $exam->id,
            'studentId' => $student->id,
            'questions' => [$this->backupQuestion($detail->id)],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.examSessionId', $session->id)
            ->assertJsonPath('data.restoredCount', 1);

        $this->assertNull(ExamSession::withTrashed()->findOrFail($session->id)->deleted_at);
        $this->assertSame('A', ExamResultDetail::findOrFail($detail->id)->student_answer);
    }

    public function test_restore_rejects_unmatched_backup_without_zeroing_the_existing_session_score(): void
    {
        $exam = Exam::factory()->create();
        $student = User::factory()->student()->create();
        $question = $this->createQuestion($exam);
        $session = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'is_finished' => true,
            'total_score' => 25,
        ]);
        ExamResultDetail::factory()->create([
            'exam_session_id' => $session->id,
            'exam_question_id' => $question->id,
            'question_number' => 1,
            'student_answer' => 'B',
            'score_earned' => 25,
        ]);

        $backupQuestion = $this->backupQuestion('unmatched-detail-id');
        $backupQuestion['questionContent'] = '<p>A different question</p>';
        $response = $this->restoreBackup([
            'examId' => $exam->id,
            'studentId' => $student->id,
            'questions' => [$backupQuestion],
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('success', false);
        $this->assertSame(25.0, (float) $session->fresh()->total_score);
    }

    private function createQuestion(Exam $exam): ExamQuestion
    {
        return ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'question_number' => 1,
            'content' => '<p>Question content for test</p>',
            'question_type' => QuestionTypeEnum::MULTIPLE_CHOICE,
            'key_answer' => ['answer' => 'A'],
            'score_value' => 10,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function backupQuestion(string $questionId): array
    {
        return [
            'index' => 1,
            'questionId' => $questionId,
            'questionType' => QuestionTypeEnum::MULTIPLE_CHOICE->value,
            'questionContent' => '<p>Question content for test</p>',
            'studentAnswer' => 'A',
            'isFlagged' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $backup
     */
    private function restoreBackup(array $backup): \Illuminate\Testing\TestResponse
    {
        $admin = User::factory()->admin()->create();

        return $this->actingAs($admin, 'sanctum')->post(
            route('api.v1.admin.backup.exam-answers.restore'),
            [
                'file' => UploadedFile::fake()->createWithContent(
                    'exam-backup.json',
                    json_encode($backup, JSON_THROW_ON_ERROR)
                ),
            ]
        );
    }
}
