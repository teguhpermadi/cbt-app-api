<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Api\V1\Exam\BulkDeleteExamRequest;
use App\Http\Requests\Api\V1\Exam\BulkUpdateExamRequest;
use App\Http\Requests\Api\V1\Exam\StoreExamRequest;
use App\Http\Requests\Api\V1\Exam\UpdateExamRequest;
use App\Http\Resources\ExamResource;
use App\Http\Resources\ClassroomResource;
use App\Models\Classroom;
use App\Models\Exam;
use App\Models\ExamResult;
use App\Models\ExamSession;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Events\LiveScoreUpdated;
use App\Events\TimerSynchronized;
use App\Events\ExamForceFinished;
use App\Services\ExamResultExportService;

final class ExamController extends ApiController
{
    public function __construct(
        protected ExamResultExportService $exportService
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $perPage = $request->integer('per_page', 15);
        $search = $request->string('search')->trim();
        $academicYearId = $request->input('academic_year_id');
        [$sortBy, $order] = $this->resolveSorting($request, ['created_at', 'updated_at', 'title']);

        $exams = Exam::query()
            ->forUser()
            ->with(['academicYear', 'subject', 'questionBank', 'user', 'classrooms'])
            ->when($academicYearId, fn($query) => $query->where('academic_year_id', $academicYearId))
            ->when($search, function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'like', "%{$search}%")
                        ->orWhereHas('subject', function ($sq) use ($search) {
                            $sq->where('name', 'like', "%{$search}%");
                        });
                });
            })
            ->orderBy($sortBy, $order)
            ->paginate($perPage);

        return $this->success(
            ExamResource::collection($exams)->response()->getData(true),
            'Exams retrieved successfully'
        );
    }

    /**
     * Store a newly created exam in storage.
     */
    public function store(StoreExamRequest $request): JsonResponse
    {
        $data = $request->validated();

        // Generate random 6-digit token if not provided or if user wants it auto-generated
        // Namun, jika user mengirim token kosong atau null, kita generate.
        if (empty($data['token'])) {
            // Generate 6 digit random number
            $data['token'] = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        }

        $classroomIds = $data['classroom_ids'] ?? [];
        unset($data['classroom_ids']);

        $exam = DB::transaction(function () use ($data, $classroomIds) {
            $exam = Exam::query()->create($data);
            $exam->classrooms()->sync($classroomIds);

            // Snapshot questions from QuestionBank
            if ($exam->question_bank_id) {
                $bank = \App\Models\QuestionBank::find($exam->question_bank_id);
                if ($bank) {
                    $questions = $bank->questions;

                    // 1. Snapshot Reading Materials
                    $readingMaterialIds = $questions->pluck('reading_material_id')->filter()->unique();
                    $readingMaterialMap = [];

                    if ($readingMaterialIds->isNotEmpty()) {
                        $readingMaterials = \App\Models\ReadingMaterial::whereIn('id', $readingMaterialIds)->get();
                        foreach ($readingMaterials as $rm) {
                            $examRM = \App\Models\ExamReadingMaterial::create([
                                'exam_id' => $exam->id,
                                'reading_material_id' => $rm->id,
                                'title' => $rm->title,
                                'content' => $rm->content,
                                'media_path' => $rm->getFirstMediaUrl('reading_materials'), // Optional: adjust if needed
                            ]);
                            $readingMaterialMap[$rm->id] = $examRM->id;
                        }
                    }

                    // 2. Snapshot Questions
                    $order = 1;
                    foreach ($questions as $question) {
                        \App\Models\ExamQuestion::create([
                            'exam_id' => $exam->id,
                            'question_id' => $question->id,
                            'exam_reading_material_id' => $readingMaterialMap[$question->reading_material_id] ?? null,
                            'question_number' => $order++,
                            'content' => $question->content,
                            'options' => $question->getOptionsForExam(),
                            'key_answer' => $question->getKeyAnswerForExam(),
                            'score_value' => $question->score?->value ?? 1,
                            'question_type' => $question->type,
                            'difficulty_level' => $question->difficulty,
                            'media_path' => $question->getFirstMediaUrl('question_content'),
                            'hint' => $question->hint,
                        ]);
                    }
                }
            }

            return $exam;
        });

        return $this->created(
            new ExamResource($exam->load(['academicYear', 'subject', 'questionBank', 'user', 'classrooms'])),
            'Exam created successfully'
        );
    }

    /**
     * Display the specified exam.
     */
    public function show(string $id): JsonResponse
    {
        $exam = Exam::query()
            ->with(['academicYear', 'subject', 'questionBank', 'user', 'classrooms'])
            ->where('id', $id)
            ->first();

        if (! $exam) {
            return $this->notFound('Exam not found');
        }

        return $this->success(
            new ExamResource($exam),
            'Exam retrieved successfully'
        );
    }

    /**
     * Update the specified exam in storage.
     */
    public function update(UpdateExamRequest $request, string $id): JsonResponse
    {
        $exam = Exam::query()
            ->where('id', $id)
            ->first();

        if (! $exam) {
            return $this->notFound('Exam not found');
        }

        $data = $request->validated();
        $classroomIds = $data['classroom_ids'] ?? null;
        unset($data['classroom_ids']);

        DB::transaction(function () use ($exam, $data, $classroomIds) {
            $exam->update($data);

            if ($classroomIds !== null) {
                $exam->classrooms()->sync($classroomIds);
            }
        });

        return $this->success(
            new ExamResource($exam->load(['academicYear', 'subject', 'questionBank', 'user', 'classrooms'])),
            'Exam updated successfully'
        );
    }

    /**
     * Remove the specified exam from storage.
     */
    public function destroy(string $id): JsonResponse
    {
        $exam = Exam::query()
            ->where('id', $id)
            ->first();

        if (! $exam) {
            return $this->notFound('Exam not found');
        }

        $exam->delete();

        return $this->success(
            message: 'Exam deleted successfully'
        );
    }

    /**
     * Display a listing of soft-deleted exams.
     */
    public function trashed(Request $request): JsonResponse
    {
        $perPage = $request->integer('per_page', 15);

        $exams = Exam::onlyTrashed()
            ->with(['academicYear', 'subject', 'questionBank', 'user'])
            ->latest()
            ->paginate($perPage);

        return $this->success(
            ExamResource::collection($exams)->response()->getData(true),
            'Trashed exams retrieved successfully'
        );
    }

    /**
     * Restore a soft-deleted exam.
     */
    public function restore(string $id): JsonResponse
    {
        $exam = Exam::onlyTrashed()
            ->where('id', $id)
            ->first();

        if (! $exam) {
            return $this->notFound('Trashed exam not found');
        }

        $exam->restore();

        return $this->success(
            new ExamResource($exam->load(['academicYear', 'subject', 'questionBank', 'user'])),
            'Exam restored successfully'
        );
    }

    /**
     * Permanently delete a soft-deleted exam.
     */
    public function forceDelete(string $id): JsonResponse
    {
        $exam = Exam::withTrashed()
            ->where('id', $id)
            ->first();

        if (! $exam) {
            return $this->notFound('Exam not found');
        }

        $exam->forceDelete();

        return $this->success(
            message: 'Exam permanently deleted'
        );
    }

    /**
     * Bulk delete exams.
     */
    public function bulkDelete(BulkDeleteExamRequest $request): JsonResponse
    {
        $ids = $request->ids;
        $force = $request->boolean('force');

        $query = Exam::whereIn('id', $ids);

        if ($force) {
            $query->withTrashed()->forceDelete();
            $message = 'Exams permanently deleted';
        } else {
            $query->delete();
            $message = 'Exams soft-deleted';
        }

        return $this->success(message: $message);
    }

    /**
     * Bulk update exams.
     */
    public function bulkUpdate(BulkUpdateExamRequest $request): JsonResponse
    {
        $examsData = $request->exams;

        DB::transaction(function () use ($examsData) {
            foreach ($examsData as $data) {
                $id = $data['id'];
                unset($data['id']);

                Exam::where('id', $id)->update($data);
            }
        });

        return $this->success(message: 'Exams updated successfully');
    }
    /**
     * Get live score and student progress for an exam.
     */
    public function liveScore(Request $request, Exam $exam): JsonResponse
    {
        // Load classrooms and their students
        $exam->load(['classrooms.students', 'subject']);

        $classrooms = $exam->classrooms;

        if ($classrooms->isEmpty()) {
            return $this->error('No classrooms assigned to this exam', 404);
        }

        $students = $classrooms->flatMap->students->unique('id');

        // Compute total possible score for this exam (sum of question score_value)
        // Fallback to question count if score_value is not available
        $totalPossible = \App\Models\ExamQuestion::where('exam_id', $exam->id)->sum('score_value');
        if ($totalPossible <= 0) {
            $totalPossible = \App\Models\ExamQuestion::where('exam_id', $exam->id)->count();
        }

        // 2. Ambil sesi ujian yang saat ini (termasuk yang baru saja soft deleted jika ada history, tapi kita butuh active/latest)
        // Kita ambil SEMUA session milik siswa di ujian ini termasuk yang soft deleted untuk melihat history
        $allSessions = ExamSession::withTrashed()
            ->where('exam_id', $exam->id)
            ->whereIn('user_id', $students->pluck('id'))
            ->withCount([
                'examResultDetails as total_questions',
                'examResultDetails as answered_count' => function ($query) {
                    $query->whereNotNull('student_answer');
                }
            ])
            ->withSum('examResultDetails as current_score', 'score_earned')
            ->orderBy('created_at', 'asc') // Urutan lama ke baru agar history terurut
            ->get();

        // Kelompokkan berdasarkan user_id
        $sessionsByUser = $allSessions->groupBy('user_id');

        // 3. Format data response
        $data = $students->map(function ($student) use ($sessionsByUser, $exam, $classrooms, $totalPossible) {
            $userSessions = $sessionsByUser->get($student->id, collect());

            // Sesi aktif/terbaru adalah yang terakhir di array (bisa jadi soft deleted atau active)
            // Tapi yang benar-benar aktif/terbaru adalah yang belum di-delete, atau yang paling akhir.
            // Kita prioritaskan yang belum di delete (active) sebagai current session.
            $activeSession = $userSessions->filter(fn($s) => !$s->trashed())->last();

            // Jika tidak ada yang aktif, ambil yang paling akhir (meskipun trashed, mungkin jadi history saja)
            if (!$activeSession && $userSessions->isNotEmpty()) {
                $activeSession = $userSessions->last();
            }

            // History adalah skor total dari sesi-sesi sebelumnya yang sudah SELESAI
            // Ambil maksimal 2 sesi terakhir SEBELUM sesi aktif saat ini
            $historySessions = $userSessions->filter(function ($s) use ($activeSession) {
                return $s->id !== ($activeSession ? $activeSession->id : null) && $s->is_finished;
            })->take(-2); // Ambil 2 terakhir

            // Convert history total_score to percentage based on totalPossible
            $historyScores = $historySessions->map(function ($s) use ($totalPossible) {
                $raw = (float) $s->total_score;
                return $totalPossible > 0 ? round(($raw / $totalPossible) * 100, 2) : 0;
            })->values()->toArray();

            $status = 'idle'; // 'not_started' mapped to 'idle'
            $startTime = null;
            $remainingTime = null;
            $currentScore = 0;
            $extraTime = 0;
            $progress = [
                'answered' => 0,
                'total' => 0,
            ];

            if ($activeSession) {
                $isStrictTimer = $exam->timer_type === \App\Enums\ExamTimerTypeEnum::Strict;
                $isTimedOut = $isStrictTimer && $activeSession->getRemainingSeconds() <= 0;
                $isAllAnswered = ($activeSession->total_questions > 0) && ($activeSession->answered_count >= $activeSession->total_questions);

                if ($activeSession->is_finished) {
                    $status = 'finished';
                } elseif ($activeSession->trashed()) {
                    // Jika sesi terakhir ternyata trashed (karena di-reset manual sebelum selesai)
                    $status = 'idle';
                } elseif ($isStrictTimer && $isTimedOut) {
                    $status = 'timed_out';
                } elseif ($isAllAnswered) {
                    $status = 'completed';
                } else {
                    $status = 'in_progress';
                }

                $startTime = $activeSession->start_time;
                $currentScore = $activeSession->current_score ?? 0;
                $extraTime = $activeSession->extra_time ?? 0;

                $progress = [
                    'answered' => (int) $activeSession->answered_count,
                    'total' => (int) $activeSession->total_questions,
                ];

                if ($isStrictTimer && ($status === 'in_progress' || $status === 'completed' || $status === 'timed_out')) {
                    $remainingTime = $activeSession->getRemainingSeconds();
                }

                if ($activeSession->is_finished) {
                    // Jika sudah selesai, pasti total_score sudah ada atau sedang dihitung
                    // Gunakan max antara hitungan real-time detail dengan total_score di table
                    $currentScore = max((float)$activeSession->total_score, (float)$currentScore);
                }

                // Convert current/raw score to percentage based on totalPossible
                $currentScore = (float) $currentScore;
                $percentageScore = $totalPossible > 0 ? round(($currentScore / $totalPossible) * 100, 2) : 0;
            }

            return [
                'id' => $student->id, // Using student ID as session ID for unique keys
                'student' => [
                    'id' => $student->id,
                    'name' => $student->name,
                    'email' => $student->email,
                    'username' => $student->username,
                    'avatar' => $student->avatar,
                    'classroom' => $classrooms->first(fn($c) => $c->students->contains('id', $student->id))?->name ?? 'N/A',
                ],
                'status' => $status,
                'start_time' => $startTime,
                'remaining_time' => $remainingTime,
                'score' => (float) ($percentageScore ?? 0), // percentage (0-100)
                'history' => $historyScores, // NEW: History array (percentages)
                'extra_time' => $extraTime,
                'progress' => $progress,
            ];
        });

        return $this->success([
            'exam' => [
                'id' => $exam->id,
                'title' => $exam->title,
                'duration' => $exam->duration,
                'timer_type' => $exam->timer_type?->value ?? $exam->timer_type,
                'token' => $exam->token,
                'classrooms' => $classrooms->map(fn($c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                ]),
                'subject' => [
                    'name' => $exam->subject->name,
                ],
                'academic_year' => [
                    'year' => $exam->academicYear?->year,
                ],
            ],
            'sessions' => $data->values(),
        ]);
    }

    /**
     * Reset exam for a specific student.
     */
    public function resetExam(Request $request, Exam $exam): JsonResponse
    {
        $request->validate([
            'user_id' => ['required', 'exists:users,id'],
        ]);

        $userId = $request->user_id;

        DB::transaction(function () use ($exam, $userId) {
            // Hapus ExamSession (Gunakan soft delete agar jadi history)
            ExamSession::where('exam_id', $exam->id)
                ->where('user_id', $userId)
                ->delete();

            // Hapus ExamResult (Soft delete juga jika model mendukung, atau biarkan agar riwayat resmi terhapus tapi detil sesi masih ada)
            ExamResult::where('exam_id', $exam->id)
                ->where('user_id', $userId)
                ->delete();

            // Opsional: Hapus ExamAnswer/ExamResultDetail jika ada tabel terpisah yang menyimpan jawaban per soal
            // ExamResultDetail::whereHas('examSession', function($q) use ($exam, $userId) { ... })->delete();
        });

        return $this->success(message: 'Exam reset successfully');
    }

    /**
     * Add extra time for a specific student.
     */
    public function addTime(Request $request, Exam $exam): JsonResponse
    {
        $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'minutes' => ['required', 'integer', 'min:1'],
        ]);

        if ($exam->timer_type !== \App\Enums\ExamTimerTypeEnum::Strict) {
            return $this->error('Extra time is only available for exams with a strict timer.', 422);
        }

        $session = ExamSession::where('exam_id', $exam->id)
            ->where('user_id', $request->user_id)
            ->where('is_finished', false)
            ->first();

        if (! $session) {
            return $this->error('Active exam session not found for this student', 404);
        }

        // Smart Time Addition:
        // Calculate how much time is needed to ensure the student has X minutes from NOW.
        $now = now();
        $startTime = Carbon::parse($session->start_time);
        $minutesSinceStart = $now->diffInMinutes($startTime);
        $neededExtraTime = ($minutesSinceStart + $request->minutes) - $exam->duration;

        // If the calculated extra_time is more than current, update it.
        // This handles both adding time to active session and extending expired ones.
        if ($neededExtraTime > ($session->extra_time ?? 0)) {
            $session->update(['extra_time' => (int) $neededExtraTime]);
        } else {
            $session->increment('extra_time', $request->minutes);
        }

        // Dispatch TimerSynchronized event
        $remainingSeconds = $session->fresh()->getRemainingSeconds();
        event(new TimerSynchronized($exam->id, $request->user_id, $remainingSeconds));

        // Dispatch LiveScoreUpdated event for dashboard sync
        event(new LiveScoreUpdated($exam->id, $session->fresh()->getBroadcastData()));

        return $this->success(message: 'Extra time added successfully');
    }

    /**
     * Force finish exam for a specific student.
     */
    public function forceFinish(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'user_id' => 'required',
        ]);

        $session = ExamSession::where('exam_id', $id)
            ->where('user_id', $request->user_id)
            ->where('is_finished', false)
            ->first();

        if (! $session) {
            return $this->error('No active session found for this student.', 404);
        }

        DB::transaction(function () use ($session, $id, $request) {
            // Set is_finished dan hitung skor sementara (sebelum job di background selesai)
            // Ini untuk mencegah websocket mengirim nilai 0 saat tombol disubmit
            $tempScore = $session->examResultDetails()->sum('score_earned');

            $finishedAt = now();
            $durationTaken = $session->start_time
                ? max(0, (int) $session->start_time->diffInSeconds($finishedAt, false))
                : null;

            $session->update([
                'is_finished' => true,
                'finish_time' => $finishedAt,
                'duration_taken' => $durationTaken,
                'total_score' => $tempScore, // Temporary, will be recalculated by Job
            ]);

            // Dispatch Scoring Job (Calculate final score asynchronously)
            \App\Jobs\CalculateExamScoreJob::dispatch($session);

            // Dispatch ExamForceFinished event
            event(new ExamForceFinished($id, $request->user_id));

            // Dispatch LiveScoreUpdated event for dashboard sync
            event(new LiveScoreUpdated($id, $session->refresh()->getBroadcastData()));
        });

        return $this->success(message: 'Exam force finished successfully');
    }

    /**
     * Reopen a finished exam session.
     */
    public function reopen(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'user_id' => 'required',
            'minutes' => 'nullable|integer|min:0',
        ]);

        $session = ExamSession::where('exam_id', $id)
            ->where('user_id', $request->user_id)
            ->where('is_finished', true)
            ->first();

        if (! $session) {
            return $this->error('No finished session found for this student.', 404);
        }

        // Smart Reopen:
        // Ensure the student has at least $request->minutes starting from NOW.
        $now = now();
        $startTime = Carbon::parse($session->start_time);
        $minutesSinceStart = $now->diffInMinutes($startTime);
        $requestedMinutes = $request->minutes ?? 0;
        $neededExtraTime = ($minutesSinceStart + $requestedMinutes) - \App\Models\Exam::find($id)->duration;

        $newExtraTime = max($session->extra_time ?? 0, (int) $neededExtraTime);

        $session->update([
            'is_finished' => false,
            'finish_time' => null,
            'extra_time' => $newExtraTime,
        ]);

        // Dispatch TimerSynchronized event
        $remainingSeconds = $session->fresh()->getRemainingSeconds();
        event(new TimerSynchronized($id, $request->user_id, $remainingSeconds));

        // Dispatch LiveScoreUpdated event for dashboard sync
        event(new LiveScoreUpdated($id, $session->fresh()->getBroadcastData()));

        return $this->success(message: 'Exam session reopened successfully.');
    }

    /**
     * Regenerate exam token.
     */
    public function regenerateToken(Exam $exam): JsonResponse
    {
        $newToken = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $exam->update(['token' => $newToken]);

        return $this->success(
            ['token' => $newToken],
            'Token regenerated successfully'
        );
    }

    /**
     * Export exam results to Excel.
     */
    public function exportResults(Exam $exam)
    {
        return $this->exportService->download($exam);
    }
}
