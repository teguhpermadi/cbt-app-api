<?php

namespace Tests\Feature\Api\V1\Student;

use App\Enums\QuestionTypeEnum;
use App\Models\AcademicYear;
use App\Models\Classroom;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\ExamResultDetail;
use App\Models\ExamSession;
use App\Models\Question;
use App\Models\QuestionBank;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExamControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
    }

    public function test_student_can_list_available_exams_assigned_to_their_classroom()
    {
        // 1. Setup Student, Class, Subject
        $academicYear = AcademicYear::factory()->create();
        $student = User::factory()->student()->create();
        $classroom = Classroom::factory()->create(['academic_year_id' => $academicYear->id]);

        // Enroll student to classroom
        $classroom->students()->attach($student->id, ['academic_year_id' => $academicYear->id]);

        $subject = Subject::factory()->create(['classroom_id' => $classroom->id]);

        // 2. Create Exams
        $exam = Exam::factory()->create([
            'subject_id' => $subject->id,
            'is_published' => true,
        ]);

        // Exam from another class (Should not see)
        $otherClass = Classroom::factory()->create();
        $otherSubject = Subject::factory()->create(['classroom_id' => $otherClass->id]);
        $otherExam = Exam::factory()->create([
            'subject_id' => $otherSubject->id,
            'is_published' => true,
        ]);

        // 3. Act
        $response = $this->actingAs($student, 'sanctum')
            ->getJson(route('api.v1.student.exams.index'));

        // 4. Assert
        $response->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $exam->id);
    }

    public function test_student_can_start_exam_creates_session_and_snapshots()
    {
        $academicYear = AcademicYear::factory()->create();
        $student = User::factory()->student()->create();
        $classroom = Classroom::factory()->create();
        $classroom->students()->attach($student->id, ['academic_year_id' => $academicYear->id]);
        $subject = Subject::factory()->create(['classroom_id' => $classroom->id]);

        $exam = Exam::factory()->create([
            'subject_id' => $subject->id,
            'is_published' => true,
            'is_token_visible' => false,
            'start_time' => now()->subDay(),
            'end_time' => now()->addDay(),
            'duration' => 60,
        ]);

        // Create Questions for the exam (Assuming ExamQuestion directly or via QuestionBank?)
        // The implementation uses ExamQuestion::where('exam_id', ...)
        // So we need to seed ExamQuestions.
        $examQuestion = ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'question_type' => QuestionTypeEnum::MULTIPLE_CHOICE,
            'score_value' => 10,
        ]);

        $response = $this->actingAs($student, 'sanctum')
            ->postJson(route('api.v1.student.exams.start', $exam->id));

        $response->dump();

        $response->assertCreated();

        // Assert Session Created
        $this->assertDatabaseHas('exam_sessions', [
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'is_finished' => false,
        ]);

        // Assert Result Details (Snapshot) created
        $session = ExamSession::first();
        $this->assertDatabaseHas('exam_result_details', [
            'exam_session_id' => $session->id,
            'exam_question_id' => $examQuestion->id,
        ]);
    }

    public function test_student_can_take_exam_returns_current_session_data()
    {
        $academicYear = AcademicYear::factory()->create();
        $student = User::factory()->student()->create();
        $classroom = Classroom::factory()->create();
        $classroom->students()->attach($student->id, ['academic_year_id' => $academicYear->id]);
        $subject = Subject::factory()->create(['classroom_id' => $classroom->id]);

        $exam = Exam::factory()->create([
            'subject_id' => $subject->id,
            'is_published' => true,
            'is_token_visible' => false,
            'start_time' => now()->subDay(),
            'end_time' => now()->addDay(),
            'duration' => 60,
        ]);

        $examQuestion = ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'key_answer' => ['answer' => 'A'], // Should be hidden
        ]);

        // Manually start session
        $this->actingAs($student, 'sanctum')
            ->postJson(route('api.v1.student.exams.start', $exam->id));

        $response = $this->actingAs($student, 'sanctum')
            ->getJson(route('api.v1.student.exams.take', $exam->id));

        $response->assertOk()
            ->assertJsonStructure(['data' => ['exam', 'session', 'questions', 'remaining_seconds']])
            ->assertJsonPath('data.exam.id', $exam->id);

        // Assert key_answer hidden
        $questions = $response->json('data.questions');
        $this->assertArrayNotHasKey('key_answer', $questions[0]['exam_question']);
    }

    public function test_student_can_save_answer_auto_grading()
    {
        $academicYear = AcademicYear::factory()->create();
        $student = User::factory()->student()->create();
        $classroom = Classroom::factory()->create();
        $classroom->students()->attach($student->id, ['academic_year_id' => $academicYear->id]);
        $subject = Subject::factory()->create(['classroom_id' => $classroom->id]);

        $exam = Exam::factory()->create([
            'subject_id' => $subject->id,
            'is_published' => true,
            'is_token_visible' => false,
            'start_time' => now()->subDay(),
            'end_time' => now()->addDay(),
        ]);

        $examQuestion = ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'question_type' => QuestionTypeEnum::MULTIPLE_CHOICE, // Should use valid enum
            'key_answer' => ['answer' => 'A'],
            'score_value' => 10,
        ]);

        // Start Exam
        $this->actingAs($student, 'sanctum')->postJson(route('api.v1.student.exams.start', $exam->id));

        $session = ExamSession::first();
        $detail = ExamResultDetail::where('exam_session_id', $session->id)->first();

        // Submit Correct Answer
        $response = $this->actingAs($student, 'sanctum')
            ->postJson(route('api.v1.student.exams.answer', $exam->id), [
                'question_id' => $detail->id,
                'answer' => 'A',
            ]);

        $response->assertOk();

        // Check DB for update and scoring
        $this->assertDatabaseHas('exam_result_details', [
            'id' => $detail->id,
            'student_answer' => '"A"', // JSON encoded string/array? Casts handles it?
            // Eloquent casts array to JSON string in DB. "A" -> "\"A\"" if cast as array?
            // Or if we pass "A" to simple string column?
            // ExamResultDetail casts 'student_answer' => 'array'.
            // So if we pass "A", Laravel casts ["A"]? Or just "A"?
            // Let's check logic: Input string "A". Database stores JSON.
            // If cast is array, assigning string might fail or be cast to ["A"]?
            // Wait, if cast is array, we should pass array or it encodes whatever?
            // Usually we encode to json.
            'is_correct' => true,
            'score_earned' => 10,
        ]);
    }

    public function test_student_manual_retype_after_clear_resets_paste_metadata()
    {
        $academicYear = AcademicYear::factory()->create();
        $student = User::factory()->student()->create();
        $classroom = Classroom::factory()->create();
        $classroom->students()->attach($student->id, ['academic_year_id' => $academicYear->id]);
        $subject = Subject::factory()->create(['classroom_id' => $classroom->id]);

        $exam = Exam::factory()->create([
            'subject_id' => $subject->id,
            'is_published' => true,
            'is_token_visible' => false,
            'start_time' => now()->subDay(),
            'end_time' => now()->addDay(),
        ]);
        $exam->classrooms()->sync([$classroom->id]);

        ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'question_type' => QuestionTypeEnum::ESSAY,
            'score_value' => 10,
            'key_answer' => ['rubric' => 'Jawaban esai'],
        ]);

        $startResponse = $this->actingAs($student, 'sanctum')->postJson(route('api.v1.student.exams.start', $exam->id));
        dump($startResponse->json());

        $session = ExamSession::first();
        $this->assertNotNull($session);

        $detail = ExamResultDetail::where('exam_session_id', $session->id)->first();
        $this->assertNotNull($detail);

        $detail->update([
            'metadata' => [
                'is_pasted' => true,
                'paste_count' => 2,
                'last_pasted_at' => now()->subMinutes(2)->toISOString(),
            ],
        ]);

        $response = $this->actingAs($student, 'sanctum')
            ->postJson(route('api.v1.student.exams.answer', $exam->id), [
                'question_id' => $detail->id,
                'answer' => 'Saya menulis manual tanpa paste',
                'metadata' => [
                    'clear_paste_metadata' => true,
                    'tab_switches' => 0,
                ],
            ]);

        $response->assertOk();

        $detail->refresh();

        $this->assertSame(false, $detail->metadata['is_pasted'] ?? null);
        $this->assertSame(0, $detail->metadata['paste_count'] ?? null);
        $this->assertNull($detail->metadata['last_pasted_at'] ?? null);
    }

    public function test_student_violation_resets_exam_session_and_answers()
    {
        $academicYear = AcademicYear::factory()->create();
        $student = User::factory()->student()->create();
        $classroom = Classroom::factory()->create();
        $classroom->students()->attach($student->id, ['academic_year_id' => $academicYear->id]);
        $subject = Subject::factory()->create(['classroom_id' => $classroom->id]);

        $exam = Exam::factory()->create([
            'subject_id' => $subject->id,
            'is_published' => true,
            'is_token_visible' => false,
            'start_time' => now()->subDay(),
            'end_time' => now()->addDay(),
            'is_open_other_apps_allowed' => false,
        ]);
        $exam->classrooms()->sync([$classroom->id]);

        ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'question_type' => QuestionTypeEnum::MULTIPLE_CHOICE,
            'key_answer' => ['answer' => 'A'],
            'score_value' => 10,
        ]);

        $this->actingAs($student, 'sanctum')->postJson(route('api.v1.student.exams.start', $exam->id));

        $session = ExamSession::first();
        $detail = ExamResultDetail::where('exam_session_id', $session->id)->first();
        $detail->update([
            'student_answer' => 'A',
            'is_correct' => true,
            'score_earned' => 10,
        ]);

        $response = $this->actingAs($student, 'sanctum')
            ->postJson(route('api.v1.student.exams.violation', $exam->id));

        $response->assertOk();
        $this->assertSoftDeleted('exam_sessions', ['id' => $session->id]);
        $this->assertDatabaseMissing('exam_result_details', ['exam_session_id' => $session->id]);
    }

    public function test_student_can_finish_exam_calculates_score()
    {
        \Illuminate\Support\Facades\Bus::fake();

        $academicYear = AcademicYear::factory()->create();
        $student = User::factory()->student()->create();
        $classroom = Classroom::factory()->create();
        $classroom->students()->attach($student->id, ['academic_year_id' => $academicYear->id]);
        $subject = Subject::factory()->create(['classroom_id' => $classroom->id]);

        $exam = Exam::factory()->create([
            'subject_id' => $subject->id,
            'is_published' => true,
            'is_token_visible' => false,
            'start_time' => now()->subDay(),
            'end_time' => now()->addDay(),
            'passing_score' => 60,
        ]);

        $examQuestion = ExamQuestion::factory()->create([
            'exam_id' => $exam->id,
            'question_type' => QuestionTypeEnum::MULTIPLE_CHOICE,
            'key_answer' => ['answer' => 'A'],
            'score_value' => 100,
        ]);

        // Start
        $this->actingAs($student, 'sanctum')->postJson(route('api.v1.student.exams.start', $exam->id));
        $session = ExamSession::first();
        $detail = ExamResultDetail::first();
        $this->travelTo($session->start_time->copy()->addSeconds(125));

        // Answer Correctly
        $detail->update([
            'student_answer' => 'A',
            'is_correct' => true,
            'score_earned' => 100
        ]);

        // Finish
        $response = $this->actingAs($student, 'sanctum')
            ->postJson(route('api.v1.student.exams.finish', $exam->id));

        $response->assertOk()
            ->assertJsonPath('data.session.duration_taken', 125);

        // Check Job Dispatched
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\CalculateExamScoreJob::class);

        // Manually run the job logic to verify it works
        $job = new \App\Jobs\CalculateExamScoreJob($session);
        $job->handle();

        // Check Session Finished
        $this->assertDatabaseHas('exam_sessions', [
            'id' => $session->id,
            'is_finished' => true,
            'total_score' => 100,
            'duration_taken' => 125,
        ]);

        // Check Exam Result Created
        $this->assertDatabaseHas('exam_results', [
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'total_score' => 100,
            'is_passed' => true,
        ]);
    }

    public function test_student_can_take_exam_with_reading_material()
    {
        $academicYear = AcademicYear::factory()->create();
        $student = User::factory()->student()->create();
        $classroom = Classroom::factory()->create();
        $classroom->students()->attach($student->id, ['academic_year_id' => $academicYear->id]);
        $subject = Subject::factory()->create(['classroom_id' => $classroom->id]);

        $exam = Exam::factory()->create([
            'subject_id' => $subject->id,
            'is_published' => true,
            'is_token_visible' => false,
            'start_time' => now()->subDay(),
            'end_time' => now()->addDay(),
        ]);
        $exam->classrooms()->sync([$classroom->id]);

        // Create Reading Material
        $readingMaterial = \App\Models\ReadingMaterial::factory()->create([
            'title' => 'Sample Reading Material',
            'content' => 'Sample Content',
        ]);

        // Snapshot Reading Material (This usually happens when Exam is created or manually)
        $examReadingMaterial = \App\Models\ExamReadingMaterial::create([
            'exam_id' => $exam->id,
            'reading_material_id' => $readingMaterial->id,
            'title' => $readingMaterial->title,
            'content' => $readingMaterial->content,
        ]);

        // Create Question Bank and Question
        $bank = QuestionBank::factory()->create();
        $question = Question::factory()->withoutOptions()->create([
            'reading_material_id' => $readingMaterial->id,
            'content' => 'Question with reading material',
        ]);
        $bank->questions()->attach($question->id);

        // Link Bank to Exam
        $exam->update(['question_bank_id' => $bank->id]);

        // Start Exam (This should snapshot the question and link it to examReadingMaterial)
        $this->actingAs($student, 'sanctum')
            ->postJson(route('api.v1.student.exams.start', $exam->id));

        // Take Exam
        $response = $this->actingAs($student, 'sanctum')
            ->getJson(route('api.v1.student.exams.take', $exam->id));

        $response->assertOk();

        $data = $response->json('data.questions');
        $this->assertNotEmpty($data);

        $this->assertEquals($examReadingMaterial->id, $data[0]['exam_question']['exam_reading_material']['id']);
        $this->assertEquals('Sample Reading Material', $data[0]['exam_question']['exam_reading_material']['title']);
    }
}
