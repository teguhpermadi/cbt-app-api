<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\BlueprintTagRun;
use App\Notifications\BlueprintTagsReadyNotification;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

final class GenerateBlueprintTagSuggestionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public BlueprintTagRun $run) {}

    public function handle(): void
    {
        $run = $this->run->fresh(['questionBank', 'user']);
        $questions = $run->questionBank->questions()->orderBy('order')->get();

        if ($questions->isEmpty()) {
            $run->update([
                'status' => 'waiting_for_questions',
                'total_questions' => 0,
                'processed_questions' => 0,
                'started_at' => null,
            ]);

            return;
        }

        $run->suggestions()->delete();
        $run->update([
            'status' => 'processing',
            'total_questions' => $questions->count(),
            'processed_questions' => 0,
            'failed_questions' => 0,
            'started_at' => now(),
            'completed_at' => null,
            'failure_message' => null,
        ]);

        $jobs = $questions->map(
            fn ($question) => new GenerateBlueprintTagQuestionSuggestionJob($run, $question)
        )->all();
        $runId = $run->id;

        Bus::batch($jobs)
            ->allowFailures()
            ->name("Blueprint tags: {$run->questionBank->name}")
            ->finally(static function (Batch $batch) use ($runId): void {
                $completedRun = BlueprintTagRun::query()->with(['questionBank', 'user'])->findOrFail($runId);
                $allFailed = $completedRun->suggestions()->count() === 0;
                $failedCount = $completedRun->failed_questions;

                $completedRun->update([
                    'status' => $allFailed ? 'failed' : 'ready_for_review',
                    'failure_message' => $failedCount > 0
                        ? "{$failedCount} soal gagal dianalisis."
                        : null,
                    'completed_at' => now(),
                ]);
                $completedRun->user->notify(new BlueprintTagsReadyNotification($completedRun, $allFailed));
            })
            ->dispatch();
    }

    public function failed(Throwable $exception): void
    {
        $run = $this->run->fresh(['questionBank', 'user']);
        $run->update([
            'status' => 'failed',
            'failure_message' => 'Analisis gagal diproses. Silakan coba lagi.',
            'completed_at' => now(),
        ]);

        $run->user->notify(new BlueprintTagsReadyNotification($run, true));

        Log::error('Blueprint tag analysis job failed', [
            'blueprint_id' => $run->id,
            'error' => $exception->getMessage(),
        ]);
    }
}
