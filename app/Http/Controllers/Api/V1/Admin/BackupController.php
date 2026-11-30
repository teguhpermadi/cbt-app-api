<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\ExamResultDetail;
use App\Models\ExamSession;
use App\Services\ExamScoringService;
use BackedEnum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

final class BackupController extends ApiController
{
    public function restoreExamAnswers(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:json,txt|max:5120',
        ]);

        $file = $request->file('file');
        $filename = $file->getClientOriginalName();

        try {
            $jsonContent = file_get_contents($file->getRealPath());
            $data = json_decode($jsonContent, true);

            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($data)) {
                return $this->error('Invalid JSON format.', 422);
            }

            $requiredFields = ['examId', 'studentId', 'questions'];
            foreach ($requiredFields as $field) {
                if (! isset($data[$field])) {
                    return $this->error("Missing required field: {$field}", 422);
                }
            }

            if (! is_array($data['questions']) || $data['questions'] === []) {
                return $this->error('The backup does not contain any questions.', 422);
            }

            $examId = $data['examId'];
            $studentId = $data['studentId'];
            $questions = $data['questions'];
            $totalQuestions = count($questions);

            $sessions = ExamSession::withTrashed()
                ->with(['exam', 'examResultDetails.examQuestion'])
                ->where('exam_id', $examId)
                ->where('user_id', $studentId)
                ->get();

            if ($sessions->isEmpty()) {
                return $this->error(
                    'No exam session found for this student and exam.',
                    404
                );
            }

            $requestedSessionId = $data['examSessionId'] ?? null;
            $identifiedSession = is_string($requestedSessionId) && $requestedSessionId !== ''
                ? $sessions->first(fn (ExamSession $candidate) => mb_strtolower((string) $candidate->id) === mb_strtolower($requestedSessionId))
                : null;

            if (is_string($requestedSessionId) && $requestedSessionId !== '' && $identifiedSession === null) {
                return $this->error(
                    'The exam session recorded in this backup no longer exists.',
                    404
                );
            }

            $backupIds = collect($questions)
                ->pluck('questionId')
                ->filter(fn ($id) => is_string($id) && $id !== '')
                ->map(fn (string $id) => mb_strtolower($id))
                ->flip();
            $backupExamQuestionIds = collect($questions)
                ->pluck('examQuestionId')
                ->filter(fn ($id) => is_string($id) && $id !== '')
                ->map(fn (string $id) => mb_strtolower($id))
                ->flip();

            $sessionCandidates = $sessions->map(function (ExamSession $candidate) use ($questions, $backupIds, $backupExamQuestionIds): array {
                $resolvedDetails = $this->resolveDetailsForSession($candidate, $questions);
                $exactMatches = $candidate->examResultDetails
                    ->filter(fn (ExamResultDetail $detail) => isset($backupIds[mb_strtolower((string) $detail->id)]))
                    ->count();
                $examQuestionMatches = $candidate->examResultDetails
                    ->filter(fn (ExamResultDetail $detail) => isset($backupExamQuestionIds[mb_strtolower((string) $detail->exam_question_id)]))
                    ->count();

                return [
                    'session' => $candidate,
                    'resolvedDetails' => $resolvedDetails,
                    'exactMatches' => $exactMatches,
                    'examQuestionMatches' => $examQuestionMatches,
                    'resolvedCount' => count(array_filter($resolvedDetails)),
                ];
            });

            if ($identifiedSession !== null) {
                $selectedCandidate = $sessionCandidates->first(
                    fn (array $candidate) => $candidate['session']->id === $identifiedSession->id
                );
            } else {
                $bestExactMatch = $sessionCandidates
                    ->filter(fn (array $candidate) => $candidate['exactMatches'] > 0)
                    ->sortByDesc(fn (array $candidate) => $candidate['exactMatches'] * ($totalQuestions + 1) + $candidate['resolvedCount'])
                    ->first();

                $bestExamQuestionMatch = $sessionCandidates
                    ->filter(fn (array $candidate) => $candidate['examQuestionMatches'] > 0)
                    ->sortByDesc(fn (array $candidate) => $candidate['examQuestionMatches'] * ($totalQuestions + 1) + $candidate['resolvedCount'])
                    ->first();

                if ($bestExactMatch !== null) {
                    $selectedCandidate = $bestExactMatch;
                } elseif ($bestExamQuestionMatch !== null) {
                    $selectedCandidate = $bestExamQuestionMatch;
                } else {
                    $exportedAt = isset($data['exportedAt']) ? strtotime((string) $data['exportedAt']) : false;
                    $bestResolvedCount = $sessionCandidates->max('resolvedCount');
                    $bestFallbackCandidates = $sessionCandidates
                        ->filter(fn (array $candidate) => $candidate['resolvedCount'] === $bestResolvedCount && $bestResolvedCount > 0);

                    $selectedCandidate = $bestFallbackCandidates
                        ->sortBy(function (array $candidate) use ($exportedAt): int {
                            $startedAt = $candidate['session']->start_time?->timestamp;

                            return $exportedAt !== false && $startedAt !== null
                                ? abs($startedAt - $exportedAt)
                                : 0;
                        })
                        ->first();
                }
            }

            if ($selectedCandidate === null || $selectedCandidate['resolvedCount'] === 0) {
                return $this->error(
                    'Could not safely match this backup to an exam session. The saved question IDs or question snapshots may have changed.',
                    422
                );
            }

            /** @var ExamSession $session */
            $session = $selectedCandidate['session'];
            $resolvedDetails = $selectedCandidate['resolvedDetails'];

            $scoringService = new ExamScoringService();
            $restoredCount = 0;
            $skippedCount = 0;
            $totalScoreEarned = (float) $session->total_score;

            DB::transaction(function () use ($session, $questions, $resolvedDetails, $scoringService, &$restoredCount, &$skippedCount, &$totalScoreEarned) {
                if ($session->trashed()) {
                    $session->restore();
                }

                foreach ($questions as $index => $q) {
                    if (! is_array($q)) {
                        $skippedCount++;

                        continue;
                    }

                    $studentAnswer = $q['studentAnswer'] ?? null;
                    $isFlagged = $q['isFlagged'] ?? false;

                    $detail = $resolvedDetails[$index] ?? null;
                    if (! $detail instanceof ExamResultDetail) {
                        $skippedCount++;

                        continue;
                    }

                    $detail->student_answer = $studentAnswer;
                    $detail->is_flagged = $isFlagged;
                    $detail->answered_at = now();

                    $result = $scoringService->calculateDetailScore($detail);
                    $detail->is_correct = $result['is_correct'];
                    $detail->score_earned = $result['score'];
                    $detail->save();

                    $restoredCount++;
                }

                if ($restoredCount > 0) {
                    $totalScoreEarned = (float) $session->examResultDetails()->sum('score_earned');
                    $session->total_score = $totalScoreEarned;
                    $session->save();
                }
            });

            $exam = $session->exam;

            return $this->success([
                'examSessionId' => $session->id,
                'examTitle' => $exam->title ?? 'Unknown',
                'studentId' => $studentId,
                'studentName' => $data['studentName'] ?? 'Unknown',
                'totalQuestions' => $totalQuestions,
                'restoredCount' => $restoredCount,
                'skippedCount' => $skippedCount,
                'newTotalScore' => $totalScoreEarned,
                'filename' => $filename,
                'restoredAt' => now()->toIso8601String(),
            ], 'Exam answers restored successfully.');

        } catch (Throwable $e) {
            return $this->error('Failed to restore exam answers: '.$e->getMessage(), 500);
        }
    }

    /**
     * Resolve backup questions by stable ID, verified position, then a unique
     * type/content match when the session's question order has changed.
     *
     * @param  array<int, array<string, mixed>>  $questions
     * @return array<int, ExamResultDetail|null>
     */
    private function resolveDetailsForSession(ExamSession $session, array $questions): array
    {
        $detailsById = $session->examResultDetails->keyBy(
            fn (ExamResultDetail $detail) => mb_strtolower((string) $detail->id)
        );
        $detailsByExamQuestionId = $session->examResultDetails->keyBy(
            fn (ExamResultDetail $detail) => mb_strtolower((string) $detail->exam_question_id)
        );
        $detailsByNumber = $session->examResultDetails->keyBy('question_number');
        $resolvedDetails = array_fill_keys(array_keys($questions), null);
        $usedDetailIds = [];

        foreach ($questions as $index => $question) {
            if (! is_array($question)) {
                continue;
            }

            $questionId = $question['questionId'] ?? null;
            $detail = is_string($questionId)
                ? $detailsById->get(mb_strtolower($questionId))
                : null;

            if ($detail instanceof ExamResultDetail) {
                $resolvedDetails[$index] = $detail;
                $usedDetailIds[mb_strtolower((string) $detail->id)] = true;
            }
        }

        foreach ($questions as $index => $question) {
            if (! is_array($question) || $resolvedDetails[$index] instanceof ExamResultDetail) {
                continue;
            }

            $examQuestionId = $question['examQuestionId'] ?? null;
            $detail = is_string($examQuestionId)
                ? $detailsByExamQuestionId->get(mb_strtolower($examQuestionId))
                : null;

            if ($detail instanceof ExamResultDetail && ! isset($usedDetailIds[mb_strtolower((string) $detail->id)])) {
                $resolvedDetails[$index] = $detail;
                $usedDetailIds[mb_strtolower((string) $detail->id)] = true;
            }
        }

        foreach ($questions as $index => $question) {
            if (! is_array($question) || $resolvedDetails[$index] instanceof ExamResultDetail) {
                continue;
            }

            $questionNumber = $question['questionNumber'] ?? $question['index'] ?? null;
            $candidate = is_numeric($questionNumber)
                ? $detailsByNumber->get((int) $questionNumber)
                : null;

            if (
                $candidate instanceof ExamResultDetail
                && ! isset($usedDetailIds[mb_strtolower((string) $candidate->id)])
                && $this->matchesBackupQuestion($candidate, $question)
            ) {
                $resolvedDetails[$index] = $candidate;
                $usedDetailIds[mb_strtolower((string) $candidate->id)] = true;
            }
        }

        foreach ($questions as $index => $question) {
            if (! is_array($question) || $resolvedDetails[$index] instanceof ExamResultDetail) {
                continue;
            }

            $matches = $session->examResultDetails
                ->filter(fn (ExamResultDetail $detail) => ! isset($usedDetailIds[mb_strtolower((string) $detail->id)])
                    && $this->matchesBackupQuestion($detail, $question))
                ->values();

            if ($matches->count() === 1) {
                $resolvedDetails[$index] = $matches->first();
                $usedDetailIds[mb_strtolower((string) $matches->first()->id)] = true;
            }
        }

        return $resolvedDetails;
    }

    /**
     * Positional fallback is allowed only when both the question type and
     * exported content identify the same question snapshot.
     *
     * @param  array<string, mixed>  $question
     */
    private function matchesBackupQuestion(ExamResultDetail $detail, array $question): bool
    {
        $examQuestion = $detail->examQuestion;
        $backupType = $question['questionType'] ?? null;
        $currentType = $examQuestion?->question_type;

        if ($currentType instanceof BackedEnum) {
            $currentType = $currentType->value;
        }

        if (! is_string($backupType) || ! is_string($currentType) || $backupType !== $currentType) {
            return false;
        }

        $backupContent = $question['questionContent'] ?? null;
        $currentContent = $examQuestion?->content;
        if (! is_string($backupContent) || $backupContent === '' || ! is_string($currentContent)) {
            return false;
        }

        if (str_ends_with($backupContent, '...')) {
            $backupContent = mb_substr($backupContent, 0, -3);
        }

        return $backupContent !== '' && str_starts_with($currentContent, $backupContent);
    }
}
