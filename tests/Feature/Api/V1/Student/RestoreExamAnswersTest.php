<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Student;

use App\Enums\QuestionTypeEnum;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\ExamResultDetail;
use App\Models\ExamSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

final class RestoreExamAnswersTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_restore_answers_from_their_completed_exam_backup(): void
    {
        Bus::fake();

        $student = User::factory()->student()->create();
        $exam = Exam::factory()->create();
        $question = ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'question_type' => QuestionTypeEnum::MULTIPLE_CHOICE,
            'key_answer' => ['answer' => 'A'],
            'score_value' => 10,
        ]);
        $session = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'is_finished' => true,
            'total_score' => 0,
        ]);
        $detail = ExamResultDetail::factory()->create([
            'exam_session_id' => $session->id,
            'exam_question_id' => $question->id,
            'student_answer' => null,
            'score_earned' => 0,
        ]);

        $response = $this->actingAs($student, 'sanctum')->post(
            route('api.v1.student.exams.restore-answers'),
            ['file' => $this->backupFile([
                'examId' => $exam->id,
                'examSessionId' => $session->id,
                'studentId' => $student->id,
                'questions' => [[
                    'questionId' => $detail->id,
                    'examQuestionId' => $question->id,
                    'studentAnswer' => 'A',
                    'isFlagged' => false,
                ]],
            ])]
        );

        $response->assertOk()
            ->assertJsonPath('data.examSessionId', $session->id)
            ->assertJsonPath('data.restoredCount', 1)
            ->assertJsonPath('data.newTotalScore', 10);

        $this->assertSame('A', $detail->fresh()->student_answer);
        $this->assertSame(10.0, (float) $session->fresh()->total_score);
        Bus::assertDispatched(\App\Jobs\CalculateExamScoreJob::class);
    }

    public function test_student_can_restore_answers_before_finishing_the_exam(): void
    {
        Bus::fake();

        $student = User::factory()->student()->create();
        $exam = Exam::factory()->create();
        $question = ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'question_type' => QuestionTypeEnum::MULTIPLE_CHOICE,
            'key_answer' => ['answer' => 'A'],
            'score_value' => 10,
        ]);
        $session = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'is_finished' => false,
            'total_score' => 0,
        ]);
        $detail = ExamResultDetail::factory()->create([
            'exam_session_id' => $session->id,
            'exam_question_id' => $question->id,
            'student_answer' => null,
            'score_earned' => 0,
        ]);

        $response = $this->actingAs($student, 'sanctum')->post(
            route('api.v1.student.exams.restore-answers'),
            ['file' => $this->backupFile([
                'examId' => $exam->id,
                'examSessionId' => $session->id,
                'studentId' => $student->id,
                'questions' => [[
                    'questionId' => $detail->id,
                    'examQuestionId' => $question->id,
                    'studentAnswer' => 'A',
                    'isFlagged' => false,
                ]],
            ])]
        );

        $response->assertOk()
            ->assertJsonPath('data.examSessionId', $session->id)
            ->assertJsonPath('data.restoredCount', 1)
            ->assertJsonPath('data.newTotalScore', 10);

        $this->assertSame('A', $detail->fresh()->student_answer);
        $this->assertSame(10.0, (float) $session->fresh()->total_score);
        $this->assertFalse($session->fresh()->is_finished);
        Bus::assertNotDispatched(\App\Jobs\CalculateExamScoreJob::class);
    }

    public function test_student_cannot_restore_another_students_backup_or_session(): void
    {
        $student = User::factory()->student()->create();
        $otherStudent = User::factory()->student()->create();
        $exam = Exam::factory()->create();
        $question = ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'question_type' => QuestionTypeEnum::MULTIPLE_CHOICE,
            'key_answer' => ['answer' => 'A'],
            'score_value' => 10,
        ]);
        $otherSession = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $otherStudent->id,
            'is_finished' => true,
        ]);
        $otherDetail = ExamResultDetail::factory()->create([
            'exam_session_id' => $otherSession->id,
            'exam_question_id' => $question->id,
            'student_answer' => 'B',
        ]);

        $backup = [
            'examId' => $exam->id,
            'examSessionId' => $otherSession->id,
            'studentId' => $otherStudent->id,
            'questions' => [[
                'questionId' => $otherDetail->id,
                'examQuestionId' => $question->id,
                'studentAnswer' => 'A',
                'isFlagged' => false,
            ]],
        ];

        $foreignBackupResponse = $this->actingAs($student, 'sanctum')->post(
            route('api.v1.student.exams.restore-answers'),
            ['file' => $this->backupFile($backup)]
        );
        $foreignBackupResponse->assertForbidden();

        $backup['studentId'] = $student->id;
        $spoofedIdentityResponse = $this->actingAs($student, 'sanctum')->post(
            route('api.v1.student.exams.restore-answers'),
            ['file' => $this->backupFile($backup)]
        );
        $spoofedIdentityResponse->assertNotFound();

        $this->assertSame('B', $otherDetail->fresh()->student_answer);
    }

    public function test_non_student_cannot_use_the_student_restore_endpoint(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->post(route('api.v1.student.exams.restore-answers'))
            ->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $backup
     */
    private function backupFile(array $backup): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'exam-backup.json',
            json_encode($backup, JSON_THROW_ON_ERROR)
        );
    }
}
