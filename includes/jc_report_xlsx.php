<?php
// ============================================================
// JC Fitness — branded report workbooks on top of includes/jc_xlsx.php.
// Used by includes/report_export.php (Reports), includes/analytics_export.php
// (Analytics) and the Payments / Attendance exports, so every download has the
// same layout ("Report sheet + lists"):
//
//   Summary sheet   reads and prints like a report:
//                   black/red JC banner (report · branch · period) · KPI cards ·
//                   numbered sections — each table with its own chart right
//                   beside it (a wider table gets the chart under it) ·
//                   Highlights · How these numbers are counted
//   List sheets     every row behind the summary (all payments, all new members…):
//                   the banner, one line on what is in it, a styled table with a
//                   frozen header, filter arrows and print titles
//
// The Summary is a fixed grid so tables and charts line up from section to
// section: A margin · B label (30) · C–N twelve value columns (12.5) · O margin.
// A table of up to 6 columns sits in B–G with its chart in H–N; wider tables
// span B–N. Charts read the table cells next to them, so a chart always shows
// the table's numbers. Sections never split across printed pages (manual page
// breaks, landscape, one page wide).
// ============================================================

require_once __DIR__ . '/jc_xlsx.php';

if (!class_exists('JcReportXlsx')) {

final class JcReportXlsx
{
    public const FMT = [
        'money'  => '"₱"#,##0.00',
        'money0' => '"₱"#,##0',
        'int'    => '#,##0',
        'signed' => '+#,##0;-#,##0;0',
        'pct'    => '0.0%',
        'dec'    => '0.00',
        'rating' => '0.00',
        'date'   => 'mmm d, yyyy',
        'text'   => null,
    ];
    /** Compact peso formats for chart axes / data labels: ₱1.2M · ₱850k · ₱900 */
    public const MONEY_AXIS  = '[>=1000000]"₱"0.0,,"M";[>=1000]"₱"0,"k";"₱"0';
    public const MONEY_LABEL = '[>=1000000]"₱"0.00,,"M";[>=1000]"₱"0.0,"k";"₱"0';
    public const TONE = ['success' => '16A34A', 'info' => '3B82F6', 'warning' => 'F59E0B', 'brand' => 'DC3545', 'neutral' => 'ADB5BD', 'accent' => '7C3AED'];
    public const C = ['brand' => 'DC3545', 'info' => '3B82F6', 'success' => '16A34A', 'warning' => 'F59E0B', 'accent' => '7C3AED', 'muted' => '6C757D', 'faint' => 'ADB5BD'];

    // The Summary grid (column widths in characters)
    private const W_MARGIN   = 2.5;
    private const W_LABEL    = 30;
    private const W_VALUE    = 12.5;
    private const VALUE_COLS = 12;
    private const COL_FIRST  = 2;    // B
    private const COL_LAST   = 14;   // N
    private const COL_EDGE   = 15;   // O (a chart ending at O's left edge ends at N's right edge)
    private const SIDE_COLS  = 6;    // a table this wide or narrower sits beside its chart (B–G), the chart takes H–N
    private const CHART_COL  = 8;    // H
    // Printable area, landscape, the tighter of Letter and A4 (0.4" side margins; 0.5" top, 0.6" bottom)
    private const PAGE_W_PX = 979;
    private const PAGE_H_PT = 516;

    public JcXlsx $x;
    private string $report;
    private string $filterLine;
    private string $stamp;
    private string $footer;
    private ?JcXlsxSheet $sum = null;
    private int $sumRow = 1;
    private int $sectionNo = 0;
    private float $pageCap = 600;    // sheet points that fit on one printed page at the fit-to-width scale
    private float $pageUsed = 0;
    private array $cursor = [];

    public function __construct(string $report, string $filterLine, array $meta = [])
    {
        $this->report = $report;
        $this->filterLine = $filterLine;
        $this->stamp = 'Generated ' . date('M j, Y, g:i A') . (!empty($meta['by']) ? ' by ' . $meta['by'] : '');
        $this->footer = 'JC Fitness · ' . $report . ' · ' . $filterLine;
        $this->x = new JcXlsx(['title' => 'JC Fitness ' . $report, 'subject' => $report . ' — ' . $filterLine]);
    }

    // ── Shared pieces ───────────────────────────────────────────────────────

    private function banner(JcXlsxSheet $sh, string $title, string $sub, int $c1, int $c2): void
    {
        $sh->styleRange(1, $c1, 2, $c2, ['fill' => '111827'])->styleRange(3, $c1, 3, $c2, ['fill' => 'DC3545']);
        $sh->set(1, $c1, $title, ['b' => 1, 'sz' => 15, 'color' => 'FFFFFF', 'fill' => '111827', 'v' => 'center', 'indent' => 1])->merge(1, $c1, 1, $c2)->height(1, 32);
        $sh->set(2, $c1, $sub, ['sz' => 10, 'color' => 'CBD5E1', 'fill' => '111827', 'v' => 'top', 'indent' => 1])->merge(2, $c1, 2, $c2)->height(2, 20);
        $sh->merge(3, $c1, 3, $c2)->height(3, 3.75);
    }

    /** 'RRGGBB' mixed toward white by $amount (0 = unchanged, 1 = white). */
    public static function tint(string $hex, float $amount): string
    {
        $out = '';
        foreach (str_split(substr($hex, 0, 6), 2) as $h) $out .= sprintf('%02X', (int)round(hexdec($h) + (255 - hexdec($h)) * $amount));
        return $out;
    }

    /** Rough wrapped-text row height (merged cells never auto-fit). */
    private static function fitHeight(string $text, float $widthPx, float $sz = 9): float
    {
        $cpl = max(20, (int)floor($widthPx / ($sz * 0.62)));
        $lines = 0;
        foreach (preg_split('/\R/', $text) as $para) $lines += max(1, (int)ceil(mb_strlen($para) / $cpl));
        return max($sz * 1.7, $lines * $sz * 1.42 + 4);
    }

    private function sheetPx(JcXlsxSheet $sh, int $c1, int $c2): float
    {
        $px = 0;
        for ($c = $c1; $c <= $c2; $c++) $px += JcXlsx::colPx($sh->colW[$c] ?? 8.43);
        return $px;
    }

    /** Points the rows $r1..$r2 take (15 = Excel's default row). */
    private static function rowsPt(JcXlsxSheet $sh, int $r1, int $r2): float
    {
        $pt = 0;
        for ($r = $r1; $r <= $r2; $r++) $pt += $sh->rowH[$r] ?? 15;
        return $pt;
    }

    // ── Summary ─────────────────────────────────────────────────────────────

    /**
     * The Summary sheet with the KPI cards. $kpis: [['label', 'value' (number|string), 'fmt' (FMT key),
     * 'note', 'tone' (TONE key), 'delta' => ['text', 'dir' => up|down|flat, 'good' => bool] (optional)]].
     */
    public function summary(array $kpis): JcXlsxSheet
    {
        $sh = $this->x->sheet('Summary', ['tab' => 'DC3545', 'fitHeight' => 0, 'landscape' => true, 'footer' => $this->footer]);
        $this->sum = $sh;
        $widths = [self::W_MARGIN, self::W_LABEL];
        for ($i = 0; $i < self::VALUE_COLS; $i++) $widths[] = self::W_VALUE;
        $widths[] = self::W_MARGIN;
        $sh->widths($widths);
        $this->banner($sh, $this->report, (stripos($this->filterLine, 'JC Fitness') === 0 ? '' : 'JC Fitness  ·  ') . $this->filterLine, 1, self::COL_EDGE);
        $sh->set(4, self::COL_FIRST, $this->stamp, ['sz' => 9, 'i' => 1, 'color' => '6B7280', 'v' => 'center'])->height(4, 22);

        $r = 6;
        if ($kpis) {
            $hasDelta = (bool)array_filter($kpis, fn($k) => !empty($k['delta']));
            $rLabel = $r; $rValue = $r + 1; $rDelta = $hasDelta ? $r + 2 : null; $rNote = $r + ($hasDelta ? 3 : 2);
            $sh->height($r - 1, 6)->height($rLabel, 24)->height($rValue, 34)->height($rNote, 34);
            if ($rDelta) $sh->height($rDelta, 17);
            $gap = 'thick:FFFFFF';   // a white edge between neighbouring cards
            foreach ($this->packCards(count($kpis)) as $i => [$c1, $c2]) {
                $k = array_values($kpis)[$i];
                $tone = self::TONE[$k['tone'] ?? 'neutral'] ?? self::TONE['neutral'];
                $card = ['fill' => 'F8F9FA', 'indent' => 1];
                $side = ['l' => $gap, 'r' => $gap];
                $sh->styleRange($rLabel, $c1, $rNote, $c2, $card + ['border' => $side]);
                $sh->set($rLabel, $c1, mb_strtoupper((string)$k['label']), $card + ['sz' => 8.5, 'b' => 1, 'color' => '6B7280', 'v' => 'bottom', 'border' => $side + ['t' => 'thick:' . $tone]])
                   ->styleRange($rLabel, $c1 + 1, $rLabel, $c2, $card + ['border' => $side + ['t' => 'thick:' . $tone]])->merge($rLabel, $c1, $rLabel, $c2);
                $val = $k['value'];
                $isText = is_string($val);
                $sh->set($rValue, $c1, $val ?? '—', $card + ['sz' => $isText && mb_strlen($val) > 12 ? 14 : 20, 'b' => 1, 'color' => '111827', 'v' => 'center', 'h' => 'left',
                                                            'fmt' => $isText ? null : (self::FMT[$k['fmt'] ?? 'int'] ?? null), 'border' => $side])->merge($rValue, $c1, $rValue, $c2);
                if ($rDelta) {
                    $d = $k['delta'] ?? null;
                    $col = !$d || $d['dir'] === 'flat' ? '6B7280' : ((($d['dir'] === 'up') === ($d['good'] ?? true)) ? '15803D' : 'B91C1C');
                    $arrow = !$d ? '' : ($d['dir'] === 'up' ? '▲ ' : ($d['dir'] === 'down' ? '▼ ' : ''));
                    $sh->set($rDelta, $c1, $d ? $arrow . $d['text'] : 'No comparison', $card + ['sz' => 9, 'b' => 1, 'color' => $col, 'v' => 'center', 'border' => $side])->merge($rDelta, $c1, $rDelta, $c2);
                }
                $sh->set($rNote, $c1, (string)($k['note'] ?? ''), $card + ['sz' => 8.5, 'color' => '6B7280', 'v' => 'top', 'wrap' => 1, 'border' => $side + ['b' => 'thin:E5E7EB']])
                   ->styleRange($rNote, $c1 + 1, $rNote, $c2, $card + ['border' => $side + ['b' => 'thin:E5E7EB']])->merge($rNote, $c1, $rNote, $c2);
            }
            $r = $rNote + 1;
            $sh->height($r, 14);
        }
        $this->sumRow = $r + 1;
        // fit-to-width scale → how much of the sheet one printed page holds (a little slack for rounding)
        $scale = min(1.0, self::PAGE_W_PX / max(1, $this->sheetPx($sh, 1, self::COL_EDGE)));
        $this->pageCap = self::PAGE_H_PT / $scale * 0.93;
        $this->pageUsed = self::rowsPt($sh, 1, $this->sumRow - 1);
        return $sh;
    }

    /**
     * KPI card spans [[c1, c2], …] across B–N, as even as the grid allows: a card ends at the column
     * that brings it (plus half a column) to its share of the width; every card gets a column at least.
     */
    private function packCards(int $n): array
    {
        $cols = range(self::COL_FIRST, self::COL_LAST);
        $n = max(1, min($n, count($cols)));
        $px = array_map(fn($c) => JcXlsx::colPx($this->sum->colW[$c] ?? 8.43), $cols);
        $total = array_sum($px);
        $spans = []; $start = 0; $acc = 0;
        foreach ($cols as $i => $c) {
            $k = count($spans);
            if ($k === $n - 1) break;   // the last card takes the rest
            $acc += $px[$i];
            if ($acc + $px[$i] / 2 >= $total * ($k + 1) / $n || count($cols) - $i - 1 === $n - $k - 1) {
                $spans[] = [$cols[$start], $c];
                $start = $i + 1;
            }
        }
        $spans[] = [$cols[$start], self::COL_LAST];
        return $spans;
    }

    /**
     * One numbered section of the Summary: heading, a line on what it counts, the table, and its chart.
     * $cols / $rows as table(). $chart: null, a chart spec, or fn(JcXlsxSheet $sh, array $t, array $extra) → ?spec
     * (use JcReportXlsx::ser() / cat() with that $sh / $t). The chart has no title of its own — the heading names it.
     * $o: empty (text when no rows), totalLabel, rowFill, cellFmt, wide (chart under the table even when it is
     *     narrow), chartRows (chart height in rows, default fits the table, at least 14),
     *     then: [['title', 'cols', 'rows', 'empty', 'cellFmt'], …] more tables under the first (the chart stays beside them all).
     * Returns the first table (table()) + 'sheet' + 'extra' (the other tables).
     */
    public function section(string $title, string $note, array $cols, array $rows, $chart = null, array $o = []): array
    {
        $sh = $this->sum ?? $this->summary([]);
        $nc = count($cols);
        $wide = $nc > self::SIDE_COLS || !empty($o['wide']);
        $n = max(1, count($rows));
        $hasTotal = (bool)array_filter($cols, fn($c) => array_key_exists('total', $c)) && count($rows) > 0;
        $chartRows = (int)($o['chartRows'] ?? max(14, min(30, $n + 4)));
        $noteW = $this->sheetPx($sh, self::COL_FIRST, self::COL_LAST);
        $noteH = $note !== '' ? self::fitHeight($note, $noteW, 9) : 0;
        // keep the section on one printed page
        $tableH = 22 + 15 * $n + ($hasTotal ? 18 : 0);
        foreach (($o['then'] ?? []) as $x) $tableH += 20 + 22 + 15 * max(1, count($x['rows'] ?? [])) + 18 + 15;
        $estimate = 24 + $noteH + 6 + ($chart ? ($wide ? $tableH + 15 + 15 * $chartRows : max($tableH, 15 * $chartRows)) : $tableH) + 14;
        if ($this->pageUsed > 140 && $this->pageUsed + $estimate > $this->pageCap) {
            $sh->pageBreak($this->sumRow);
            $this->pageUsed = 0;
        }
        $start = $this->sumRow;
        $r = $start;
        $this->sectionNo++;
        $sh->set($r, self::COL_FIRST, $this->sectionNo . '   ' . $title, ['b' => 1, 'sz' => 12, 'color' => '111827', 'v' => 'bottom', 'border' => ['b' => 'medium:DC3545']])
           ->styleRange($r, self::COL_FIRST + 1, $r, self::COL_LAST, ['border' => ['b' => 'thin:D1D5DB']])->height($r, 24);
        $r++;
        if ($note !== '') {
            $sh->set($r, self::COL_FIRST, $note, ['sz' => 9, 'color' => '6B7280', 'wrap' => 1, 'v' => 'top'])->merge($r, self::COL_FIRST, $r, self::COL_LAST)->height($r, $noteH);
            $r++;
        }
        $sh->height($r, 6);
        $r++;
        $tOpt = ['row' => $r, 'col' => self::COL_FIRST, 'fixedWidths' => true] + array_intersect_key($o, array_flip(['empty', 'totalLabel', 'rowFill', 'cellFmt']));
        $t = $this->table($sh, $cols, $rows, $tOpt);
        $end = $t['next'] - 2;   // last row the table used
        $extra = [];
        foreach (($o['then'] ?? []) as $x) {
            $tx = $this->table($sh, $x['cols'], $x['rows'], ['row' => $end + 2, 'col' => self::COL_FIRST, 'fixedWidths' => true, 'title' => $x['title'] ?? null,
                                                           'empty' => $x['empty'] ?? 'Nothing in this period', 'cellFmt' => $x['cellFmt'] ?? null]);
            $extra[] = $tx;
            $end = $tx['next'] - 2;
        }
        $spec = is_callable($chart) ? $chart($sh, $t, $extra) : $chart;
        if ($spec && $t['n'] > 0) {
            $spec += ['title' => ''];
            if ($wide) {
                $cr = $end + 2;
                $sh->height($end + 1, 10);
                $sh->chart($spec, [$cr, self::COL_FIRST, 0, 0], [$cr + $chartRows, self::COL_EDGE, 0, 0]);
                for ($i = $cr; $i < $cr + $chartRows; $i++) if (!isset($sh->rowH[$i])) $sh->height($i, 15);
                $end = $cr + $chartRows - 1;
            } else {
                $top = $t['title'] ?? $t['head'];
                $span = max($chartRows, $end - $top + 1);
                $sh->chart($spec, [$top, self::CHART_COL, 0, 14], [$top + $span, self::COL_EDGE, 0, 0]);
                for ($i = $top; $i < $top + $span; $i++) if (!isset($sh->rowH[$i])) $sh->height($i, 15);
                $end = max($end, $top + $span - 1);
            }
        }
        $sh->height($end + 1, 16);
        $this->sumRow = $end + 2;
        $this->pageUsed += self::rowsPt($sh, $start, $end + 1);
        return $t + ['sheet' => $sh, 'extra' => $extra];
    }

    /** Highlights (plain-words bullets) and How these numbers are counted, under the sections. */
    public function notes(array $highlights, array $howCounted = []): void
    {
        $this->summaryText('Highlights', $highlights, 'bullets');
        $this->summaryText('How these numbers are counted', $howCounted, 'notes');
    }

    private function summaryText(string $title, array $lines, string $kind): void
    {
        $sh = $this->sum;
        $lines = array_values(array_filter($lines, fn($l) => trim((string)$l) !== ''));
        if (!$sh || !$lines) return;
        $w = $this->sheetPx($sh, self::COL_FIRST, self::COL_LAST);
        $sz = $kind === 'notes' ? 9 : 10;
        // one row per line, so Excel can carry the rest over to the next page on its own: break here only
        // when the title and its first line wouldn't fit (no title alone at the foot of a page)
        $h = 22 + 5 + self::fitHeight(($kind === 'notes' ? '' : '•  ') . $lines[0], $w, $sz);
        if ($this->pageUsed > 140 && $this->pageUsed + $h > $this->pageCap) { $sh->pageBreak($this->sumRow); $this->pageUsed = 0; }
        $start = $r = $this->sumRow;
        $sh->set($r, self::COL_FIRST, $title, ['b' => 1, 'sz' => 11, 'color' => '111827', 'v' => 'bottom', 'border' => ['b' => 'thin:E5E7EB']])
           ->styleRange($r, self::COL_FIRST + 1, $r, self::COL_LAST, ['border' => ['b' => 'thin:E5E7EB']])->height($r, 22);
        $r++;
        $sh->height($r, 5);
        $r++;
        foreach ($lines as $line) {
            $text = ($kind === 'notes' ? '' : '•  ') . $line;
            $sh->set($r, self::COL_FIRST, $text, ['sz' => $sz, 'color' => $kind === 'notes' ? '6B7280' : '1F2937', 'wrap' => 1, 'v' => 'top'])
               ->merge($r, self::COL_FIRST, $r, self::COL_LAST)->height($r, self::fitHeight($text, $w, $sz));
            $r++;
        }
        $sh->height($r, 10);
        $this->sumRow = $r + 1;
        $this->pageUsed += self::rowsPt($sh, $start, $r);
    }

    // ── List sheets ─────────────────────────────────────────────────────────

    /** A data sheet with the banner and a one-line description. The first table goes on row 7 or so. */
    public function sheet(string $name, string $heading, string $desc, int $cols, array $opt = []): JcXlsxSheet
    {
        $sh = $this->x->sheet($name, $opt + ['tab' => '495057', 'footer' => $this->footer]);
        $cols = max(4, $cols);
        $this->banner($sh, $heading, $this->report . '  ·  ' . $this->filterLine, 1, $cols);
        $sh->height(4, 6);
        $r = 5;
        if ($desc !== '') {
            $sh->set($r, 1, $desc, ['sz' => 9, 'color' => '6B7280', 'wrap' => 1, 'v' => 'top'])->merge($r, 1, $r, $cols);
            $sh->height($r, self::fitHeight($desc, max(400, 7 * 12 * $cols), 9));
            $r++;
        }
        $sh->set($r, 1, $this->stamp, ['sz' => 8, 'i' => 1, 'color' => '9CA3AF'])->height($r, 14);
        $this->cursor[spl_object_id($sh)] = $r + 2;
        $sh->height($r + 1, 8);
        return $sh;
    }

    /** Every row behind the summary, on its own sheet: frozen header, filter arrows, print titles. Returns table(). */
    public function listSheet(string $name, string $heading, string $note, array $cols, array $rows, array $o = []): array
    {
        $sh = $this->sheet($name, $heading, $note, count($cols));
        return $this->table($sh, $cols, $rows, $o + ['freeze' => true, 'filter' => true, 'printTitles' => true]) + ['sheet' => $sh];
    }

    /**
     * Styled table. $cols: [['label', 'fmt' (FMT key), 'w' (width), 'total' ('sum' | 'label' | value | null),
     *   'bar' (colour: data bar, share columns), 'barMax' (e.g. 1 for shares), 'wrap', 'muted', 'color' (fn(row) → hex|null), 'bold' (fn(row) → bool)]].
     * $rows: row value lists; 'date' cells take 'Y-m-d' strings, 'pct' cells fractions (0.42).
     * $o: title, row (default: the sheet cursor), col, freeze, filter, totalLabel, empty (text when no rows), printTitles,
     *     rowFill (fn(row) → hex|null), cellFmt (fn(row, colIndex) → FMT key|null: a mixed-format column),
     *     fixedWidths (true: keep the sheet's column widths — the Summary grid).
     * Returns ['title' (row|null), 'head', 'first', 'last', 'total', 'next', 'n', 'col' (1-based first column)].
     */
    public function table(JcXlsxSheet $sh, array $cols, array $rows, array $o = []): array
    {
        $id = spl_object_id($sh);
        $r = $o['row'] ?? ($this->cursor[$id] ?? 1);
        $c0 = $o['col'] ?? 1;
        $nc = count($cols);
        $titleRow = null;
        if (!empty($o['title'])) {
            $titleRow = $r;
            $sh->set($r, $c0, $o['title'], ['b' => 1, 'sz' => 10.5, 'color' => '374151', 'v' => 'bottom'])->height($r, 20);
            $r++;
        }
        if (empty($o['fixedWidths'])) {
            foreach ($cols as $i => $col) {
                if (!empty($col['w'])) $sh->width($c0 + $i, max($sh->colW[$c0 + $i] ?? 0, (float)$col['w']));
            }
        }
        $num = fn($col) => in_array($col['fmt'] ?? 'text', ['money', 'money0', 'int', 'signed', 'pct', 'dec', 'rating'], true);
        // header
        $head = $r;
        foreach ($cols as $i => $col) {
            $sh->set($r, $c0 + $i, $col['label'] ?? '', ['b' => 1, 'sz' => 9.5, 'color' => '374151', 'fill' => 'F1F3F5', 'v' => 'center', 'wrap' => 1,
                                                         'h' => $num($col) ? 'right' : 'left', 'border' => ['b' => 'thin:CED4DA', 't' => 'thin:E5E7EB']]);
        }
        $sh->height($r, 22);
        $r++;
        $first = $r;
        $n = 0;
        foreach ($rows as $row) {
            $row = array_values($row);
            foreach ($cols as $i => $col) {
                $v = $row[$i] ?? null;
                $fmt = $col['fmt'] ?? 'text';
                if (!empty($o['cellFmt']) && ($cf = ($o['cellFmt'])($row, $i))) $fmt = $cf;
                if ($fmt === 'date' && is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v)) $v = JcXlsx::date($v);   // other text ("Never") stays as is
                $isNum = in_array($fmt, ['money', 'money0', 'int', 'signed', 'pct', 'dec', 'rating'], true);
                if ($v === null) $v = $isNum ? null : '—';
                $st = ['sz' => 10, 'color' => !empty($col['muted']) ? '6B7280' : '1F2937', 'v' => 'center', 'border' => ['b' => 'thin:EDEFF2'],
                       'fmt' => self::FMT[$fmt] ?? null, 'h' => $isNum || $num($col) ? 'right' : ($fmt === 'date' ? 'left' : null), 'wrap' => !empty($col['wrap'])];
                if ($v === '—') $st['color'] = 'ADB5BD';
                if (!empty($col['color']) && is_callable($col['color']) && ($cc = ($col['color'])($row))) $st['color'] = $cc;
                if (!empty($col['bold']) && is_callable($col['bold']) && ($col['bold'])($row)) $st['b'] = 1;
                if (!empty($o['rowFill']) && ($rf = ($o['rowFill'])($row))) $st['fill'] = $rf;
                $sh->set($r, $c0 + $i, $v, $st);
            }
            $r++; $n++;
        }
        if ($n === 0) {
            $sh->set($r, $c0, $o['empty'] ?? 'Nothing in this period', ['sz' => 10, 'i' => 1, 'color' => '9CA3AF', 'border' => ['b' => 'thin:EDEFF2']])
               ->styleRange($r, $c0 + 1, $r, $c0 + $nc - 1, ['border' => ['b' => 'thin:EDEFF2']])->merge($r, $c0, $r, $c0 + $nc - 1);
            $r++;
        }
        $last = $n ? $r - 1 : $first - 1;
        $total = null;
        if ($n && array_filter($cols, fn($c) => array_key_exists('total', $c))) {
            $total = $r;
            foreach ($cols as $i => $col) {
                $t = $col['total'] ?? null;
                $fmt = $col['fmt'] ?? 'text';
                $st = ['b' => 1, 'sz' => 10, 'color' => '111827', 'fill' => 'F8F9FA', 'v' => 'center', 'fmt' => self::FMT[$fmt] ?? null,
                       'h' => $num($col) ? 'right' : null, 'border' => ['t' => 'thin:ADB5BD', 'b' => 'thin:CED4DA']];
                $L = JcXlsx::col($c0 + $i);
                if ($i === 0 && ($t === null || $t === 'label')) $v = $o['totalLabel'] ?? 'Total';
                elseif ($t === 'sum') $v = JcXlsx::f("SUM({$L}{$first}:{$L}{$last})", array_sum(array_map(fn($row) => (float)(array_values($row)[$i] ?? 0), $rows)));
                elseif (is_array($t) && isset($t['f'])) $v = $t;
                else $v = $t;
                $sh->set($r, $c0 + $i, $v, $st);
            }
            $sh->height($r, 18);
            $r++;
        }
        foreach ($cols as $i => $col) {
            // a light tint of the colour, so the number drawn over the bar stays readable
            if (!empty($col['bar']) && $n) $sh->dataBar($first, $c0 + $i, $last, self::tint($col['bar'], 0.6), 0, $col['barMax'] ?? null);
        }
        if (!empty($o['freeze'])) $sh->freeze($head + 1);
        if (!empty($o['filter']) && $n) $sh->autoFilter($head, $c0, $last, $c0 + $nc - 1);
        if (!empty($o['printTitles'])) $sh->printTitles($head, $head);
        $this->cursor[$id] = $r + 1;
        return ['title' => $titleRow, 'head' => $head, 'first' => $first, 'last' => $last, 'total' => $total, 'next' => $r + 1, 'n' => $n, 'col' => $c0];
    }

    // ── Chart spec helpers (ranges point at the table cells) ───────────────

    /** Series over a table column: $t = table() result, $i = 0-based column index. */
    public static function ser(JcXlsxSheet $sh, array $t, int $i, array $extra = []): array
    {
        return $extra + ['nameRef' => [$sh, $t['head'], $t['col'] + $i], 'ref' => [$sh, $t['first'], $t['col'] + $i, $t['last']]];
    }

    public static function cat(JcXlsxSheet $sh, array $t, int $i = 0): array { return [$sh, $t['first'], $t['col'] + $i, $t['last']]; }

    // ── Output ──────────────────────────────────────────────────────────────

    public function saveAs(string $path): bool { return $this->x->saveAs($path); }
    public function download(string $filename): void { $this->x->download($filename); }
}

} // class_exists guard
