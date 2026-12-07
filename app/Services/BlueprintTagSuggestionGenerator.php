<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BlueprintTagRun;
use Prism\Prism\Facades\Prism;
use UnexpectedValueException;

final class BlueprintTagSuggestionGenerator
{
    /**
     * @return array{
     *     matched_subtopic: string|null,
     *     matched_indicator: string|null,
     *     confidence: int,
     *     reason: string|null,
     *     reviewed_tag: string,
     *     selected: false
     * }
     */
    public function generate(BlueprintTagRun $run, string $questionContent): array
    {
        $content = html_entity_decode(strip_tags($questionContent), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $response = Prism::text()
            ->using('ollama', config('prism.providers.ollama.model', 'phi4-mini:latest'))
            ->withSystemPrompt('Kamu adalah asisten guru yang mencocokkan soal dengan kisi-kisi. Pilih paling banyak satu submateri yang paling sesuai dari kisi-kisi. Isi nama submateri dan indikator dengan teks yang benar-benar ada di kisi-kisi; jangan mengarang. Jika tidak ada kecocokan yang cukup, gunakan string kosong. Balas hanya JSON valid dengan field subtopic, indicator, confidence (integer 0-100), dan reason.')
            ->withPrompt("Kisi-kisi (Markdown):\n{$run->markdown}\n\nSoal:\n{$content}\n\nFormat jawaban wajib:\n{\"subtopic\":\"...\",\"indicator\":\"...\",\"confidence\":0,\"reason\":\"...\"}")
            ->withClientOptions(['timeout' => 180])
            ->asText();

        $data = json_decode($this->cleanJsonResponse($response->text), true);
        if (! is_array($data)
            || ! is_string($data['subtopic'] ?? null)
            || ! is_string($data['indicator'] ?? null)
            || ! is_numeric($data['confidence'] ?? null)
            || ! is_string($data['reason'] ?? null)) {
            throw new UnexpectedValueException('Ollama returned invalid blueprint tag suggestion JSON.');
        }

        return [
            'matched_subtopic' => trim($data['subtopic']) ?: null,
            'matched_indicator' => trim($data['indicator']) ?: null,
            'confidence' => max(0, min(100, (int) $data['confidence'])),
            'reason' => trim($data['reason']) ?: null,
            'reviewed_tag' => trim($data['subtopic']),
            'selected' => false,
        ];
    }

    private function cleanJsonResponse(string $text): string
    {
        $text = trim($text);
        $text = preg_replace('/^```(?:json)?\s*/i', '', $text) ?? $text;
        $text = preg_replace('/\s*```$/', '', $text) ?? $text;

        $start = mb_strpos($text, '{');
        $end = mb_strrpos($text, '}');

        return $start !== false && $end !== false && $end >= $start
            ? mb_substr($text, $start, $end - $start + 1)
            : $text;
    }
}
