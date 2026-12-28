<?php

declare(strict_types=1);

namespace SchoolAdministration\Pdf;

require_once __DIR__ . '/../../lib/tfpdf/font/unifont/ttfonts.php';
require_once __DIR__ . '/../../lib/tfpdf/tfpdf.php';

/**
 * A PDF of headings and tables on A4, across or upright, made in PHP: it works on a
 * server without LibreOffice. Long texts wrap, a row may run over a page
 * end and the head of a table is repeated on every page.
 *
 * A cell is a text or ['text' => …, 'fill' => [r, g, b], 'color' => [r, g, b], 'align' => 'C', 'bold' => true].
 */
final class PdfTable extends \tFPDF
{
    private const FONT = 'DejaVu';
    private const LINE = 4.0;
    private const PADDING = 1.0;
    private const HEAD_FILL = [228, 234, 241];

    private float $size = 8.0;

    /** @param string $pageLabel "Seite %1$s von %2$s" */
    public function __construct(private readonly string $footer, private readonly string $pageLabel, string $orientation = 'L')
    {
        parent::__construct($orientation, 'mm', 'A4');
        // before the fonts: they then keep the digits of the number of pages
        $this->AliasNbPages();
        $this->AddFont(self::FONT, '', 'DejaVuSansCondensed.ttf', true);
        $this->AddFont(self::FONT, 'B', 'DejaVuSansCondensed-Bold.ttf', true);
        $this->SetMargins(12, 12, 12);
        $this->SetAutoPageBreak(false);
        $this->SetDrawColor(200, 200, 200);
        $this->SetLineWidth(0.15);
        $this->AddPage();
    }

    // Name and signature given by the library
    public function Footer(): void
    {
        $this->SetY(-10);
        $this->SetFont(self::FONT, '', 7);
        $this->SetTextColor(90, 90, 90);
        $this->Cell($this->width() - 40, 5, $this->footer);
        $this->Cell(0, 5, sprintf($this->pageLabel, $this->PageNo(), $this->AliasNbPages), 0, 0, 'R');
        $this->SetTextColor(0, 0, 0);
    }

    public function bytes(): string
    {
        return (string) $this->Output('S');
    }

    public function newPage(): void
    {
        $this->AddPage();
    }

    public function heading(string $text, float $size = 12): void
    {
        $this->need($size + 14);
        $this->SetFont(self::FONT, 'B', $size);
        $this->Cell(0, $size * 0.6, $text, 0, 1);
        $this->Ln(1);
    }

    public function paragraph(string $text, float $size = 8.5): void
    {
        $this->SetFont(self::FONT, '', $size);
        foreach ($this->lines($text, $this->width()) as $line) {
            $this->need(self::LINE + 0.6);
            $this->Cell(0, self::LINE + 0.6, $line, 0, 1);
        }
        $this->Ln(1.5);
    }

    /** Text pieces beside each other, each on its colour (a legend). @param list<array<string, mixed>> $cells */
    public function chips(array $cells): void
    {
        $this->SetFont(self::FONT, '', 8);
        foreach ($cells as $cell) {
            $w = $this->GetStringWidth($cell['text']) + 4;
            if ($this->GetX() + $w > $this->GetPageWidth() - 12) {
                $this->Ln(6);
            }
            $this->colors($cell);
            $this->Cell($w, 5, $cell['text'], 0, 0, 'C', isset($cell['fill']));
            $this->Cell(1.5, 5, '');
        }
        $this->SetTextColor(0, 0, 0);
        $this->Ln(8);
    }

    /**
     * @param list<float> $widths shares; they fill the page, or are mm with $exact
     * @param list<string|array<string, mixed>> $head
     * @param iterable<list<string|array<string, mixed>>> $rows a row with one cell runs over the whole table
     */
    public function table(array $widths, array $head, iterable $rows, float $size = 8.0, bool $exact = false): void
    {
        $this->size = $size;
        if (!$exact) {
            $sum = array_sum($widths);
            $widths = array_map(fn(float|int $w): float => $w / $sum * $this->width(), $widths);
        }
        $head = array_map(static fn(string|array $c): array => (is_array($c) ? $c : ['text' => $c]) + ['bold' => true, 'fill' => self::HEAD_FILL], $head);
        $this->need(18);
        if ($head !== []) {
            $this->row($widths, $head, null);
        }
        foreach ($rows as $row) {
            if (count($row) === 1) {
                // a heading inside the table stays with the row after it
                $this->needOrRepeat(14, $widths, $head);
                $this->row([array_sum($widths)], $row, null);
                continue;
            }
            $this->row($widths, $row, $head === [] ? null : $head);
        }
        $this->Ln(5);
    }

    /** Width between the margins. */
    public function width(): float
    {
        return $this->GetPageWidth() - 24;
    }

    /**
     * @param list<float> $widths
     * @param list<string|array<string, mixed>> $cells
     * @param list<array<string, mixed>>|null $head repeated on a new page
     */
    private function row(array $widths, array $cells, ?array $head): void
    {
        $wrapped = [];
        foreach ($cells as $i => $cell) {
            $cell = is_array($cell) ? $cell : ['text' => $cell];
            $this->SetFont(self::FONT, ($cell['bold'] ?? false) ? 'B' : '', $this->size);
            $wrapped[$i] = [$cell, $this->lines((string) $cell['text'], $widths[$i] - 2 * self::PADDING)];
        }
        $lines = max(1, ...array_map(static fn(array $w): int => count($w[1]), $wrapped));
        $from = 0;
        while ($from < $lines) {
            $fits = (int) floor(($this->bottom() - $this->GetY() - 2 * self::PADDING) / self::LINE);
            // a short row is never cut, a long one only with a few lines on each side
            if ($fits < min($lines - $from, 8)) {
                $this->AddPage();
                if ($head !== null) {
                    $this->row($widths, $head, null);
                }
                $fits = (int) floor(($this->bottom() - $this->GetY() - 2 * self::PADDING) / self::LINE);
            }
            $now = min($lines - $from, max(1, $fits));
            $height = $now * self::LINE + 2 * self::PADDING;
            $x = 12.0;
            $y = $this->GetY();
            foreach ($wrapped as $i => [$cell, $text]) {
                $this->colors($cell);
                $this->Rect($x, $y, $widths[$i], $height, isset($cell['fill']) ? 'DF' : 'D');
                $this->SetFont(self::FONT, ($cell['bold'] ?? false) ? 'B' : '', $this->size);
                foreach (array_slice($text, $from, $now) as $n => $line) {
                    $this->SetXY($x + self::PADDING, $y + self::PADDING + $n * self::LINE);
                    $this->Cell($widths[$i] - 2 * self::PADDING, self::LINE, $line, 0, 0, $cell['align'] ?? 'L');
                }
                $x += $widths[$i];
            }
            $this->SetTextColor(0, 0, 0);
            $this->SetXY(12, $y + $height);
            $from += $now;
        }
    }

    /** @param array<string, mixed> $cell */
    private function colors(array $cell): void
    {
        if (isset($cell['fill'])) {
            $this->SetFillColor(...$cell['fill']);
        }
        $this->SetTextColor(...($cell['color'] ?? [0, 0, 0]));
    }

    private function bottom(): float
    {
        return $this->GetPageHeight() - 12;
    }

    private function need(float $height): void
    {
        if ($this->GetY() + $height > $this->bottom()) {
            $this->AddPage();
        }
    }

    /** @param list<float> $widths @param list<array<string, mixed>> $head */
    private function needOrRepeat(float $height, array $widths, array $head): void
    {
        if ($this->GetY() + $height > $this->bottom()) {
            $this->AddPage();
            $this->row($widths, $head, null);
        }
    }

    /** The text in lines that fit, in the current font. @return list<string> */
    private function lines(string $text, float $width): array
    {
        $lines = [];
        // the cells of the library have an inner margin of their own
        $width -= 2 * $this->cMargin;
        foreach (preg_split('/\R/u', trim($text)) ?: [''] as $paragraph) {
            $line = '';
            foreach (explode(' ', $paragraph) as $word) {
                $longer = $line === '' ? $word : $line . ' ' . $word;
                if ($this->GetStringWidth($longer) <= $width) {
                    $line = $longer;
                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
                while (mb_strlen($word) > 1 && $this->GetStringWidth($word) > $width) {
                    $n = mb_strlen($word) - 1;
                    while ($n > 1 && $this->GetStringWidth(mb_substr($word, 0, $n)) > $width) {
                        $n--;
                    }
                    $lines[] = mb_substr($word, 0, $n);
                    $word = mb_substr($word, $n);
                }
                $line = $word;
            }
            $lines[] = $line;
        }
        return $lines;
    }
}
