<?php
declare(strict_types=1);

namespace NeoShield\Services;

/**
 * CSV and PDF rendering of a report structure.
 *
 * The PDF is built without external libraries: a header band, section rules,
 * zebra tables with wrapped cells, right-aligned numbers and page footers.
 * The CSV opens cleanly in Excel: UTF-8 BOM, a metadata block, one block per
 * section and a methodology block at the end.
 */
final class ReportFormatter
{
    private const PAGE_W = 595.0;
    private const PAGE_H = 842.0;
    private const MARGIN = 40.0;
    private const CONTENT_W = 515.0;
    private const TOP = 750.0;
    private const BOTTOM = 64.0;
    private const BODY = 8.5;

    // ---------------------------------------------------------------- CSV

    public static function csv(array $report): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF"); // BOM so Excel reads UTF-8 (Arabic) correctly.
        $put = static function (array $row) use ($handle): void {
            fputcsv($handle, array_map([self::class, 'csvCell'], $row), ',', '"', '');
        };

        $ar = preg_match('/\p{Arabic}/u', (string) $report['title']) === 1;
        $label = static fn (string $en, string $arabic): string => $ar ? $arabic : $en;

        $put([$report['title']]);
        $put([$label('Period', 'الفترة'), $report['period']['from'] . ' to ' . $report['period']['to']]);
        $put([$label('Generated', 'أُنشئ'), $report['generated_at'] . ' - ' . $report['generated_by']]);
        $put([$label('Data source', 'مصدر البيانات'), $report['data_source']]);
        if (isset($report['completeness']['overall'])) {
            $put([$label('Data completeness', 'اكتمال البيانات'), $report['completeness']['overall']]);
        }
        $put([]);

        foreach ($report['sections'] as $section) {
            $put([strtoupper((string) $section['heading'])]);
            $put($section['columns']);
            foreach ($section['rows'] as $row) {
                $put(array_values($row));
            }
            if (!empty($section['note'])) {
                $put([$label('Note', 'ملاحظة'), $section['note']]);
            }
            $put([]);
        }

        $put([$label('METHODOLOGY', 'المنهجية')]);
        foreach ($report['methodology'] as $index => $line) {
            $put([($index + 1) . '. ' . $line]);
        }
        $put([]);
        $put([$label('LIMITATIONS', 'القيود'), $report['limitations']]);
        $put([]);
        $put([$label(
            'NeoShield report. Synthetic demonstration data. Every signal needs human review.',
            'تقرير NeoShield. بيانات تجريبية اصطناعية. كل إشارة تحتاج إلى مراجعة بشرية.'
        )]);

        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);
        return $content;
    }

    /** One CSV cell: plain text, no line breaks, no spreadsheet formula. */
    private static function csvCell(mixed $value): string
    {
        if (is_array($value)) {
            $value = json_encode($value);
        }
        $text = trim(preg_replace('/\s+/', ' ', (string) $value) ?? '');
        if ($text !== '' && strpbrk($text[0], '=+-@') !== false) {
            $text = "'" . $text; // Stop Excel from running the cell as a formula.
        }
        return $text;
    }

    // ---------------------------------------------------------------- PDF

    public static function pdf(array $report): string
    {
        $pages = [];
        $content = '';
        $y = self::TOP;

        $header = static function () use ($report): string {
            $ops = self::text(self::MARGIN, 792, 17, 'F2', 0.06, 0.15, 0.25, self::ascii((string) $report['title']));
            $meta = 'Period ' . $report['period']['from'] . ' to ' . $report['period']['to']
                . '   |   Generated ' . $report['generated_at']
                . '   |   By ' . $report['generated_by'];
            $ops .= self::text(self::MARGIN, 776, 8.5, 'F1', 0.39, 0.45, 0.53, self::ascii($meta));
            $ops .= self::rect(self::MARGIN, 768, self::CONTENT_W, 1.4, 0.06, 0.62, 0.55);
            return $ops;
        };

        $content .= $header();

        $newPage = static function () use (&$pages, &$content, &$y, $header): void {
            $pages[] = $content;
            $content = $header();
            $y = self::TOP;
        };

        // Table header row: wrapped labels, numbers aligned to the right.
        $drawTableHeader = static function (array $columns, array $widths, array $numeric, array $headerCells, float $height) use (&$content, &$y): void {
            $content .= self::rect(self::MARGIN, $y - $height, self::CONTENT_W, $height, 0.95, 0.97, 0.99);
            $x = self::MARGIN;
            foreach ($columns as $index => $column) {
                $lineY = $y - 10;
                foreach ($headerCells[$index] as $line) {
                    $lineWidth = strlen($line) * 0.62 * 7.6;
                    $lineX = $numeric[$index] ? $x + $widths[$index] - 4 - $lineWidth : $x + 4;
                    $content .= self::text($lineX, $lineY, 7.6, 'F2', 0.25, 0.33, 0.42, $line);
                    $lineY -= 9;
                }
                $x += $widths[$index];
            }
            $y -= $height;
        };

        // Summary strip: completeness and data source.
        $strip = 'Data completeness ' . ($report['completeness']['overall'] ?? 'n/a')
            . '   |   Source: ' . $report['data_source'];
        $content .= self::text(self::MARGIN, $y, 8.5, 'F1', 0.39, 0.45, 0.53, self::ascii($strip));
        $y -= 22;

        foreach ($report['sections'] as $section) {
            if ($y - 46 < self::BOTTOM) {
                $newPage();
            }
            $content .= self::text(self::MARGIN, $y, 10.5, 'F2', 0.06, 0.15, 0.25, self::ascii(strtoupper((string) $section['heading'])));
            $y -= 7;
            $content .= self::rect(self::MARGIN, $y, self::CONTENT_W, 0.7, 0.85, 0.89, 0.93);
            $y -= 15;

            $columns = array_values($section['columns']);
            $rows = array_map('array_values', $section['rows']);
            $layout = self::tableLayout($columns, $rows);
            $widths = $layout['widths'];
            $numeric = $layout['numeric'];

            $headerCells = [];
            $headerLines = 1;
            foreach ($columns as $index => $column) {
                // Bold capitals are wider than body text: allow 0.62 em per character.
                $budget = max(4, (int) floor(($widths[$index] - 8) / (0.62 * 7.6)));
                $headerCells[$index] = self::wrapText(self::ascii(strtoupper((string) $column)), $budget);
                $headerLines = max($headerLines, count($headerCells[$index]));
            }
            $headerHeight = 6 + $headerLines * 9;

            if ($y - $headerHeight - 14 < self::BOTTOM) {
                $newPage();
            }
            $drawTableHeader($columns, $widths, $numeric, $headerCells, $headerHeight);

            foreach ($rows as $rowIndex => $row) {
                $cells = [];
                $lineCount = 1;
                foreach ($columns as $index => $column) {
                    $value = $row[$index] ?? '';
                    $text = is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value);
                    $budget = max(4, (int) floor(($widths[$index] - 8) / (0.5 * self::BODY)));
                    $cells[$index] = self::wrapText(self::ascii($text), $budget);
                    $lineCount = max($lineCount, count($cells[$index]));
                }
                $height = 7 + $lineCount * 10.5;
                if ($y - $height < self::BOTTOM) {
                    $newPage();
                    $drawTableHeader($columns, $widths, $numeric, $headerCells, $headerHeight);
                }
                if ($rowIndex % 2 === 1) {
                    $content .= self::rect(self::MARGIN, $y - $height, self::CONTENT_W, $height, 0.975, 0.98, 0.985);
                }
                $x = self::MARGIN;
                foreach ($columns as $index => $column) {
                    $right = self::isNumeric((string) ($row[$index] ?? ''));
                    $lineY = $y - 11;
                    foreach ($cells[$index] as $line) {
                        $lineWidth = strlen($line) * 0.5 * self::BODY;
                        $lineX = $right ? $x + $widths[$index] - 4 - $lineWidth : $x + 4;
                        $content .= self::text($lineX, $lineY, self::BODY, 'F1', 0.13, 0.19, 0.25, $line);
                        $lineY -= 10.5;
                    }
                    $x += $widths[$index];
                }
                $y -= $height;
                $content .= self::rect(self::MARGIN, $y, self::CONTENT_W, 0.4, 0.88, 0.91, 0.94);
            }

            if (!empty($section['note'])) {
                $y -= 6;
                foreach (self::wrapText(self::ascii((string) $section['note']), 118) as $line) {
                    if ($y - 12 < self::BOTTOM) {
                        $newPage();
                    }
                    $content .= self::text(self::MARGIN, $y, 7.8, 'F1', 0.45, 0.5, 0.56, $line);
                    $y -= 10;
                }
            }
            $y -= 16;
        }

        // Methodology.
        if ($y - 60 < self::BOTTOM) {
            $newPage();
        }
        $content .= self::text(self::MARGIN, $y, 10.5, 'F2', 0.06, 0.15, 0.25, 'METHODOLOGY');
        $y -= 7;
        $content .= self::rect(self::MARGIN, $y, self::CONTENT_W, 0.7, 0.85, 0.89, 0.93);
        $y -= 15;
        foreach ($report['methodology'] as $line) {
            foreach (self::wrapText(self::ascii((string) $line), 104) as $part) {
                if ($y - 12 < self::BOTTOM) {
                    $newPage();
                }
                $content .= self::text(self::MARGIN + 2, $y, 8.2, 'F1', 0.2, 0.27, 0.34, '- ' . $part);
                $y -= 11;
            }
            $y -= 2;
        }

        // Limitations.
        $y -= 10;
        if ($y - 40 < self::BOTTOM) {
            $newPage();
        }
        $content .= self::text(self::MARGIN, $y, 10.5, 'F2', 0.06, 0.15, 0.25, 'LIMITATIONS');
        $y -= 7;
        $content .= self::rect(self::MARGIN, $y, self::CONTENT_W, 0.7, 0.85, 0.89, 0.93);
        $y -= 15;
        foreach (self::wrapText(self::ascii((string) $report['limitations']), 104) as $line) {
            if ($y - 12 < self::BOTTOM) {
                $newPage();
            }
            $content .= self::text(self::MARGIN + 2, $y, 8.2, 'F1', 0.2, 0.27, 0.34, $line);
            $y -= 11;
        }

        $pages[] = $content;

        // Footers.
        $total = count($pages);
        foreach ($pages as $index => $stream) {
            $pages[$index] = $stream
                . self::rect(self::MARGIN, 52, self::CONTENT_W, 0.5, 0.88, 0.91, 0.94)
                . self::text(self::MARGIN, 40, 7.4, 'F1', 0.5, 0.55, 0.6, 'NeoShield - synthetic demonstration data. Every signal needs human review.')
                . self::text(self::PAGE_W - self::MARGIN - 62, 40, 7.4, 'F1', 0.5, 0.55, 0.6, 'Page ' . ($index + 1) . ' of ' . $total);
        }

        return self::assemble($pages);
    }

    /**
     * Column widths in points and the columns that hold numbers.
     * A column is wide enough for its longest single word (codes, dates) and
     * for about two lines of its longest value.
     */
    private static function tableLayout(array $columns, array $rows): array
    {
        $weights = [];
        $numeric = [];
        foreach ($columns as $index => $column) {
            $longest = mb_strlen((string) $column);
            $longestWord = 0;
            foreach (explode(' ', (string) $column) as $word) {
                $longestWord = max($longestWord, mb_strlen($word));
            }
            $allNumeric = true;
            foreach ($rows as $row) {
                $value = $row[$index] ?? '';
                $text = is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value);
                $longest = max($longest, mb_strlen($text));
                foreach (explode(' ', $text) as $word) {
                    $longestWord = max($longestWord, mb_strlen($word));
                }
                if (!self::isNumeric($text)) {
                    $allNumeric = false;
                }
            }
            $numeric[$index] = $allNumeric && $rows !== [];
            $weights[$index] = max($longestWord + 1, min(44, (int) ceil($longest * 0.62)));
        }
        $sum = array_sum($weights) ?: 1;
        $widths = [];
        foreach ($weights as $index => $weight) {
            $widths[$index] = $weight / $sum * self::CONTENT_W;
        }
        return ['widths' => $widths, 'numeric' => $numeric];
    }

    private static function isNumeric(string $value): bool
    {
        return preg_match('/^-?[\d,]+(\.\d+)?%?$/', trim($value)) === 1;
    }

    /** Word wrap to a character budget. Long words are split. */
    private static function wrapText(string $text, int $maxChars): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        if ($text === '') {
            return [''];
        }
        $lines = [];
        $line = '';
        foreach (explode(' ', $text) as $word) {
            while (mb_strlen($word) > $maxChars) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                $lines[] = mb_substr($word, 0, $maxChars);
                $word = mb_substr($word, $maxChars);
            }
            $candidate = $line === '' ? $word : $line . ' ' . $word;
            if (mb_strlen($candidate) <= $maxChars) {
                $line = $candidate;
            } else {
                $lines[] = $line;
                $line = $word;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }
        return $lines;
    }

    /** Keep the PDF font set (WinAnsi) happy: map common punctuation, replace the rest. */
    private static function ascii(string $text): string
    {
        $text = strtr($text, [
            '–' => '-', '—' => '-', '·' => '-', '’' => "'", '‘' => "'",
            '“' => '"', '”' => '"', '…' => '...', '≥' => '>=', '≤' => '<=',
            '÷' => '/', '×' => 'x', '−' => '-', '°' => ' deg', '→' => '->',
        ]);
        $text = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
        return trim($text);
    }

    private static function escape(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }

    private static function text(float $x, float $y, float $size, string $font, float $r, float $g, float $b, string $value): string
    {
        if ($value === '') {
            return '';
        }
        return sprintf(
            "BT /%s %.2F Tf %.3F %.3F %.3F rg 1 0 0 1 %.2F %.2F Tm (%s) Tj ET\n",
            $font, $size, $r, $g, $b, $x, $y, self::escape($value)
        );
    }

    private static function rect(float $x, float $y, float $w, float $h, float $r, float $g, float $b): string
    {
        return sprintf("%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f\n", $r, $g, $b, $x, $y, $w, $h);
    }

    /** Writes the page tree, fonts, content streams and the cross-reference table. */
    private static function assemble(array $pages): string
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        $kids = [];
        $id = 5;
        foreach ($pages as $stream) {
            $pageId = $id++;
            $contentId = $id++;
            $kids[] = $pageId . ' 0 R';
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $contentId . ' 0 R >>';
            $objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pages) . ' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        $position = strlen($pdf);
        foreach ($objects as $number => $body) {
            $offsets[$number] = $position;
            $chunk = $number . " 0 obj\n" . $body . "\nendobj\n";
            $pdf .= $chunk;
            $position += strlen($chunk);
        }
        $xrefPosition = $position;
        $count = max(array_keys($objects)) + 1;
        $xref = "xref\n0 " . $count . "\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $xref .= isset($offsets[$i]) ? sprintf("%010d 00000 n \n", $offsets[$i]) : "0000000000 65535 f \n";
        }
        $pdf .= $xref;
        $pdf .= "trailer\n<< /Size " . $count . " /Root 1 0 R >>\nstartxref\n" . $xrefPosition . "\n%%EOF";
        return $pdf;
    }
}
