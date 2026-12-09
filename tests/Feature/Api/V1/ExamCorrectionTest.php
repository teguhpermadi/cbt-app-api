<?php

use App\Enums\UserTypeEnum;
use App\Jobs\CorrectExamQuestionOllamaJob;
use App\Models\AiCorrectionStat;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\ExamResult;
use App\Models\ExamResultDetail;
use App\Models\ExamSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;

uses(RefreshDatabase::class);

test('teacher can fetch exam session details for correction', function () {
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $teacher->id]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
    ]);
    $question = ExamQuestion::factory()->create(['exam_id' => $exam->id]);
    ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $question->id,
    ]);

    $response = $this->actingAs($teacher)
        ->getJson(route('api.v1.exams.correction.show', [$exam->id, $session->id]));

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [
                'session' => [
                    'id',
                    'student' => [
                        'id',
                        'name',
                        'email',
                    ],
                ],
                'answers' => [
                    '*' => [
                        'id',
                        'question_content',
                        'student_answer',
                        'score_earned',
                    ]
                ]
            ]
        ]);
});

test('correction answers use scheduled question numbers and order instead of randomized session numbers', function () {
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $teacher->id]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
    ]);

    $scheduledFirstQuestion = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'question_number' => 1,
    ]);
    $scheduledSecondQuestion = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'question_number' => 2,
    ]);

    ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $scheduledFirstQuestion->id,
        'question_number' => 2,
    ]);
    ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $scheduledSecondQuestion->id,
        'question_number' => 1,
    ]);

    $this->actingAs($teacher)
        ->getJson(route('api.v1.exams.correction.show', [$exam->id, $session->id]))
        ->assertOk()
        ->assertJsonPath('data.answers.0.exam_question_number', 1)
        ->assertJsonPath('data.answers.0.question_number', 2)
        ->assertJsonPath('data.answers.1.exam_question_number', 2)
        ->assertJsonPath('data.answers.1.question_number', 1);
});

test('correction answers expose per-question integrity', function () {
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $teacher->id]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
    ]);
    $question = ExamQuestion::factory()->create(['exam_id' => $exam->id]);
    ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $question->id,
        'metadata' => [
            'anti_cheating' => [
                'status' => 'analyzed',
                'anomaly_score' => 72.5,
                'is_flagged' => true,
                'reason_code' => 'dwell_deviation',
            ],
        ],
    ]);

    $this->actingAs($teacher)
        ->getJson(route('api.v1.exams.correction.show', [$exam->id, $session->id]))
        ->assertOk()
        ->assertJsonPath('data.answers.0.integrity.status', 'analyzed')
        ->assertJsonPath('data.answers.0.integrity.is_flagged', true)
        ->assertJsonPath('data.answers.0.integrity.anomaly_score', 72.5);
});

test('non-owner teacher CANNOT fetch another teachers exam session', function () {
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $otherTeacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $otherTeacher->id]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
    ]);

    $response = $this->actingAs($teacher)
        ->getJson(route('api.v1.exams.correction.show', [$exam->id, $session->id]));

    $response->assertStatus(403);
});

test('admin CAN fetch any exam session details', function () {
    $admin = User::factory()->create(['user_type' => UserTypeEnum::ADMIN]);
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $teacher->id]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
    ]);
    $question = ExamQuestion::factory()->create(['exam_id' => $exam->id]);
    ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $question->id,
    ]);

    $response = $this->actingAs($admin)
        ->getJson(route('api.v1.exams.correction.show', [$exam->id, $session->id]));

    $response->assertOk();
});

test('AI correction can include already corrected answers when requested', function () {
    Bus::fake();

    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $teacher->id]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $secondStudent = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
    ]);
    $secondSession = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $secondStudent->id,
    ]);
    $question = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'question_type' => \App\Enums\QuestionTypeEnum::ESSAY,
    ]);

    ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $question->id,
        'is_correct' => true,
        'score_earned' => 8,
    ]);
    ExamResultDetail::factory()->create([
        'exam_session_id' => $secondSession->id,
        'exam_question_id' => $question->id,
        'is_correct' => null,
        'score_earned' => 0,
    ]);

    $onlyUncorrectedResponse = $this->actingAs($teacher)
        ->postJson(route('api.v1.exams.correction.ai-correct', $exam->id), [
            'only_uncorrected' => true,
        ]);

    $onlyUncorrectedResponse->assertOk()->assertJsonPath('data.total_jobs', 1);

    $allAnswersResponse = $this->actingAs($teacher)
        ->postJson(route('api.v1.exams.correction.ai-correct', $exam->id), [
            'only_uncorrected' => false,
        ]);

    $allAnswersResponse->assertOk()->assertJsonPath('data.total_jobs', 2);
});

test('AI correction provider is selected by backend configuration', function () {
    Bus::fake();
    config(['prism.ai_correction_provider' => 'ollama']);

    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $teacher->id]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
    ]);
    $question = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'question_type' => \App\Enums\QuestionTypeEnum::ESSAY,
    ]);
    ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $question->id,
    ]);

    $response = $this->actingAs($teacher)
        ->postJson(route('api.v1.exams.correction.ai-correct', $exam->id), [
            'provider' => 'lmstudio',
            'only_uncorrected' => false,
        ]);

    $response->assertOk()->assertJsonPath('data.total_jobs', 1);
    expect(AiCorrectionStat::query()->latest('id')->value('provider'))->toBe('ollama');
    Bus::assertBatched(fn ($batch) => $batch->jobs[0] instanceof CorrectExamQuestionOllamaJob);
});

test('Ollama correction fails instead of assigning zero for empty or invalid responses', function () {
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $teacher->id]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
    ]);
    $question = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'question_type' => \App\Enums\QuestionTypeEnum::ESSAY,
    ]);
    $detail = ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $question->id,
        'is_correct' => null,
        'score_earned' => 0,
    ]);

    Http::fake([
        '*' => Http::sequence()
            ->push(['message' => ['content' => '']], 200)
            ->push(['message' => ['content' => 'not JSON']], 200),
    ]);

    foreach ([1, 2] as $_) {
        expect(fn () => (new CorrectExamQuestionOllamaJob($detail))->handle())
            ->toThrow(\UnexpectedValueException::class);

        expect($detail->fresh()->score_earned)->toBe(0.0)
            ->and($detail->fresh()->is_correct)->toBeNull();
    }
});

test('Ollama provider throws for unsuccessful HTTP responses', function () {
    Http::fake([
        '*' => Http::response(['error' => 'Model unavailable'], 503),
    ]);

    try {
        Prism::text()
            ->using('ollama', 'phi4-mini:latest')
            ->withPrompt('Reply with a short test response.')
            ->asText();

        test()->fail('An unsuccessful Ollama HTTP response should throw.');
    } catch (PrismException $exception) {
        expect($exception->getPrevious())
            ->toBeInstanceOf(\Illuminate\Http\Client\RequestException::class);
    }
});

test('Ollama correction updates pass and fail status from the recalculated score', function () {
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create([
        'user_id' => $teacher->id,
        'passing_score' => 70,
    ]);
    $question = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'question_type' => \App\Enums\QuestionTypeEnum::ESSAY,
        'score_value' => 10,
    ]);

    $answers = collect([6.96, 6.93])->map(function (float $score, int $index) use ($exam, $question) {
        $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
        $session = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
        ]);
        $detail = ExamResultDetail::factory()->create([
            'exam_session_id' => $session->id,
            'exam_question_id' => $question->id,
            'is_correct' => null,
            'score_earned' => 0,
        ]);

        ExamResult::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'exam_session_id' => $session->id,
            'is_passed' => $index === 0,
        ]);

        return [$detail, $score, $student->id];
    });

    Http::fake([
        '*' => Http::sequence()
            ->push(['message' => ['content' => '{"score":6.96,"notes":"Good"}']], 200)
            ->push(['message' => ['content' => '{"score":6.93,"notes":"Needs work"}']], 200),
    ]);

    foreach ($answers as [$detail, $score, $studentId]) {
        (new CorrectExamQuestionOllamaJob($detail))->handle();

        $result = ExamResult::query()
            ->where('exam_id', $exam->id)
            ->where('user_id', $studentId)
            ->firstOrFail();

        expect($result->total_score)->toBe((float) $score)
            ->and($result->score_percent)->toBe(round(($score / 10) * 100, 1))
            ->and($result->final_score)->toBe(round(($score / 10) * 100))
            ->and($result->is_passed)->toBe(round(($score / 10) * 100) >= 70);
    }
});

test('Ollama sends options as a JSON object when no options are configured', function () {
    Http::fake([
        '*' => Http::response(['message' => ['content' => 'ok']], 200),
    ]);

    Prism::text()
        ->using('ollama', 'phi4-mini:latest')
        ->withPrompt('Reply with a short test response.')
        ->asText();

    Http::assertSent(function (HttpRequest $request): bool {
        $body = json_decode($request->body());

        return isset($body->options)
            && $body->options instanceof \stdClass
            && count(get_object_vars($body->options)) === 0;
    });
});

test('teacher can run AI correction by question and by student question', function () {
    Bus::fake();

    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $teacher->id]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
    ]);
    $question = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'question_type' => \App\Enums\QuestionTypeEnum::ESSAY,
    ]);
    ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $question->id,
    ]);

    $byQuestionResponse = $this->actingAs($teacher)
        ->postJson(route('api.v1.exams.correction.ai-correct-by-question', [
            $exam->id,
            $question->id,
        ]), ['provider' => 'ollama', 'model' => 'llama3']);

    $byQuestionResponse->assertOk()
        ->assertJsonPath('data.command', 'exam:ai-correct-by-question');

    $byStudentQuestionResponse = $this->actingAs($teacher)
        ->postJson(route('api.v1.exams.correction.ai-correct-by-student-question', [
            $exam->id,
            $question->id,
            $student->id,
        ]));

    $byStudentQuestionResponse->assertOk()
        ->assertJsonPath('data.command', 'exam:ai-correct-by-student-question');
});

test('teacher can update student answer score', function () {
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $teacher->id]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
    ]);
    $question = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'score_value' => 10,
    ]);
    $detail = ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $question->id,
        'score_earned' => 0,
    ]);

    $response = $this->actingAs($teacher)
        ->putJson(route('api.v1.exams.correction.update', [$session->id, $detail->id]), [
            'score_earned' => 8,
            'correction_notes' => 'Good effort',
        ]);

    $response->assertOk();

    $detail->refresh();
    expect($detail->score_earned)->toBe(8.0)
        ->and($detail->correction_notes)->toBe('Good effort');
});

test('full and partial correction marks set is_correct for individual and bulk updates', function () {
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $teacher->id]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
    ]);
    $individualPartialQuestion = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'score_value' => 10,
    ]);
    $individualFullQuestion = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'score_value' => 10,
    ]);
    $bulkPartialQuestion = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'score_value' => 10,
    ]);
    $bulkFullQuestion = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'score_value' => 10,
    ]);
    $individualPartial = ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $individualPartialQuestion->id,
        'score_earned' => 0,
    ]);
    $individualFull = ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $individualFullQuestion->id,
        'score_earned' => 0,
    ]);
    $bulkPartial = ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $bulkPartialQuestion->id,
        'score_earned' => 0,
    ]);
    $bulkFull = ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $bulkFullQuestion->id,
        'score_earned' => 0,
    ]);

    $this->actingAs($teacher)
        ->putJson(route('api.v1.exams.correction.update', [$session->id, $individualPartial->id]), [
            'marking_status' => 'partial',
            'score_earned' => 5,
        ])
        ->assertOk()
        ->assertJsonPath('data.is_correct', true)
        ->assertJsonPath('data.score_earned', 5);

    $this->actingAs($teacher)
        ->putJson(route('api.v1.exams.correction.update', [$session->id, $individualFull->id]), [
            'marking_status' => 'full',
        ])
        ->assertOk()
        ->assertJsonPath('data.is_correct', true)
        ->assertJsonPath('data.score_earned', 10);

    $this->actingAs($teacher)
        ->postJson(route('api.v1.exams.correction.bulk-update', $exam->id), [
            'updates' => [
                [
                    'id' => $bulkPartial->id,
                    'marking_status' => 'partial',
                    'score_earned' => 5,
                ],
                [
                    'id' => $bulkFull->id,
                    'marking_status' => 'full',
                ],
            ],
        ])
        ->assertOk();

    expect($bulkPartial->fresh()->is_correct)->toBeTrue()
        ->and($bulkPartial->fresh()->score_earned)->toBe(5.0)
        ->and($bulkFull->fresh()->is_correct)->toBeTrue()
        ->and($bulkFull->fresh()->score_earned)->toBe(10.0);
});

test('score cannot exceed max score', function () {
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $teacher->id]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
    ]);
    $question = ExamQuestion::factory()->create([
        'exam_id' => $exam->id,
        'score_value' => 10,
    ]);
    $detail = ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $question->id,
    ]);

    $response = $this->actingAs($teacher)
        ->putJson(route('api.v1.exams.correction.update', [$session->id, $detail->id]), [
            'score_earned' => 15,
        ]);

    $response->assertStatus(422)
        ->assertJsonFragment(['message' => 'Score cannot exceed maximum score of 10']);
});

test('finish correction recalculates total score', function () {
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create([
        'user_id' => $teacher->id,
        'passing_score' => 65,
    ]);
    $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $session = ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
        'total_score' => 0,
        'total_max_score' => 20,
        'is_corrected' => false,
    ]);

    $q1 = ExamQuestion::factory()->create(['exam_id' => $exam->id, 'score_value' => 10]);
    $q2 = ExamQuestion::factory()->create(['exam_id' => $exam->id, 'score_value' => 10]);

    ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $q1->id,
        'score_earned' => 5,
    ]);
    ExamResultDetail::factory()->create([
        'exam_session_id' => $session->id,
        'exam_question_id' => $q2->id,
        'score_earned' => 8,
    ]);
    $examResult = ExamResult::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $student->id,
        'exam_session_id' => $session->id,
        'is_passed' => false,
    ]);

    $response = $this->actingAs($teacher)
        ->postJson(route('api.v1.exams.correction.finish', [$session->id]));

    $response->assertOk();

    $session->refresh();
    $examResult->refresh();
    expect($session->total_score)->toBe(13.0)
        ->and($session->is_corrected)->toBeTrue()
        ->and($examResult->score_percent)->toBe(65.0)
        ->and($examResult->is_passed)->toBeTrue();
});

test('teacher can fetch list of exam sessions', function () {
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create(['user_id' => $teacher->id]);
    $student1 = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    $student2 = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);

    ExamSession::factory()->create(['exam_id' => $exam->id, 'user_id' => $student1->id]);
    ExamSession::factory()->create(['exam_id' => $exam->id, 'user_id' => $student2->id]);

            // Create another session for a DIFFERENT exam (should not be listed)
    ExamSession::factory()->create();

    $response = $this->actingAs($teacher)
        ->getJson(route('api.v1.exams.correction.index', [$exam->id]));

    $response->assertOk()
        ->assertJsonCount(2, 'data.sessions')
        ->assertJsonStructure([
            'data' => [
                'sessions' => [
                    '*' => [
                        'id',
                        'student' => ['id', 'name'],
                        'total_score',
                        'is_finished',
                        'is_corrected',
                    ]
                ]
            ]
        ]);
});

test('pass and fail stats use the latest score percentage when stored pass flag is stale', function () {
    $teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $exam = Exam::factory()->create([
        'user_id' => $teacher->id,
        'passing_score' => 70,
    ]);

    foreach ([[69.6, false], [69.3, true]] as [$scorePercent, $stalePassFlag]) {
        $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
        $session = ExamSession::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
        ]);

        ExamResult::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'exam_session_id' => $session->id,
            'score_percent' => $scorePercent,
            'is_passed' => $stalePassFlag,
        ]);
    }

    $ungradedStudent = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
    ExamSession::factory()->create([
        'exam_id' => $exam->id,
        'user_id' => $ungradedStudent->id,
    ]);

    $response = $this->actingAs($teacher)
        ->getJson(route('api.v1.exams.correction.index', [$exam->id]));

    $response->assertOk()
        ->assertJsonPath('data.pass_fail_stats.total', 3)
        ->assertJsonPath('data.pass_fail_stats.passed', 1)
        ->assertJsonPath('data.pass_fail_stats.failed', 1)
        ->assertJsonPath('data.pass_fail_stats.not_yet_graded', 1);
});
