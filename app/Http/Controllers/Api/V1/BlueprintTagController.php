<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Jobs\GenerateBlueprintTagSuggestionsJob;
use App\Models\BlueprintTagRun;
use App\Models\QuestionBank;
use App\Services\BlueprintDocumentParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class BlueprintTagController extends ApiController
{
    public function latest(Request $request, string $questionBankId): JsonResponse
    {
        $questionBank = QuestionBank::query()->find($questionBankId);
        if (! $questionBank) {
            return $this->notFound('Question bank not found');
        }
        if (! $this->canManage($request, $questionBank)) {
            return $this->error('You do not have permission to manage this question bank', 403);
        }

        $run = $questionBank->blueprintTagRuns()->latest()->first();
        if ($run?->status === 'ready_for_review') {
            $run->load('suggestions.question');
        }

        return $this->success($run?->makeHidden(['markdown', 'blueprint_rows']), 'Blueprint tag analysis retrieved successfully');
    }

    public function show(Request $request, string $runId): JsonResponse
    {
        $run = BlueprintTagRun::query()->with('questionBank')->find($runId);
        if (! $run) {
            return $this->notFound('Blueprint tag run not found');
        }
        if (! $this->canManage($request, $run->questionBank)) {
            return $this->error('You do not have permission to manage this question bank', 403);
        }
        if ($run->status === 'ready_for_review') {
            $run->load('suggestions.question');
        }

        return $this->success($run->makeHidden(['markdown', 'blueprint_rows']), 'Blueprint tag analysis retrieved successfully');
    }

    public function store(Request $request, string $questionBankId, BlueprintDocumentParser $parser): JsonResponse
    {
        $questionBank = QuestionBank::query()->find($questionBankId);
        if (! $questionBank) {
            return $this->notFound('Question bank not found');
        }
        if (! $this->canManage($request, $questionBank)) {
            return $this->error('You do not have permission to manage this question bank', 403);
        }

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:docx', 'max:10240'],
        ]);

        try {
            $document = $parser->parse($validated['file']->getRealPath());
        } catch (Throwable $exception) {
            Log::warning('Blueprint Word document could not be parsed', [
                'question_bank_id' => $questionBank->id,
                'error' => $exception->getMessage(),
            ]);

            return $this->error('Dokumen Word tidak dapat dibaca. Pastikan file .docx berisi teks kisi-kisi.', 422);
        }

        $questionCount = $questionBank->questions()->count();
        $run = $questionBank->blueprintTagRuns()->create([
            'user_id' => $request->user()->id,
            'source_filename' => Str::limit(basename($validated['file']->getClientOriginalName()), 255, ''),
            'markdown' => $document['markdown'],
            'blueprint_rows' => $document['rows'],
            'status' => $questionCount > 0 ? 'queued' : 'waiting_for_questions',
            'total_questions' => $questionCount,
        ]);

        if ($questionCount > 0) {
            $dispatchError = $this->dispatchAnalysis($run);
            if ($dispatchError) {
                return $dispatchError;
            }
        }

        return $this->created(
            $run->load('suggestions.question')->makeHidden(['markdown', 'blueprint_rows']),
            $questionCount > 0
                ? 'Kisi-kisi tersimpan dan analisis saran tag telah masuk antrean.'
                : 'Kisi-kisi tersimpan. Analisis dapat dimulai setelah bank soal memiliki soal.'
        );
    }

    public function analyze(Request $request, string $runId): JsonResponse
    {
        $run = BlueprintTagRun::query()->with('questionBank')->find($runId);
        if (! $run) {
            return $this->notFound('Blueprint tag run not found');
        }
        if (! $this->canManage($request, $run->questionBank)) {
            return $this->error('You do not have permission to manage this question bank', 403);
        }

        if (in_array($run->status, ['queued', 'processing'], true)) {
            return $this->success($run, 'Analisis kisi-kisi masih berjalan.');
        }
        if (! in_array($run->status, ['waiting_for_questions', 'failed'], true)) {
            return $this->error('Kisi-kisi ini tidak dapat dianalisis ulang. Unggah versi baru untuk memulai analisis baru.', 422);
        }

        $questionCount = $run->questionBank->questions()->count();
        if ($questionCount === 0) {
            $run->update(['status' => 'waiting_for_questions']);

            return $this->error('Tambahkan soal ke bank soal terlebih dahulu.', 422);
        }

        $run->suggestions()->delete();
        $run->update([
            'status' => 'queued',
            'total_questions' => $questionCount,
            'processed_questions' => 0,
            'failure_message' => null,
            'started_at' => null,
            'completed_at' => null,
        ]);
        $dispatchError = $this->dispatchAnalysis($run);
        if ($dispatchError) {
            return $dispatchError;
        }

        return $this->success($run->makeHidden(['markdown', 'blueprint_rows']), 'Analisis kisi-kisi telah masuk antrean.');
    }

    public function review(Request $request, string $runId): JsonResponse
    {
        $run = BlueprintTagRun::query()->with('questionBank')->find($runId);
        if (! $run) {
            return $this->notFound('Blueprint tag run not found');
        }
        if (! $this->canManage($request, $run->questionBank)) {
            return $this->error('You do not have permission to manage this question bank', 403);
        }
        if ($run->status !== 'ready_for_review') {
            return $this->error('Saran tag belum siap untuk ditinjau.', 422);
        }

        $validated = $request->validate([
            'suggestions' => ['required', 'array'],
            'suggestions.*.id' => ['required', 'string', 'distinct'],
            'suggestions.*.selected' => ['required', 'boolean'],
            'suggestions.*.tag_name' => ['nullable', 'string', 'max:255'],
        ]);

        $suggestions = $run->suggestions()->whereIn(
            'id',
            collect($validated['suggestions'])->pluck('id')
        )->get()->keyBy('id');

        if ($suggestions->count() !== count($validated['suggestions'])) {
            return $this->error('Salah satu saran tidak termasuk dalam kisi-kisi ini.', 422);
        }
        foreach ($validated['suggestions'] as $item) {
            if ($item['selected'] && trim($item['tag_name'] ?? '') === '') {
                return $this->error('Tag yang dipilih tidak boleh kosong.', 422);
            }
        }

        DB::transaction(function () use ($validated, $suggestions): void {
            foreach ($validated['suggestions'] as $item) {
                $suggestions[$item['id']]->update([
                    'selected' => $item['selected'],
                    'reviewed_tag' => trim($item['tag_name'] ?? ''),
                ]);
            }
        });

        return $this->success(
            $run->fresh()->load('suggestions.question')->makeHidden(['markdown', 'blueprint_rows']),
            'Review saran tag berhasil disimpan.'
        );
    }

    public function apply(Request $request, string $runId): JsonResponse
    {
        $run = BlueprintTagRun::query()->with('questionBank')->find($runId);
        if (! $run) {
            return $this->notFound('Blueprint tag run not found');
        }
        if (! $this->canManage($request, $run->questionBank)) {
            return $this->error('You do not have permission to manage this question bank', 403);
        }
        if ($run->status !== 'ready_for_review') {
            return $this->error('Saran tag belum siap untuk diterapkan.', 422);
        }

        $approvedSuggestions = $run->suggestions()
            ->where('selected', true)
            ->whereNotNull('reviewed_tag')
            ->where('reviewed_tag', '!=', '')
            ->with('question')
            ->get();
        $tagType = (string) ($run->questionBank->subject_id ?: $run->questionBank->id);

        $appliedCount = DB::transaction(function () use ($approvedSuggestions, $tagType, $run): int {
            $appliedCount = 0;
            foreach ($approvedSuggestions as $suggestion) {
                $question = $suggestion->question;
                if (! $question || ! $run->questionBank->questions()->whereKey($question->id)->exists()) {
                    continue;
                }

                $existingTags = $question->tagsWithType($tagType)
                    ->pluck('name')
                    ->filter()
                    ->all();
                $tags = array_values(array_unique([
                    ...$existingTags,
                    $suggestion->reviewed_tag,
                ]));

                $question->syncTagsWithType($tags, $tagType);
                $appliedCount++;
            }

            $run->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            return $appliedCount;
        });

        return $this->success([
            'applied_count' => $appliedCount,
            'run' => $run->fresh()->makeHidden(['markdown', 'blueprint_rows']),
        ], 'Tag yang disetujui berhasil diterapkan.');
    }

    private function canManage(Request $request, QuestionBank $questionBank): bool
    {
        $user = $request->user();

        return $user->isAdmin() || $questionBank->user_id === $user->id;
    }

    private function dispatchAnalysis(BlueprintTagRun $run): ?JsonResponse
    {
        try {
            GenerateBlueprintTagSuggestionsJob::dispatch($run);
        } catch (Throwable $exception) {
            $run->update([
                'status' => 'failed',
                'failure_message' => 'Gagal memasukkan analisis ke antrean. Silakan coba lagi.',
            ]);
            Log::error('Blueprint tag analysis could not be queued', [
                'blueprint_id' => $run->id,
                'error' => $exception->getMessage(),
            ]);

            return $this->error('Kisi-kisi tersimpan, tetapi analisis gagal masuk antrean. Silakan coba lagi.', 503);
        }

        return null;
    }
}
