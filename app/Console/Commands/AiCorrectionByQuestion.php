<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CorrectionStatusEnum;
use App\Enums\QuestionTypeEnum;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\ExamQuestionCorrection;
use App\Models\ExamResultDetail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;

final class AiCorrectionByQuestion extends Command
{
    protected $signature = 'exam:ai-correct-by-question
        {exam_id? : Exam ID}
        {question_id? : Exam question ID}
        {--provider=gemini : The AI provider to use (gemini, openrouter, lmstudio, or ollama)}
        {--model=phi4-mini : Model name for local provider}';

    protected $description = 'Correct all student answers for one exam question using AI';

    public function handle(): int
    {
        $examId = (string) ($this->argument('exam_id') ?: $this->ask('Please enter the Exam ID'));
        $questionId = (string) ($this->argument('question_id') ?: $this->ask('Please enter the Exam Question ID'));
        $provider = $this->option('provider');

        if (! $this->validateInput($examId, $questionId, $provider)) {
            return self::FAILURE;
        }

        $exam = Exam::find($examId);
        $question = ExamQuestion::where('id', $questionId)->where('exam_id', $examId)->first();

        if (! $exam) {
            $this->error('Exam not found.');

            return self::FAILURE;
        }

        if (! $question) {
            $this->error('Exam question not found for this exam.');

            return self::FAILURE;
        }

        $details = $this->detailsForQuestion($examId, $questionId);

        if ($details->isEmpty()) {
            $this->warn('No short answer or essay answers found for this question.');

            return self::SUCCESS;
        }

        ExamQuestionCorrection::updateOrCreate(
            ['exam_id' => $exam->id, 'exam_question_id' => $question->id],
            [
                'status' => CorrectionStatusEnum::PROCESSING,
                'total_to_correct' => $details->count(),
                'corrected_count' => 0,
            ]
        );

        $this->dispatchJobs($details, $exam, $question, $provider);

        return self::SUCCESS;
    }

    private function validateInput(?string $examId, ?string $questionId, mixed $provider): bool
    {
        if (! $examId || ! $questionId) {
            $this->error('Exam ID and Exam Question ID are required.');

            return false;
        }

        if (! is_string($provider) || ! in_array($provider, ['gemini', 'openrouter', 'lmstudio', 'ollama'], true)) {
            $this->error('Invalid provider. Supported providers are: gemini, openrouter, lmstudio, ollama');

            return false;
        }

        return true;
    }

    private function detailsForQuestion(string $examId, string $questionId)
    {
        return ExamResultDetail::where('exam_question_id', $questionId)
            ->whereHas('examSession', fn ($query) => $query->where('exam_id', $examId))
            ->whereHas('examQuestion', fn ($query) => $query->whereIn('question_type', [
                QuestionTypeEnum::ESSAY->value,
                QuestionTypeEnum::ARABIC_RESPONSE->value,
                QuestionTypeEnum::JAVANESE_RESPONSE->value,
            ]))
            ->get();
    }

    private function dispatchJobs($details, Exam $exam, ExamQuestion $question, string $provider): void
    {
        $jobs = $details->map(fn (ExamResultDetail $detail) => match ($provider) {
            'openrouter' => new \App\Jobs\CorrectExamQuestionOpenRouterJob($detail),
            'lmstudio' => new \App\Jobs\CorrectExamQuestionLMStudioJob($detail, null, $this->option('model')),
            'ollama' => new \App\Jobs\CorrectExamQuestionOllamaJob($detail, null, $this->option('model')),
            default => new \App\Jobs\CorrectExamQuestionJob($detail),
        })->all();

        Bus::batch($jobs)
            ->name("AI Correction: {$exam->title} - Question {$question->id}")
            ->dispatch();

        $this->info("Correction jobs ({$provider}) for question {$question->id} have been dispatched.");
    }
}
