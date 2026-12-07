<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Student;

use App\Events\LiveScoreUpdated;
use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\ExamResource;
use App\Http\Resources\Student\ExamResultDetailResource;
use App\Http\Resources\Student\ExamSessionResource;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\ExamResult;
use App\Models\ExamResultDetail;
use App\Models\ExamSession;
use App\Services\ExamScoringService;
use App\Services\KeystrokeAnalysisService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class ExamController extends ApiController
{
    /**
     * List available exams for the student.
     */
    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();
        $perPage = $request->integer('per_page', 15);

        // Filter exams based on student's classrooms -> subjects
        // A student belongs to classrooms. Classrooms have subjects. Exams belong to subjects.
        // So we get exams where the exam's subject's classroom has the student.

        // Actually, looking at the models:
        // Classroom -> subjects (HasMany)
        // Classroom -> students (BelongsToMany)
        // Exam -> subject (BelongsTo)
        // So: Exam -> Subject -> Classroom -> Has Student (User)

        $exams = Exam::query()
            ->where('is_published', true)
            ->forStudent()
            // Optional: Filter by start_time / end_time validity
            // ->where(function ($q) {
            //     $now = now();
            //     $q->whereNull('start_time')->orWhere('start_time', '<=', $now);
            // })
            // ->where(function ($q) {
            //     $now = now();
            //     $q->whereNull('end_time')->orWhere('end_time', '>=', $now);
            // })
            ->with(['subject', 'academicYear', 'questionBank'])
            ->latest()
            ->paginate($perPage);

        // Process exams to add status (e.g., if already taken, attempts left)
        // This might be better done in a Resource or Service, but for now we rely on the client to check
        // We can append 'current_session' or 'attempts_count' if needed.
        // Let's add `attempts_count` and `latest_session_status` via subqueries or separate loading if performance allows.

        // checking sessions and results
        $exams->getCollection()->transform(function ($exam) use ($user) {
            $sessions = ExamSession::where('exam_id', $exam->id)
                ->where('user_id', $user->id)
                ->get();

            $exam->attempts_count = $sessions->count();
            $exam->latest_session = $sessions->last();

            $exam->best_result = ExamResult::where('exam_id', $exam->id)
                ->where('user_id', $user->id)
                ->first();

            return $exam;
        });

        return $this->success(
            ExamResource::collection($exams)->response()->getData(true),
            'Available exams retrieved successfully'
        );
    }

    /**
     * Show exam details.
     */
    public function show(string $id): JsonResponse
    {
        $user = Auth::user();

        $exam = Exam::query()
            ->where('is_published', true)
            ->where('id', $id)
            ->forStudent($user)
            ->with(['subject', 'academicYear', 'questionBank'])
            ->first();

        if (! $exam) {
            return $this->notFound('Exam not found or you do not have access to it.');
        }

        // Attach session and result info
        $sessions = ExamSession::where('exam_id', $exam->id)
            ->where('user_id', $user->id)
            ->get();

        $exam->attempts_count = $sessions->count();
        $exam->latest_session = $sessions->last();

        $exam->best_result = ExamResult::where('exam_id', $exam->id)
            ->where('user_id', $user->id)
            ->first();

        return $this->success(
            new ExamResource($exam),
            'Exam details retrieved successfully'
        );
    }

    /**
     * Start the exam.
     */
    public function start(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $exam = Exam::query()
            ->where('is_published', true)
            ->where('id', $id)
            ->forStudent($user)
            ->first();

        if (! $exam) {
            return $this->notFound('Exam not found or you do not have access to it.');
        }

        // 1. Check strict time (Start/End Time)
        $now = now();
        if ($exam->start_time && $now < $exam->start_time) {
            return $this->error('Exam has not started yet.', 403);
        }
        if ($exam->end_time && $now > $exam->end_time) {
            return $this->error('Exam has ended.', 403);
        }

        // 2. Check Token (if visible)
        if ($exam->is_token_visible) {
            $request->validate([
                'token' => 'required|string',
            ]);

            if ($request->token !== $exam->token) {
                return $this->error('Invalid exam token.', 403);
            }
        }

        // 3. Check Attempts
        // Check if there is an active session
        $activeSession = ExamSession::where('exam_id', $exam->id)
            ->where('user_id', $user->id)
            ->where('is_finished', false)
            ->first();

        if ($activeSession) {
            // If active session exists, just return it (Resume)
            return $this->success(
                [
                    'exam_session_id' => $activeSession->id,
                    'session' => new ExamSessionResource($activeSession),
                    'message' => 'Resuming existing session.',
                ],
                'Exam session resumed.'
            );
        }

        // Count finished sessions
        $attemptsCount = ExamSession::where('exam_id', $exam->id)
            ->where('user_id', $user->id)
            ->where('is_finished', true)
            ->count();

        if ($exam->max_attempts && $attemptsCount >= $exam->max_attempts) {
            return $this->error('Maximum attempts reached.', 403);
        }

        // 4. Create Session & Snapshot Questions
        try {
            return DB::transaction(function () use ($exam, $user, $now, $attemptsCount, $request) {
                // Create Session
                $session = ExamSession::create([
                    'exam_id' => $exam->id,
                    'user_id' => $user->id,
                    'attempt_number' => $attemptsCount + 1,
                    'start_time' => $now,
                    'ip_address' => $request->ip(),
                    'is_finished' => false,
                    'total_max_score' => 0, // Will be calculated
                    'total_score' => 0,
                ]);

                // Get Questions (Look for snapshots)
                $questions = ExamQuestion::where('exam_id', $exam->id)->get();

                // FALLBACK: If ExamQuestion is empty but exam has a bank, snapshot them now
                if ($questions->isEmpty() && $exam->question_bank_id) {
                    $bank = \App\Models\QuestionBank::find($exam->question_bank_id);
                    if ($bank) {
                        $bankQuestions = $bank->questions;
                        $qOrder = 1;
                        foreach ($bankQuestions as $bq) {
                            ExamQuestion::create([
                                'exam_id' => $exam->id,
                                'question_id' => $bq->id,
                                'question_number' => $qOrder++,
                                'content' => $bq->content,
                                'options' => $bq->getOptionsForExam(),
                                'key_answer' => $bq->getKeyAnswerForExam(),
                                'score_value' => $bq->score?->value ?? 1,
                                'question_type' => $bq->type,
                                'difficulty_level' => $bq->difficulty,
                                'media_path' => $bq->getFirstMediaUrl('question_content'),
                                'hint' => $bq->hint,
                                'exam_reading_material_id' => $bq->reading_material_id ? \App\Models\ExamReadingMaterial::where('exam_id', $exam->id)->where('reading_material_id', $bq->reading_material_id)->first()?->id : null,
                            ]);
                        }
                        // Refresh questions list after snapshotting
                        $questions = ExamQuestion::where('exam_id', $exam->id)->get();
                    }
                }

                if ($exam->is_randomized_question) {
                    $questions = $questions->shuffle();
                }

                $totalMaxScore = 0;
                $detailsData = [];
                $order = 1;

                foreach ($questions as $question) {
                    // Calculate max score
                    $totalMaxScore += $question->score_value;

                    $detailsData[] = [
                        'id' => (string) Str::ulid(),
                        'exam_session_id' => $session->id,
                        'exam_question_id' => $question->id,
                        'question_number' => $order++,
                        'score_earned' => 0,
                        'is_flagged' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                // Initial insert
                ExamResultDetail::insert($detailsData);

                // Update max score in session
                $session->update(['total_max_score' => $totalMaxScore]);

                return $this->created(
                    [
                        'exam_session_id' => $session->id,
                        'session' => new ExamSessionResource($session),
                    ],
                    'Exam started successfully.'
                );
            });
        } catch (Exception $e) {
            return $this->error('Failed to start exam: '.$e->getMessage(), 500);
        }
    }

    /**
     * Get exam questions and status (Take Exam).
     */
    public function take(string $id): JsonResponse
    {
        $user = Auth::user();

        $exam = Exam::query()
            ->where('id', $id)
            ->first();

        if (! $exam) {
            return $this->notFound('Exam not found.');
        }

        // Get Active Session
        $session = ExamSession::where('exam_id', $exam->id)
            ->where('user_id', $user->id)
            ->where('is_finished', false)
            ->first();

        if (! $session) {
            return $this->error('No active session found. Please start the exam first.', 403);
        }

        // Calculate Remaining Time
        $now = Carbon::now();
        $startTime = Carbon::parse($session->start_time);

        // Duration limit (including extra time)
        $duration = $exam->duration + ($session->extra_time ?? 0);
        $endTimeByDuration = $startTime->copy()->addMinutes($duration);

        // Exam strict end time
        $hardEndTime = $exam->end_time ? Carbon::parse($exam->end_time) : null;

        // Real end time is the earlier of the two
        $realEndTime = $hardEndTime ? $endTimeByDuration->min($hardEndTime) : $endTimeByDuration;

        if ($now > $realEndTime) {
            // Time expired, auto-finish?
            // For now just return 0 remaining
            $remainingSeconds = 0;
        } else {
            $remainingSeconds = $now->diffInSeconds($realEndTime);
        }

        // Get Questions (Details)
        // We load the ExamQuestion snapshot info
        $questions = ExamResultDetail::query()
            ->where('exam_session_id', $session->id)
            ->with(['examQuestion.examReadingMaterial']) // Load the question content & reading material
            ->orderBy('question_number')
            ->get();

        // HEALING: If session has no questions, try to populate them now
        // OR if the first question has options as an object (associative array with non-numeric keys)
        $needsHealing = $questions->isEmpty();
        if (! $needsHealing && $questions->first()->examQuestion) {
            $firstOptions = $questions->first()->examQuestion->options;
            // Check if it's an associative array (old format)
            if (is_array($firstOptions) && ! empty($firstOptions) && ! array_is_list($firstOptions)) {
                $needsHealing = true;
                // Delete old ExamQuestions and ResultDetails to force re-snapshot
                ExamResultDetail::where('exam_session_id', $session->id)->delete();
                ExamQuestion::where('exam_id', $exam->id)->delete();
                $questions = collect(); // Reset to trigger populate logic below
            }
        }

        if ($needsHealing) {
            // Check if ExamQuestions exist for this exam
            $examQuestions = ExamQuestion::where('exam_id', $exam->id)->get();

            // If ExamQuestions are missing, snapshot them from bank first
            if ($examQuestions->isEmpty() && $exam->question_bank_id) {
                $bank = \App\Models\QuestionBank::find($exam->question_bank_id);
                if ($bank) {
                    $bankQuestions = $bank->questions;
                    $qOrder = 1;
                    foreach ($bankQuestions as $bq) {
                        ExamQuestion::create([
                            'id' => (string) Str::ulid(),
                            'exam_id' => $exam->id,
                            'question_id' => $bq->id,
                            'question_number' => $qOrder++,
                            'content' => $bq->content,
                            'options' => $bq->getOptionsForExam(),
                            'key_answer' => $bq->getKeyAnswerForExam(),
                            'score_value' => $bq->score?->value ?? 1,
                            'question_type' => $bq->type,
                            'difficulty_level' => $bq->difficulty,
                            'media_path' => $bq->getFirstMediaUrl('question_content'),
                            'hint' => $bq->hint,
                            'exam_reading_material_id' => $bq->reading_material_id ? \App\Models\ExamReadingMaterial::where('exam_id', $exam->id)->where('reading_material_id', $bq->reading_material_id)->first()?->id : null,
                        ]);
                    }
                    $examQuestions = ExamQuestion::where('exam_id', $exam->id)->get();
                }
            }

            // Create Result Details for this session from ExamQuestions
            if (! $examQuestions->isEmpty()) {
                $detailsData = [];
                $qNum = 1;
                foreach ($examQuestions as $eq) {
                    $detailsData[] = [
                        'id' => (string) Str::ulid(),
                        'exam_session_id' => $session->id,
                        'exam_question_id' => $eq->id,
                        'question_number' => $qNum++,
                        'score_earned' => 0,
                        'is_flagged' => false,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
                ExamResultDetail::insert($detailsData);

                // Reload questions
                $questions = ExamResultDetail::query()
                    ->where('exam_session_id', $session->id)
                    ->with(['examQuestion.examReadingMaterial'])
                    ->orderBy('question_number')
                    ->get();
            }
        }

        // Transform if needed to hide key_answer etc if they were in ExamQuestion (Model `ExamQuestion` already defines hidden? No, we should ensure we don't send key answers if they are in the model)
        // Check `ExamQuestion` model. `key_answer` is in fillable/casts. It is NOT hidden by default.
        // We MUST hide `key_answer` from the response.

        $questions->transform(function ($detail) use ($exam) {
            if ($detail->examQuestion) {
                $detail->examQuestion->makeHidden(['key_answer']);

                // Handle Randomized Answers
                if ($exam->is_randomized_answer) {
                    $options = $detail->examQuestion->options;
                    if (is_array($options)) {
                        shuffle($options);
                        $detail->examQuestion->options = $options;
                    }
                }
            }

            return $detail;
        });

        return $this->success(
            [
                'exam' => new ExamResource($exam),
                'session' => new ExamSessionResource($session),
                'questions' => ExamResultDetailResource::collection($questions),
                'remaining_seconds' => $remainingSeconds,
            ],
            'Exam data retrieved.'
        );
    }

    /**
     * Save answer for a question.
     */
    public function saveAnswer(
        Request $request,
        string $id,
        KeystrokeAnalysisService $keystrokeAnalysisService
    ): JsonResponse {
        $request->validate([
            'question_id' => 'required|string', // This is the ExamResultDetail ID
            'answer' => 'nullable', // string or array, depending on question type
            'is_flagged' => 'nullable|boolean',
            'metadata' => 'nullable|array',
            'typing_metrics' => 'nullable|array',
        ]);

        $user = Auth::user();

        // Validation: Exam & Session
        $session = ExamSession::where('exam_id', $id)
            ->where('user_id', $user->id)
            ->where('is_finished', false)
            ->first();

        if (! $session) {
            return $this->error('No active session found.', 403);
        }

        // Check if time is up (Soft check, allow a small buffer? Or strict?)
        // Let's rely on finish() for final enforcement, but here we can block if way past due.
        // For now, allow saving as long as session is not finished.

        $detail = ExamResultDetail::where('id', $request->question_id)
            ->where('exam_session_id', $session->id)
            ->with(['examQuestion'])
            ->first();

        if (! $detail) {
            return $this->notFound('Question (detail) not found within this session.');
        }

        // Update answer
        $answer = $request->answer;

        // Merge metadata if exists
        if ($request->has('metadata')) {
            $existingMetadata = $detail->metadata ?? [];
            $newMetadata = $request->input('metadata');

            if (($newMetadata['clear_paste_metadata'] ?? false) === true) {
                unset($existingMetadata['is_pasted']);
                unset($existingMetadata['paste_count']);
                unset($existingMetadata['last_pasted_at']);
                $newMetadata = array_diff_key($newMetadata, ['clear_paste_metadata' => true]);
                $existingMetadata['is_pasted'] = false;
                $existingMetadata['paste_count'] = 0;
                $existingMetadata['last_pasted_at'] = null;
            }

            // Special handling for cumulative fields like paste_count or tab_switches
            if (isset($newMetadata['paste_count'])) {
                $existingMetadata['paste_count'] = ($existingMetadata['paste_count'] ?? 0) + $newMetadata['paste_count'];
            }

            if (isset($newMetadata['tab_switches'])) {
                $existingMetadata['tab_switches'] = ($existingMetadata['tab_switches'] ?? 0) + $newMetadata['tab_switches'];
            }

            // Merge other fields (is_pasted, etc)
            $detail->metadata = array_merge($existingMetadata, $newMetadata);
        }

        // Use ExamScoringService for auto-grading
        $scoringService = new ExamScoringService();
        $result = $scoringService->calculateDetailScore($detail->fill(['student_answer' => $answer]));

        $detail->student_answer = $answer;
        $detail->is_correct = $result['is_correct'];
        $detail->score_earned = $result['score'];
        $detail->is_flagged = $request->boolean('is_flagged', $detail->is_flagged);
        $detail->answered_at = now();
        $detail->save();

        try {
            $keystrokeAnalysisService->analyze(
                $session->loadMissing('exam'),
                $detail,
                $answer,
                $request->input('typing_metrics')
            );
        } catch (Throwable $e) {
            Log::warning('Keystroke analytics failed while saving answer.', [
                'exam_session_id' => $session->id,
                'exam_result_detail_id' => $detail->id,
                'message' => $e->getMessage(),
            ]);
        }

        // Dispatch LiveScoreUpdated event
        // We need to fetch the live score data or just enough for real-time update.
        // For efficiency, we can just send the updated score and progress for this student.
        try {
            $exam = Exam::find($id);
            $sessionData = $detail->examSession->getBroadcastData();

            event(new LiveScoreUpdated($id, $sessionData));
        } catch (Throwable $e) {
            Log::warning('Broadcast failed for LiveScoreUpdated: '.$e->getMessage());
        }

        return $this->success(
            [
                'question_id' => $detail->id,
                'is_answered' => true,
                'detail' => new ExamResultDetailResource($detail),
            ],
            'Answer saved.'
        );
    }

    /**
     * Record a violation and wipe the exam state for the student.
     */
    public function violation(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $session = ExamSession::where('exam_id', $id)
            ->where('user_id', $user->id)
            ->where('is_finished', false)
            ->first();

        if (! $session) {
            return $this->error('No active session found for this student.', 404);
        }

        DB::transaction(function () use ($session, $user, $id) {
            $detailIds = $session->examResultDetails()->pluck('id')->toArray();

            if (! empty($detailIds)) {
                \App\Models\ExamResultDetailAnswerHistory::whereIn('exam_result_detail_id', $detailIds)->delete();
            }

            ExamResultDetail::where('exam_session_id', $session->id)->delete();
            $session->delete();
            ExamResult::where('exam_id', $id)
                ->where('user_id', $user->id)
                ->delete();
        });

        return $this->success(
            [
                'exam_id' => $id,
                'reset' => true,
            ],
            'Exam session reset due to rule violation.'
        );
    }

    /**
     * Finish the exam.
     */
    public function finish(string $id): JsonResponse
    {
        $user = Auth::user();

        $session = ExamSession::where('exam_id', $id)
            ->where('user_id', $user->id)
            ->where('is_finished', false)
            ->first();

        if (! $session) {
            return $this->error('No active session found.', 403);
        }

        return DB::transaction(function () use ($session, $user, $id) {
            // Set is_finished dan hitung skor sementara (sebelum job di background selesai)
            // Ini untuk mencegah websocket mengirim nilai 0 saat tombol disubmit
            $tempScore = $session->examResultDetails()->sum('score_earned');

            // 1. Update Session Status
            $finishedAt = now();
            $durationTaken = $session->start_time
                ? max(0, (int) $session->start_time->diffInSeconds($finishedAt, false))
                : null;

            $session->update([
                'finish_time' => $finishedAt,
                'is_finished' => true,
                'duration_taken' => $durationTaken,
                'total_score' => $tempScore, // Temporary, will be recalculated by Job
            ]);

            // Dispatch LiveScoreUpdated event
            try {
                $exam = Exam::find($id);
                $classroom = $exam->classrooms()->whereHas('students', fn ($q) => $q->where('users.id', $user->id))->first();

                $sessionData = $session->refresh()->getBroadcastData();
                event(new LiveScoreUpdated($id, $sessionData));
            } catch (Throwable $e) {
                Log::warning('Broadcast failed for LiveScoreUpdated: '.$e->getMessage());
            }

            // 2. Dispatch Scoring Job (Calculate final score asynchronously)
            \App\Jobs\CalculateExamScoreJob::dispatch($session);

            return $this->success(
                [
                    'exam_session_id' => $session->id,
                    'session' => new ExamSessionResource($session),
                    'message' => 'Exam finished. Scoring is in progress.',
                    'finished_at' => $session->finish_time,
                ],
                'Exam finished successfully.'
            );
        });
    }

    /**
     * Restore a student's answers from their downloaded exam backup.
     */
    public function restoreAnswers(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (! $user || ! $user->isStudent()) {
            return $this->error('Only students can restore exam answers.', 403);
        }

        $validated = $request->validate([
            'file' => 'required|file|mimes:json,txt|max:5120',
        ]);

        $data = json_decode($validated['file']->get(), true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($data)) {
            return $this->error('Invalid JSON format.', 422);
        }

        foreach (['examId', 'examSessionId', 'studentId', 'questions'] as $field) {
            if (! array_key_exists($field, $data)) {
                return $this->error("Missing required field: {$field}", 422);
            }
        }

        if (
            ! is_string($data['examId'])
            || ! is_string($data['examSessionId'])
            || ! is_string($data['studentId'])
            || ! is_array($data['questions'])
            || $data['questions'] === []
        ) {
            return $this->error('The backup data is incomplete or invalid.', 422);
        }

        if (! hash_equals((string) $user->id, $data['studentId'])) {
            return $this->error('This backup does not belong to the authenticated student.', 403);
        }

        $session = ExamSession::query()
            ->whereKey($data['examSessionId'])
            ->where('exam_id', $data['examId'])
            ->where('user_id', $user->id)
            ->with(['exam', 'examResultDetails.examQuestion'])
            ->first();

        if (! $session) {
            return $this->notFound('Exam session not found for this student.');
        }

        $detailsById = $session->examResultDetails->keyBy(
            fn (ExamResultDetail $detail) => mb_strtolower((string) $detail->id)
        );
        $detailsByExamQuestionId = $session->examResultDetails->keyBy(
            fn (ExamResultDetail $detail) => mb_strtolower((string) $detail->exam_question_id)
        );
        $resolvedQuestions = [];
        $usedDetailIds = [];

        foreach ($data['questions'] as $question) {
            if (
                ! is_array($question)
                || ! array_key_exists('studentAnswer', $question)
                || (isset($question['isFlagged']) && ! is_bool($question['isFlagged']))
            ) {
                return $this->error('The backup contains an invalid question entry.', 422);
            }

            $questionId = $question['questionId'] ?? null;
            $examQuestionId = $question['examQuestionId'] ?? null;
            $detail = is_string($questionId)
                ? $detailsById->get(mb_strtolower($questionId))
                : null;

            if (! $detail instanceof ExamResultDetail && is_string($examQuestionId)) {
                $detail = $detailsByExamQuestionId->get(mb_strtolower($examQuestionId));
            }

            if (! $detail instanceof ExamResultDetail || isset($usedDetailIds[$detail->id])) {
                return $this->error('The backup questions do not match this exam session.', 422);
            }

            $usedDetailIds[$detail->id] = true;
            $resolvedQuestions[] = [
                'detail' => $detail,
                'answer' => $question['studentAnswer'],
                'is_flagged' => $question['isFlagged'] ?? false,
            ];
        }

        $scoringService = new ExamScoringService();
        $restoredCount = DB::transaction(function () use ($session, $resolvedQuestions, $scoringService): int {
            foreach ($resolvedQuestions as $resolvedQuestion) {
                /** @var ExamResultDetail $detail */
                $detail = $resolvedQuestion['detail'];
                $detail->student_answer = $resolvedQuestion['answer'];
                $detail->is_flagged = $resolvedQuestion['is_flagged'];
                $detail->answered_at = now();

                $score = $scoringService->calculateDetailScore($detail);
                $detail->is_correct = $score['is_correct'];
                $detail->score_earned = $score['score'];
                $detail->save();
            }

            $session->update([
                'total_score' => (float) $session->examResultDetails()->sum('score_earned'),
            ]);

            return count($resolvedQuestions);
        });

        if ($session->is_finished) {
            \App\Jobs\CalculateExamScoreJob::dispatch($session->fresh());
        }

        return $this->success([
            'examSessionId' => $session->id,
            'examTitle' => $session->exam?->title,
            'restoredCount' => $restoredCount,
            'newTotalScore' => (float) $session->fresh()->total_score,
        ], 'Exam answers restored successfully.');
    }

    /**
     * Get exam history (results) for the student.
     */
    public function history(Request $request): JsonResponse
    {
        $user = Auth::user();
        $perPage = $request->integer('per_page', 15);
        $search = trim((string) $request->input('search', ''));

        $results = ExamResult::query()
            ->whereHas('exam') // Only include results for exams that are not deleted
            ->with([
                'exam' => function ($query) {
                    $query->with(['subject', 'academicYear']);
                },
                'officialSession',
            ])
            ->where('user_id', $user->id)
            ->when($search !== '', function ($query) use ($search) {
                $query->whereHas('exam', function ($examQuery) use ($search) {
                    $examQuery->where('title', 'like', "%{$search}%")
                        ->orWhereHas('subject', function ($subjectQuery) use ($search) {
                            $subjectQuery->where('name', 'like', "%{$search}%");
                        });
                });
            })
            ->latest()
            ->paginate($perPage);

        return $this->success(
            \App\Http\Resources\Student\ExamResultResource::collection($results)->response()->getData(true),
            'Exam history retrieved successfully'
        );
    }
}
