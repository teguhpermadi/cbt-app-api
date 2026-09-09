<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CorrectionStatusEnum;
use App\Enums\QuestionTypeEnum;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\ExamQuestionCorrection;
use App\Models\ExamResultDetail;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;

final class AiCorrectionByStudentQuestion extends Command
{
    protected $signature = 'exam:ai-correct-by-student-question
        {exam_id? : Exam ID}
        {question_id? : Exam question ID}
        {student_id? : Student user ID}
        {--provider=gemini : The AI provider to use (gemini, openrouter, lmstudio, or ollama)}
        {--model=phi4-mini : Model name for local provider}';

    protected $description = 'Correct one student answer for an exam question using AI';

    public function handle(): int
    {
        $examId = (string) ($this->argument('exam_id') ?: $this->ask('Please enter the Exam ID'));
        $questionId = (string) ($this->argument('question_id') ?: $this->ask('Please enter the Exam Question ID'));
        $studentId = (string) ($this->argument('student_id') ?: $this->ask('Please enter the Student ID'));
        $provider = $this->option('provider');

        if (! $this->validateInput($examId, $questionId, $studentId, $provider)) {
            return self::FAILURE;
        }

        $exam = Exam::find($examId);
        $question = ExamQuestion::where('id', $questionId)->where('exam_id', $examId)->first();
        $student = User::find($studentId);

        if (! $exam) {
            $this->error('Exam not found.');

            return self::FAILURE;
        }

        if (! $question) {
            $this->error('Exam question not found for this exam.');

            return self::FAILURE;
        }

        if (! $student) {
            $this->error('Student not found.');

            return self::FAILURE;
        }

        $details = $this->detailsForStudentQuestion($examId, $questionId, $studentId);

        if ($details->isEmpty()) {
            $this->warn('No short answer or essay answer found for this student and question.');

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

        $jobs = $details->map(fn (ExamResultDetail $detail) => match ($provider) {
            'openrouter' => new \App\Jobs\CorrectExamQuestionOpenRouterJob($detail),
            'lmstudio' => new \App\Jobs\CorrectExamQuestionLMStudioJob($detail, null, $this->option('model')),
            'ollama' => new \App\Jobs\CorrectExamQuestionOllamaJob($detail, null, $this->option('model')),
            default => new \App\Jobs\CorrectExamQuestionJob($detail),
        })->all();

        Bus::batch($jobs)
            ->name("AI Correction: {$exam->title} - Question {$question->id} - Student {$student->id}")
            ->dispatch();

        $this->info("Correction jobs ({$provider}) for student {$student->id}, question {$question->id} have been dispatched.");

        return self::SUCCESS;
    }

    private function validateInput(?string $examId, ?string $questionId, ?string $studentId, mixed $provider): bool
    {
        if (! $examId || ! $questionId || ! $studentId) {
            $this->error('Exam ID, Exam Question ID, and Student ID are required.');

            return false;
        }

        if (! is_string($provider) || ! in_array($provider, ['gemini', 'openrouter', 'lmstudio', 'ollama'], true)) {
            $this->error('Invalid provider. Supported providers are: gemini, openrouter, lmstudio, ollama');

            return false;
        }

        return true;
    }

    private function detailsForStudentQuestion(string $examId, string $questionId, string $studentId)
    {
        return ExamResultDetail::where('exam_question_id', $questionId)
            ->whereHas('examSession', fn ($query) => $query
                ->where('exam_id', $examId)
                ->where('user_id', $studentId))
            ->whereHas('examQuestion', fn ($query) => $query->whereIn('question_type', [
                QuestionTypeEnum::ESSAY->value,
                QuestionTypeEnum::ARABIC_RESPONSE->value,
                QuestionTypeEnum::JAVANESE_RESPONSE->value,
            ]))
            ->get();
    }
}
