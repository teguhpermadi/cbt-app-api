<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\BlueprintTagRun;
use App\Models\BlueprintTagSuggestion;
use App\Models\Question;
use App\Services\BlueprintTagSuggestionGenerator;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

final class GenerateBlueprintTagQuestionSuggestionJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public int $timeout = 240;

    public function __construct(
        public BlueprintTagRun $run,
        public Question $question
    ) {}

    public function handle(BlueprintTagSuggestionGenerator $generator): void
    {
        $suggestion = $generator->generate($this->run, $this->question->content);
        BlueprintTagSuggestion::updateOrCreate(
            [
                'question_bank_blueprint_id' => $this->run->id,
                'question_id' => $this->question->id,
            ],
            $suggestion
        );

        $this->run->increment('processed_questions');
    }

    public function failed(Throwable $exception): void
    {
        $this->run->increment('processed_questions');
        $this->run->increment('failed_questions');

        Log::warning('Blueprint tag suggestion failed after retries', [
            'blueprint_id' => $this->run->id,
            'question_id' => $this->question->id,
            'error' => $exception->getMessage(),
        ]);
    }
}
