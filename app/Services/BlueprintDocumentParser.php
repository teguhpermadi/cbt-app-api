<?php

declare(strict_types=1);

namespace App\Services;

use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\IOFactory;
use RuntimeException;

final class BlueprintDocumentParser
{
    /**
     * @return array{markdown: string, rows: list<array<string, string>>}
     */
    public function parse(string $path): array
    {
        $document = IOFactory::load($path);
        $markdown = [];
        $rows = [];

        foreach ($document->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Table) {
                    $tableRows = [];

                    foreach ($element->getRows() as $row) {
                        $cells = array_map(
                            fn ($cell): string => trim($this->extractText($cell)),
                            $row->getCells()
                        );

                        if (count(array_filter($cells, fn (string $cell): bool => $cell !== '')) === 0) {
                            continue;
                        }

                        $tableRows[] = $cells;
                    }

                    if ($tableRows === []) {
                        continue;
                    }

                    $headers = array_shift($tableRows);
                    $markdown[] = '| '.implode(' | ', array_map($this->escapeMarkdownCell(...), $headers)).' |';
                    $markdown[] = '| '.implode(' | ', array_fill(0, count($headers), '---')).' |';

                    foreach ($tableRows as $tableRow) {
                        $markdown[] = '| '.implode(' | ', array_map($this->escapeMarkdownCell(...), $tableRow)).' |';

                        $rowData = [];
                        foreach ($headers as $index => $header) {
                            $header = trim($header) !== '' ? trim($header) : 'Kolom '.($index + 1);
                            $rowData[$header] = trim($tableRow[$index] ?? '');
                        }

                        if (array_filter($rowData, fn (string $value): bool => $value !== '') !== []) {
                            $rows[] = $rowData;
                        }
                    }

                    continue;
                }

                $text = trim($this->extractText($element));
                if ($text !== '') {
                    $markdown[] = $text;
                }
            }
        }

        $content = trim(implode("\n\n", $markdown));
        if ($content === '') {
            throw new RuntimeException('Dokumen tidak berisi teks kisi-kisi yang dapat dibaca.');
        }

        return [
            'markdown' => $content,
            'rows' => $rows,
        ];
    }

    private function extractText(object $element): string
    {
        if (method_exists($element, 'getText')) {
            $text = $element->getText();

            return is_string($text) ? $text : '';
        }

        if (! method_exists($element, 'getElements')) {
            return '';
        }

        $parts = [];
        foreach ($element->getElements() as $child) {
            $text = $this->extractText($child);
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return implode(' ', $parts);
    }

    private function escapeMarkdownCell(string $value): string
    {
        return str_replace(["\r", "\n", '|'], [' ', ' ', '\|'], trim($value));
    }
}
