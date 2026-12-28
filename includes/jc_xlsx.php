<?php
// ============================================================
// JC Fitness — JcXlsx: a small, dependency-free .xlsx writer with native
// Excel charts. Pure PHP (this XAMPP has ext-zip disabled): the package is
// zipped here with gzdeflate.
//
//   $x  = new JcXlsx(['title' => 'Revenue Report']);
//   $sh = $x->sheet('By Plan', ['tab' => 'DC3545', 'grid' => false]);
//   $sh->set(1, 1, 'Plan', ['b' => 1, 'fill' => 'F3F4F6'])->set(2, 1, 1234.5, ['fmt' => '#,##0.00']);
//   $sh->chart(['type' => 'col', 'title' => '…', 'cat' => [$sh, 2, 1, 9], 'series' => [[…]]], [row, col], [row, col]);
//   $x->download('file.xlsx');
//
// Cells: set($row, $col, $value, $style) — 1-based. Values: int/float,
// string, bool, null (blank but styled) or JcXlsx::f('SUM(B2:B9)', $cached).
// Styles are arrays (deduplicated into cellXfs):
//   b i u (bool) · sz (pt) · color / fill ('RRGGBB') · fmt (number format)
//   h (left|center|right) · v (top|center|bottom) · wrap · indent
//   border ['t'|'b'|'l'|'r' => 'thin:E5E7EB'] (style:colour)
// Sheets also do: widths, row heights, merges, freeze panes, autofilter,
// data bars (solid, Excel 2010+), colour scales, print setup + footer, print
// titles, tab colour, hidden gridlines.
//
// Charts (spec for JcXlsxSheet::chart): type col|bar|line|area|doughnut|pie;
// title; cat = [sheet, r1, c, r2] (string categories); series = [[name,
// ref => [sheet, r1, c, r2], color, type (combo: line on a col chart), axis2,
// dash, marker, labels, pointColors, labelFmt]]; stacked; valFmt; val2Fmt;
// legend (b|r|t|none); reverse (bar: first row on top); min/max/majorUnit;
// gap; hole; pctLabels (doughnut/pie). Caches are filled from the cells, so
// the chart renders even before Excel recalculates.
// ============================================================

if (!class_exists('JcXlsx')) {

final class JcXlsx
{
    /** jcChart palette order (brand, info, success, warning, accent, muted) — assets/css/jc-ui.css tokens */
    public const PALETTE = ['DC3545', '3B82F6', '16A34A', 'F59E0B', '7C3AED', '6C757D', '0EA5E9', 'EC4899'];
    public const EMU = 9525;   // EMU per pixel

    /** @var JcXlsxSheet[] */
    private array $sheets = [];
    private array $sst = [];
    private array $sstIdx = [];
    private array $xf = [];
    private array $xfIdx = [];
    private array $meta;

    public function __construct(array $meta = [])
    {
        $this->meta = $meta + ['title' => '', 'subject' => '', 'creator' => 'JC Fitness', 'company' => 'JC Fitness', 'font' => 'Calibri'];
        $this->style([]);   // xf 0 = default
    }

    public function sheet(string $name, array $opt = []): JcXlsxSheet
    {
        $name = trim(preg_replace('/[\[\]\*\?\/\\\\:]/', ' ', $name)) ?: 'Sheet';
        $name = mb_substr($name, 0, 31);
        $taken = array_map(fn($s) => mb_strtolower($s->name), $this->sheets);
        for ($i = 2, $base = $name; in_array(mb_strtolower($name), $taken, true); $i++) {
            $name = mb_substr($base, 0, 31 - strlen(" ($i)")) . " ($i)";
        }
        return $this->sheets[] = new JcXlsxSheet($this, $name, $opt);
    }

    /** Style spec → cellXfs index (deduplicated). */
    public function style(array $s): int
    {
        $n = [];
        foreach (['b', 'i', 'u', 'sz', 'color', 'fill', 'fmt', 'h', 'v', 'wrap', 'indent', 'border', 'font'] as $k) {
            if (isset($s[$k]) && $s[$k] !== false && $s[$k] !== '' && $s[$k] !== []) $n[$k] = $s[$k];
        }
        if (isset($n['border'])) ksort($n['border']);
        $key = json_encode($n);
        if (!isset($this->xfIdx[$key])) { $this->xfIdx[$key] = count($this->xf); $this->xf[] = $n; }
        return $this->xfIdx[$key];
    }

    public function stringIndex(string $s): int
    {
        if (!isset($this->sstIdx[$s])) { $this->sstIdx[$s] = count($this->sst); $this->sst[] = $s; }
        return $this->sstIdx[$s];
    }

    /** A formula cell: JcXlsx::f('SUM(C9:C13)', 1234.5) — $cached is shown until Excel recalculates. */
    public static function f(string $formula, $cached = null): array { return ['f' => ltrim($formula, '='), 'v' => $cached]; }

    /** 'Y-m-d' (or 'Y-m-d H:i:s') → Excel serial date. */
    public static function date(string $ymd): ?float
    {
        $ts = strtotime(substr($ymd, 0, 10) . ' 00:00:00 UTC');
        if ($ts === false) return null;
        return $ts / 86400 + 25569;
    }

    /** 1 → A, 27 → AA */
    public static function col(int $c): string
    {
        $s = '';
        for (; $c > 0; $c = intdiv($c - 1, 26)) $s = chr(65 + ($c - 1) % 26) . $s;
        return $s;
    }

    public static function cell(int $r, int $c, bool $abs = false): string
    {
        return $abs ? '$' . self::col($c) . '$' . $r : self::col($c) . $r;
    }

    public static function range(int $r1, int $c1, int $r2, int $c2, bool $abs = false): string
    {
        return self::cell($r1, $c1, $abs) . ':' . self::cell($r2, $c2, $abs);
    }

    /** Column width (characters) → pixels, for the default font (Calibri 11, max digit width 7px). */
    public static function colPx(float $w): int { return (int)floor(((256 * $w + floor(128 / 7)) / 256) * 7); }

    public static function esc($s): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$s) ?? '';
        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    public static function quoteSheet(string $name): string { return "'" . str_replace("'", "''", $name) . "'"; }

    public static function num($v): string
    {
        if (is_int($v)) return (string)$v;
        $f = (float)$v;
        if (!is_finite($f)) return '0';
        $s = rtrim(rtrim(sprintf('%.10F', $f), '0'), '.');
        return $s === '-0' || $s === '' ? '0' : $s;
    }

    // ── Output ──────────────────────────────────────────────────────────────

    public function saveAs(string $path): bool { return file_put_contents($path, $this->build()) !== false; }

    public function download(string $filename): void
    {
        $data = $this->build();
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $filename) . '"');
        header('Content-Length: ' . strlen($data));
        header('Cache-Control: no-store');
        echo $data;
    }

    public function build(): string
    {
        if (!$this->sheets) $this->sheet('Sheet1');
        $files = [];
        $types = [];
        $wbRels = [];
        $sheetsXml = '';
        $defined = [];
        $chartNo = 0;
        foreach ($this->sheets as $i => $sh) {
            $n = $i + 1;
            $rels = [];
            $drawingRid = null;
            if ($sh->charts) {
                $drawingRid = 'rId1';
                $rels[] = '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing' . $n . '.xml"/>';
                $anchors = ''; $dRels = '';
                foreach ($sh->charts as $k => [$spec, $from, $to]) {
                    $chartNo++;
                    $rid = 'rId' . ($k + 1);
                    $dRels .= '<Relationship Id="' . $rid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart" Target="../charts/chart' . $chartNo . '.xml"/>';
                    $anchors .= $this->anchorXml($from, $to, $k + 2, $rid, $spec['title'] ?? ('Chart ' . ($k + 1)));
                    $files['xl/charts/chart' . $chartNo . '.xml'] = (new JcXlsxChart($sh, $spec))->xml();
                    $types[] = '<Override PartName="/xl/charts/chart' . $chartNo . '.xml" ContentType="application/vnd.openxmlformats-officedocument.drawingml.chart+xml"/>';
                }
                $files['xl/drawings/drawing' . $n . '.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                    . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
                    . $anchors . '</xdr:wsDr>';
                $files['xl/drawings/_rels/drawing' . $n . '.xml.rels'] = self::rels($dRels);
                $types[] = '<Override PartName="/xl/drawings/drawing' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
            }
            $files['xl/worksheets/sheet' . $n . '.xml'] = $sh->xml($i === 0, $drawingRid);
            if ($rels) $files['xl/worksheets/_rels/sheet' . $n . '.xml.rels'] = self::rels(implode('', $rels));
            $types[] = '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wbRels[] = '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $sheetsXml .= '<sheet name="' . self::esc($sh->name) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            if ($sh->filter) $defined[] = '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">' . self::esc(self::quoteSheet($sh->name) . '!' . $sh->filterAbs()) . '</definedName>';
            if ($sh->printTitleRows) $defined[] = '<definedName name="_xlnm.Print_Titles" localSheetId="' . $i . '">' . self::esc(self::quoteSheet($sh->name) . '!$' . $sh->printTitleRows[0] . ':$' . $sh->printTitleRows[1]) . '</definedName>';
        }
        $ns = count($this->sheets);
        $wbRels[] = '<Relationship Id="rId' . ($ns + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        $wbRels[] = '<Relationship Id="rId' . ($ns + 2) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>';

        $files['xl/workbook.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<workbookPr/><bookViews><workbookView xWindow="0" yWindow="0" windowWidth="28800" windowHeight="15600" activeTab="0"/></bookViews>'
            . '<sheets>' . $sheetsXml . '</sheets>'
            . ($defined ? '<definedNames>' . implode('', $defined) . '</definedNames>' : '')
            . '<calcPr calcId="191029" fullCalcOnLoad="1"/></workbook>';
        $files['xl/_rels/workbook.xml.rels'] = self::rels(implode('', $wbRels));
        $files['xl/styles.xml'] = $this->stylesXml();
        $si = '';
        foreach ($this->sst as $s) $si .= '<si><t xml:space="preserve">' . self::esc($s) . '</t></si>';
        $files['xl/sharedStrings.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($this->sst) . '" uniqueCount="' . count($this->sst) . '">' . $si . '</sst>';
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $files['docProps/core.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::esc($this->meta['title']) . '</dc:title><dc:subject>' . self::esc($this->meta['subject']) . '</dc:subject>'
            . '<dc:creator>' . self::esc($this->meta['creator']) . '</dc:creator><cp:lastModifiedBy>' . self::esc($this->meta['creator']) . '</cp:lastModifiedBy>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
            . '</cp:coreProperties>';
        $files['docProps/app.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            . '<Application>Microsoft Excel</Application><Company>' . self::esc($this->meta['company']) . '</Company></Properties>';
        $files['_rels/.rels'] = self::rels(
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>');
        $files = ['[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            . implode('', $types)
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>'] + $files;
        return self::zip($files);
    }

    private static function rels(string $inner): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $inner . '</Relationships>';
    }

    /** $from/$to = [row, col, rowOffPx, colOffPx], 1-based cells. */
    private function anchorXml(array $from, array $to, int $id, string $rid, string $name): string
    {
        $pt = function (string $tag, array $p) {
            return '<xdr:' . $tag . '><xdr:col>' . ((int)$p[1] - 1) . '</xdr:col><xdr:colOff>' . (int)round(($p[3] ?? 0) * self::EMU) . '</xdr:colOff>'
                 . '<xdr:row>' . ((int)$p[0] - 1) . '</xdr:row><xdr:rowOff>' . (int)round(($p[2] ?? 0) * self::EMU) . '</xdr:rowOff></xdr:' . $tag . '>';
        };
        return '<xdr:twoCellAnchor editAs="oneCell">' . $pt('from', $from) . $pt('to', $to)
            . '<xdr:graphicFrame macro=""><xdr:nvGraphicFramePr><xdr:cNvPr id="' . $id . '" name="' . self::esc($name) . '"/><xdr:cNvGraphicFramePr/></xdr:nvGraphicFramePr>'
            . '<xdr:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/></xdr:xfrm>'
            . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart">'
            . '<c:chart xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:id="' . $rid . '"/>'
            . '</a:graphicData></a:graphic></xdr:graphicFrame><xdr:clientData/></xdr:twoCellAnchor>';
    }

    private function fontXml(array $s): string
    {
        return '<font>' . (!empty($s['b']) ? '<b/>' : '') . (!empty($s['i']) ? '<i/>' : '') . (!empty($s['u']) ? '<u/>' : '')
            . '<sz val="' . self::num($s['sz'] ?? 11) . '"/><color rgb="FF' . ($s['color'] ?? '111827') . '"/>'
            . '<name val="' . self::esc($s['font'] ?? $this->meta['font']) . '"/><family val="2"/></font>';
    }

    private function stylesXml(): string
    {
        $fonts = []; $fontIdx = [];
        $fills = ['<fill><patternFill patternType="none"/></fill>', '<fill><patternFill patternType="gray125"/></fill>']; $fillIdx = [];
        $borders = ['<border><left/><right/><top/><bottom/><diagonal/></border>']; $borderIdx = [];
        $numFmts = []; $fmtIdx = [];
        $builtin = ['General' => 0, '0' => 1, '0.00' => 2, '#,##0' => 3, '#,##0.00' => 4, '0%' => 9, '0.00%' => 10];
        $f0 = $this->fontXml([]); $fontIdx[$f0] = 0; $fonts[] = $f0;
        $xfs = [];
        foreach ($this->xf as $s) {
            $f = $this->fontXml($s);
            if (!isset($fontIdx[$f])) { $fontIdx[$f] = count($fonts); $fonts[] = $f; }
            $fontId = $fontIdx[$f];
            $fillId = 0;
            if (!empty($s['fill'])) {
                $x = '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $s['fill'] . '"/><bgColor indexed="64"/></patternFill></fill>';
                if (!isset($fillIdx[$x])) { $fillIdx[$x] = count($fills); $fills[] = $x; }
                $fillId = $fillIdx[$x];
            }
            $borderId = 0;
            if (!empty($s['border'])) {
                $x = '<border>';
                foreach (['l' => 'left', 'r' => 'right', 't' => 'top', 'b' => 'bottom'] as $k => $tag) {
                    if (!empty($s['border'][$k])) {
                        [$st, $col] = array_pad(explode(':', $s['border'][$k]), 2, '000000');
                        $x .= '<' . $tag . ' style="' . $st . '"><color rgb="FF' . $col . '"/></' . $tag . '>';
                    } else {
                        $x .= '<' . $tag . '/>';
                    }
                }
                $x .= '<diagonal/></border>';
                if (!isset($borderIdx[$x])) { $borderIdx[$x] = count($borders); $borders[] = $x; }
                $borderId = $borderIdx[$x];
            }
            $numFmtId = 0;
            if (!empty($s['fmt'])) {
                if (isset($builtin[$s['fmt']])) {
                    $numFmtId = $builtin[$s['fmt']];
                } else {
                    if (!isset($fmtIdx[$s['fmt']])) {
                        $fmtIdx[$s['fmt']] = 164 + count($numFmts);
                        $numFmts[] = '<numFmt numFmtId="' . $fmtIdx[$s['fmt']] . '" formatCode="' . self::esc($s['fmt']) . '"/>';
                    }
                    $numFmtId = $fmtIdx[$s['fmt']];
                }
            }
            $align = '';
            if (!empty($s['h']))      $align .= ' horizontal="' . $s['h'] . '"';
            if (!empty($s['v']))      $align .= ' vertical="' . $s['v'] . '"';
            if (!empty($s['wrap']))   $align .= ' wrapText="1"';
            if (!empty($s['indent'])) $align .= ' indent="' . (int)$s['indent'] . '"';
            $xfs[] = '<xf numFmtId="' . $numFmtId . '" fontId="' . $fontId . '" fillId="' . $fillId . '" borderId="' . $borderId . '" xfId="0"'
                . ($numFmtId ? ' applyNumberFormat="1"' : '') . ($fontId ? ' applyFont="1"' : '') . ($fillId ? ' applyFill="1"' : '') . ($borderId ? ' applyBorder="1"' : '')
                . ($align !== '' ? ' applyAlignment="1"><alignment' . $align . '/></xf>' : '/>');
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . ($numFmts ? '<numFmts count="' . count($numFmts) . '">' . implode('', $numFmts) . '</numFmts>' : '')
            . '<fonts count="' . count($fonts) . '">' . implode('', $fonts) . '</fonts>'
            . '<fills count="' . count($fills) . '">' . implode('', $fills) . '</fills>'
            . '<borders count="' . count($borders) . '">' . implode('', $borders) . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($xfs) . '">' . implode('', $xfs) . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '<dxfs count="0"/><tableStyles count="0" defaultTableStyle="TableStyleMedium2" defaultPivotStyle="PivotStyleLight16"/>'
            . '</styleSheet>';
    }

    /** Minimal ZIP (deflate) — local headers + central directory. */
    private static function zip(array $files): string
    {
        $t = getdate();
        $time = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
        $date = ((max(1980, $t['year']) - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];
        $out = ''; $cd = ''; $n = 0;
        foreach ($files as $name => $data) {
            $crc = crc32($data);
            $len = strlen($data);
            $z = gzdeflate($data, 6);
            $method = 8;
            if ($z === false || strlen($z) >= $len) { $z = $data; $method = 0; }
            $off = strlen($out);
            $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, $time, $date, $crc, strlen($z), $len, strlen($name), 0) . $name . $z;
            $cd  .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, $method, $time, $date, $crc, strlen($z), $len, strlen($name), 0, 0, 0, 0, 32, $off) . $name;
            $n++;
        }
        return $out . $cd . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($cd), strlen($out), 0);
    }
}

final class JcXlsxSheet
{
    public string $name;
    /** [row][col] => [value, xf] */
    public array $cells = [];
    public array $colW = [];
    public array $rowH = [];
    public array $merges = [];
    /** [[spec, from, to], …] */
    public array $charts = [];
    public ?array $freezeAt = null;
    public ?array $filter = null;
    public ?array $printTitleRows = null;
    /** Rows a printed page starts at (manual page breaks) */
    public array $breaks = [];
    private array $cf = [];
    private array $opt;
    private JcXlsx $book;

    public function __construct(JcXlsx $book, string $name, array $opt)
    {
        $this->book = $book;
        $this->name = $name;
        // tab (colour) · grid (bool, default false) · landscape (default true) · fitHeight (0 = as many pages as needed) · footer · zoom
        $this->opt = $opt + ['tab' => null, 'grid' => false, 'landscape' => true, 'fitHeight' => 0, 'footer' => '', 'zoom' => null];
    }

    public function book(): JcXlsx { return $this->book; }

    private function xf($style): int { return is_array($style) ? $this->book->style($style) : (int)$style; }

    public function set(int $r, int $c, $v, $style = 0): self
    {
        $this->cells[$r][$c] = [$v, $this->xf($style)];
        return $this;
    }

    /** Writes $values left to right from ($r, $c); $styles = one style or one per value. */
    public function row(int $r, int $c, array $values, $styles = 0): self
    {
        foreach (array_values($values) as $i => $v) {
            $this->set($r, $c + $i, $v, is_array($styles) && array_is_list($styles) ? ($styles[$i] ?? 0) : $styles);
        }
        return $this;
    }

    /** Applies a style to every cell of a block, keeping values (borders/fills on merged areas need every cell styled). */
    public function styleRange(int $r1, int $c1, int $r2, int $c2, $style): self
    {
        $xf = $this->xf($style);
        for ($r = $r1; $r <= $r2; $r++) for ($c = $c1; $c <= $c2; $c++) {
            $this->cells[$r][$c] = [$this->cells[$r][$c][0] ?? null, $xf];
        }
        return $this;
    }

    public function value(int $r, int $c)
    {
        $v = $this->cells[$r][$c][0] ?? null;
        return is_array($v) ? ($v['v'] ?? null) : $v;
    }

    public function merge(int $r1, int $c1, int $r2, int $c2): self
    {
        if ($r1 !== $r2 || $c1 !== $c2) $this->merges[] = JcXlsx::range($r1, $c1, $r2, $c2);
        return $this;
    }

    public function width(int $c, float $w): self { $this->colW[$c] = $w; return $this; }
    public function widths(array $w, int $start = 1): self { foreach (array_values($w) as $i => $x) $this->colW[$start + $i] = (float)$x; return $this; }
    public function height(int $r, float $pt): self { $this->rowH[$r] = $pt; return $this; }
    /** Freeze everything above row $r and left of column $c. */
    public function freeze(int $r, int $c = 1): self { $this->freezeAt = [$r, $c]; return $this; }
    public function autoFilter(int $r1, int $c1, int $r2, int $c2): self { $this->filter = [$r1, $c1, max($r1, $r2), $c2]; return $this; }
    public function filterAbs(): string { [$a, $b, $c, $d] = $this->filter; return JcXlsx::range($a, $b, $c, $d, true); }
    public function printTitles(int $r1, int $r2): self { $this->printTitleRows = [$r1, $r2]; return $this; }
    /** A printed page starts at row $r (manual page break above it). */
    public function pageBreak(int $r): self { if ($r > 1) $this->breaks[$r] = true; return $this; }

    /** Solid data bar (Excel 2010+; 2007 shows a gradient). $min/$max: numbers, or null = lowest/highest value. */
    public function dataBar(int $r1, int $c, int $r2, string $color, ?float $min = 0, ?float $max = null): self
    {
        if ($r2 >= $r1) $this->cf[] = ['bar', JcXlsx::range($r1, $c, $r2, $c), $color, $min, $max];
        return $this;
    }

    /** 2- or 3-colour scale over a block (lowest → highest). */
    public function colorScale(int $r1, int $c1, int $r2, int $c2, array $colors): self
    {
        if ($r2 >= $r1 && $c2 >= $c1) $this->cf[] = ['scale', JcXlsx::range($r1, $c1, $r2, $c2), $colors];
        return $this;
    }

    /** Native chart anchored from cell [row, col, rowOffPx, colOffPx] to cell [row, col, rowOffPx, colOffPx]. */
    public function chart(array $spec, array $from, array $to): self { $this->charts[] = [$spec, $from, $to]; return $this; }

    public function maxCol(): int { $m = 1; foreach ($this->cells as $cols) if ($cols) $m = max($m, max(array_keys($cols))); return max($m, $this->colW ? max(array_keys($this->colW)) : 1); }
    public function maxRow(): int { return $this->cells ? max(array_keys($this->cells)) : 1; }

    public function xml(bool $selected, ?string $drawingRid): string
    {
        $book = $this->book;
        ksort($this->cells);
        $rows = '';
        $allRows = array_unique(array_merge(array_keys($this->cells), array_keys($this->rowH)));
        sort($allRows);
        $maxC = 1;
        foreach ($allRows as $r) {
            $cols = $this->cells[$r] ?? [];
            ksort($cols);
            $cx = '';
            foreach ($cols as $c => [$v, $xf]) {
                $maxC = max($maxC, $c);
                $ref = JcXlsx::cell($r, $c);
                $s = $xf ? ' s="' . $xf . '"' : '';
                if ($v === null || $v === '') {
                    if ($xf) $cx .= '<c r="' . $ref . '"' . $s . '/>';
                } elseif (is_array($v)) {
                    $cached = $v['v'] ?? null;
                    $cx .= '<c r="' . $ref . '"' . $s . (is_string($cached) ? ' t="str"' : '') . '><f>' . JcXlsx::esc($v['f']) . '</f>'
                        . ($cached === null ? '' : '<v>' . (is_string($cached) ? JcXlsx::esc($cached) : JcXlsx::num($cached)) . '</v>') . '</c>';
                } elseif (is_bool($v)) {
                    $cx .= '<c r="' . $ref . '"' . $s . ' t="b"><v>' . ($v ? 1 : 0) . '</v></c>';
                } elseif (is_int($v) || is_float($v)) {
                    $cx .= is_finite((float)$v) ? '<c r="' . $ref . '"' . $s . '><v>' . JcXlsx::num($v) . '</v></c>' : ($xf ? '<c r="' . $ref . '"' . $s . '/>' : '');
                } else {
                    $str = mb_substr((string)$v, 0, 32767);
                    $cx .= '<c r="' . $ref . '"' . $s . ' t="s"><v>' . $book->stringIndex($str) . '</v></c>';
                }
            }
            if ($cx === '' && !isset($this->rowH[$r])) continue;
            $rows .= '<row r="' . $r . '"' . (isset($this->rowH[$r]) ? ' ht="' . JcXlsx::num($this->rowH[$r]) . '" customHeight="1"' : '') . '>' . $cx . '</row>';
        }
        $maxC = max($maxC, $this->colW ? max(array_keys($this->colW)) : 1);
        $maxR = $allRows ? max($allRows) : 1;

        $pane = '';
        if ($this->freezeAt && ($this->freezeAt[0] > 1 || $this->freezeAt[1] > 1)) {
            [$fr, $fc] = $this->freezeAt;
            $tl = JcXlsx::cell($fr, $fc);
            $which = $fr > 1 && $fc > 1 ? 'bottomRight' : ($fr > 1 ? 'bottomLeft' : 'topRight');
            $pane = '<pane' . ($fc > 1 ? ' xSplit="' . ($fc - 1) . '"' : '') . ($fr > 1 ? ' ySplit="' . ($fr - 1) . '"' : '')
                  . ' topLeftCell="' . $tl . '" activePane="' . $which . '" state="frozen"/><selection pane="' . $which . '" activeCell="' . $tl . '" sqref="' . $tl . '"/>';
        }
        $view = '<sheetViews><sheetView workbookViewId="0"' . ($this->opt['grid'] ? '' : ' showGridLines="0"') . ($selected ? ' tabSelected="1"' : '')
              . ($this->opt['zoom'] ? ' zoomScale="' . (int)$this->opt['zoom'] . '" zoomScaleNormal="' . (int)$this->opt['zoom'] . '"' : '') . '>'
              . ($pane ?: '<selection activeCell="A1" sqref="A1"/>') . '</sheetView></sheetViews>';
        $cols = '';
        if ($this->colW) {
            ksort($this->colW);
            foreach ($this->colW as $c => $w) $cols .= '<col min="' . $c . '" max="' . $c . '" width="' . JcXlsx::num($w) . '" customWidth="1"/>';
            $cols = '<cols>' . $cols . '</cols>';
        }

        // conditional formats: data bars (2007 rule + 2010 extension for solid fill / zero start) and colour scales
        $cfXml = ''; $ext = ''; $prio = 1;
        foreach ($this->cf as $i => $cf) {
            if ($cf[0] === 'bar') {
                [, $sq, $color, $min, $max] = $cf;
                $id = sprintf('{7A1C%04X-5B2E-4C1D-9E3F-%012X}', $i + 1, crc32($this->name . $sq) & 0xFFFFFFFFFFFF);
                $lo = $min === null ? '<cfvo type="min"/>' : '<cfvo type="num" val="' . JcXlsx::num($min) . '"/>';
                $hi = $max === null ? '<cfvo type="max"/>' : '<cfvo type="num" val="' . JcXlsx::num($max) . '"/>';
                $cfXml .= '<conditionalFormatting sqref="' . $sq . '"><cfRule type="dataBar" priority="' . $prio++ . '"><dataBar>' . $lo . $hi . '<color rgb="FF' . $color . '"/></dataBar>'
                        . '<extLst><ext uri="{B025F937-C7B1-47D3-B67F-A62EFF666E3E}" xmlns:x14="http://schemas.microsoft.com/office/spreadsheetml/2009/9/main"><x14:id>' . $id . '</x14:id></ext></extLst></cfRule></conditionalFormatting>';
                $lo14 = $min === null ? '<x14:cfvo type="autoMin"/>' : '<x14:cfvo type="num"><xm:f>' . JcXlsx::num($min) . '</xm:f></x14:cfvo>';
                $hi14 = $max === null ? '<x14:cfvo type="autoMax"/>' : '<x14:cfvo type="num"><xm:f>' . JcXlsx::num($max) . '</xm:f></x14:cfvo>';
                $ext .= '<x14:conditionalFormatting xmlns:xm="http://schemas.microsoft.com/office/excel/2006/main"><x14:cfRule type="dataBar" id="' . $id . '">'
                      . '<x14:dataBar minLength="0" maxLength="100" gradient="0">' . $lo14 . $hi14
                      . '<x14:fillColor rgb="FF' . $color . '"/><x14:negativeFillColor rgb="FFDC3545"/><x14:axisColor rgb="FF9CA3AF"/></x14:dataBar>'
                      . '</x14:cfRule><xm:sqref>' . $sq . '</xm:sqref></x14:conditionalFormatting>';
            } else {
                [, $sq, $colors] = $cf;
                $vos = count($colors) === 3 ? '<cfvo type="min"/><cfvo type="percentile" val="50"/><cfvo type="max"/>' : '<cfvo type="min"/><cfvo type="max"/>';
                $cfXml .= '<conditionalFormatting sqref="' . $sq . '"><cfRule type="colorScale" priority="' . $prio++ . '"><colorScale>' . $vos
                        . implode('', array_map(fn($c) => '<color rgb="FF' . $c . '"/>', $colors)) . '</colorScale></cfRule></conditionalFormatting>';
            }
        }
        $footer = '';
        if ($this->opt['footer'] !== '') {
            $t = str_replace('&', '&&', $this->opt['footer']);
            $footer = '<headerFooter><oddFooter>' . JcXlsx::esc('&L&"Calibri,Regular"&8&K6B7280' . $t . '&R&"Calibri,Regular"&8&K6B7280Page &P of &N') . '</oddFooter></headerFooter>';
        }
        $merges = $this->merges ? '<mergeCells count="' . count($this->merges) . '">' . implode('', array_map(fn($m) => '<mergeCell ref="' . $m . '"/>', $this->merges)) . '</mergeCells>' : '';
        $brk = array_keys($this->breaks);
        sort($brk);
        $breaks = $brk ? '<rowBreaks count="' . count($brk) . '" manualBreakCount="' . count($brk) . '">'
                       . implode('', array_map(fn($r) => '<brk id="' . ($r - 1) . '" max="16383" man="1"/>', $brk)) . '</rowBreaks>' : '';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetPr>' . ($this->opt['tab'] ? '<tabColor rgb="FF' . $this->opt['tab'] . '"/>' : '') . '<pageSetUpPr fitToPage="1"/></sheetPr>'
            . '<dimension ref="A1:' . JcXlsx::cell($maxR, $maxC) . '"/>'
            . $view
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . $cols
            . '<sheetData>' . $rows . '</sheetData>'
            . ($this->filter ? '<autoFilter ref="' . JcXlsx::range(...$this->filter) . '"/>' : '')
            . $merges
            . $cfXml
            . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.6" header="0.3" footer="0.3"/>'
            . '<pageSetup orientation="' . ($this->opt['landscape'] ? 'landscape' : 'portrait') . '" fitToWidth="1" fitToHeight="' . (int)$this->opt['fitHeight'] . '"/>'
            . $footer
            . $breaks
            . ($drawingRid ? '<drawing r:id="' . $drawingRid . '"/>' : '')
            . ($ext !== '' ? '<extLst><ext uri="{78C0D931-6437-407d-A8EE-F0AAD7539E65}" xmlns:x14="http://schemas.microsoft.com/office/spreadsheetml/2009/9/main"><x14:conditionalFormattings>' . $ext . '</x14:conditionalFormattings></ext></extLst>' : '')
            . '</worksheet>';
    }
}

/** DrawingML chart part for one JcXlsxSheet::chart() spec. */
final class JcXlsxChart
{
    private const TEXT = '374151';
    private const MUTED = '6B7280';
    private const GRID = 'E9ECEF';
    private const AXIS = 'CED4DA';

    private JcXlsxSheet $host;
    private array $c;

    public function __construct(JcXlsxSheet $host, array $spec)
    {
        $this->host = $host;
        $this->c = $spec + ['type' => 'col', 'title' => '', 'series' => [], 'stacked' => false, 'valFmt' => 'General', 'val2Fmt' => 'General',
                            'legend' => null, 'reverse' => null, 'gap' => null, 'hole' => 62, 'min' => null, 'max' => null, 'majorUnit' => null,
                            'pctLabels' => true, 'font' => 'Calibri'];
    }

    private function txPr(int $sz, string $color, bool $bold = false): string
    {
        return '<c:txPr><a:bodyPr/><a:lstStyle/><a:p><a:pPr><a:defRPr sz="' . $sz . '"' . ($bold ? ' b="1"' : ' b="0"') . '><a:solidFill><a:srgbClr val="' . $color . '"/></a:solidFill>'
             . '<a:latin typeface="' . JcXlsx::esc($this->c['font']) . '"/></a:defRPr></a:pPr><a:endParaRPr lang="en-US"/></a:p></c:txPr>';
    }

    /** [sheet, r1, c, r2] → "'Sheet'!$A$1:$A$9" */
    private function ref(array $r): string
    {
        [$sh, $r1, $c, $r2] = $r;
        $sh = $sh ?: $this->host;
        return JcXlsx::quoteSheet($sh->name) . '!' . JcXlsx::range($r1, $c, $r2, $c, true);
    }

    private function strCache(array $r): string
    {
        [$sh, $r1, $c, $r2] = $r;
        $sh = $sh ?: $this->host;
        $pts = '';
        for ($i = 0, $row = $r1; $row <= $r2; $row++, $i++) {
            $v = $sh->value($row, $c);
            if ($v === null) continue;
            $pts .= '<c:pt idx="' . $i . '"><c:v>' . JcXlsx::esc(is_float($v) ? JcXlsx::num($v) : $v) . '</c:v></c:pt>';
        }
        return '<c:strRef><c:f>' . JcXlsx::esc($this->ref($r)) . '</c:f><c:strCache><c:ptCount val="' . ($r2 - $r1 + 1) . '"/>' . $pts . '</c:strCache></c:strRef>';
    }

    private function numCache(array $r): string
    {
        [$sh, $r1, $c, $r2] = $r;
        $sh = $sh ?: $this->host;
        $pts = '';
        for ($i = 0, $row = $r1; $row <= $r2; $row++, $i++) {
            $v = $sh->value($row, $c);
            if ($v === null || !is_numeric($v)) continue;
            $pts .= '<c:pt idx="' . $i . '"><c:v>' . JcXlsx::num($v) . '</c:v></c:pt>';
        }
        return '<c:numRef><c:f>' . JcXlsx::esc($this->ref($r)) . '</c:f><c:numCache><c:formatCode>General</c:formatCode><c:ptCount val="' . ($r2 - $r1 + 1) . '"/>' . $pts . '</c:numCache></c:numRef>';
    }

    private static function fill(string $color, ?int $alpha = null): string
    {
        return '<a:solidFill><a:srgbClr val="' . $color . '">' . ($alpha !== null ? '<a:alpha val="' . $alpha . '"/>' : '') . '</a:srgbClr></a:solidFill>';
    }

    private function dLbls(string $kind, array $s, bool $stacked): string
    {
        $fmt = $s['labelFmt'] ?? ($kind === 'round' ? null : $this->c['valFmt']);
        $pct = $kind === 'round';
        $del = '';
        if ($pct && !empty($s['hideSmall'])) {
            foreach ($s['hideSmall'] as $idx) $del .= '<c:dLbl><c:idx val="' . (int)$idx . '"/><c:delete val="1"/></c:dLbl>';
        }
        $pos = $kind === 'bar' ? ($stacked ? 'ctr' : 'outEnd') : ($kind === 'line' ? 't' : null);
        $color = $pct || ($kind === 'bar' && $stacked) ? 'FFFFFF' : self::TEXT;
        return '<c:dLbls>' . $del
            . ($pct ? '<c:numFmt formatCode="0%" sourceLinked="0"/>' : ($fmt ? '<c:numFmt formatCode="' . JcXlsx::esc($fmt) . '" sourceLinked="0"/>' : ''))
            . '<c:spPr><a:noFill/><a:ln><a:noFill/></a:ln></c:spPr>' . $this->txPr(800, $color, $pct || $stacked)
            . ($pos ? '<c:dLblPos val="' . $pos . '"/>' : '')
            . '<c:showLegendKey val="0"/><c:showVal val="' . ($pct ? 0 : 1) . '"/><c:showCatName val="0"/><c:showSerName val="0"/>'
            . '<c:showPercent val="' . ($pct ? 1 : 0) . '"/><c:showBubbleSize val="0"/>' . ($pct ? '<c:showLeaderLines val="0"/>' : '')
            . '</c:dLbls>';
    }

    private function serTx(array $s): string
    {
        if (!empty($s['nameRef'])) {
            [$sh, $r, $c] = $s['nameRef'];
            $sh = $sh ?: $this->host;
            $ref = JcXlsx::quoteSheet($sh->name) . '!' . JcXlsx::cell($r, $c, true);
            return '<c:tx><c:strRef><c:f>' . JcXlsx::esc($ref) . '</c:f><c:strCache><c:ptCount val="1"/><c:pt idx="0"><c:v>' . JcXlsx::esc($s['name'] ?? $sh->value($r, $c)) . '</c:v></c:pt></c:strCache></c:strRef></c:tx>';
        }
        return '<c:tx><c:v>' . JcXlsx::esc($s['name'] ?? '') . '</c:v></c:tx>';
    }

    private function series(string $kind, int $i, array $s, bool $stacked): string
    {
        $color = $s['color'] ?? JcXlsx::PALETTE[$i % count(JcXlsx::PALETTE)];
        $x = '<c:ser><c:idx val="' . $i . '"/><c:order val="' . $i . '"/>' . $this->serTx($s);
        if ($kind === 'bar') {
            $x .= '<c:spPr>' . self::fill($color) . '<a:ln><a:noFill/></a:ln></c:spPr><c:invertIfNegative val="0"/>';
            foreach (($s['pointColors'] ?? []) as $p => $pc) {
                if ($pc) $x .= '<c:dPt><c:idx val="' . (int)$p . '"/><c:invertIfNegative val="0"/><c:bubble3D val="0"/><c:spPr>' . self::fill($pc) . '<a:ln><a:noFill/></a:ln></c:spPr></c:dPt>';
            }
        } elseif ($kind === 'line') {
            $x .= '<c:spPr><a:ln w="' . (!empty($s['dash']) ? 19050 : 28575) . '" cap="rnd">' . self::fill($color)
                . (!empty($s['dash']) ? '<a:prstDash val="dash"/>' : '') . '<a:round/></a:ln></c:spPr>';
            $x .= ($s['marker'] ?? true) && empty($s['dash'])
                ? '<c:marker><c:symbol val="circle"/><c:size val="5"/><c:spPr>' . self::fill($color) . '<a:ln w="9525">' . self::fill('FFFFFF') . '</a:ln></c:spPr></c:marker>'
                : '<c:marker><c:symbol val="none"/></c:marker>';
        } elseif ($kind === 'area') {
            $x .= '<c:spPr>' . self::fill($color, 28000) . '<a:ln w="19050">' . self::fill($color) . '</a:ln></c:spPr>';
        } else { // round (doughnut / pie)
            $cols = $s['pointColors'] ?? [];
            [, $r1, , $r2] = $s['ref'];
            for ($p = 0; $p <= $r2 - $r1; $p++) {
                $pc = $cols[$p] ?? JcXlsx::PALETTE[$p % count(JcXlsx::PALETTE)];
                $x .= '<c:dPt><c:idx val="' . $p . '"/><c:bubble3D val="0"/><c:spPr>' . self::fill($pc) . '<a:ln w="19050">' . self::fill('FFFFFF') . '</a:ln></c:spPr></c:dPt>';
            }
        }
        if (!empty($s['labels']) || ($kind === 'round' && $this->c['pctLabels'])) $x .= $this->dLbls($kind, $s, $stacked);
        $x .= '<c:cat>' . $this->strCache($this->c['cat']) . '</c:cat><c:val>' . $this->numCache($s['ref']) . '</c:val>';
        if ($kind === 'line') $x .= '<c:smooth val="' . (!empty($s['smooth']) ? 1 : 0) . '"/>';
        return $x . '</c:ser>';
    }

    private function catAx(int $id, int $cross, bool $horiz, bool $deleted, bool $reverse): string
    {
        return '<c:catAx><c:axId val="' . $id . '"/><c:scaling><c:orientation val="' . ($reverse ? 'maxMin' : 'minMax') . '"/></c:scaling>'
            . '<c:delete val="' . ($deleted ? 1 : 0) . '"/><c:axPos val="' . ($horiz ? 'l' : 'b') . '"/>'
            . '<c:numFmt formatCode="General" sourceLinked="1"/><c:majorTickMark val="none"/><c:minorTickMark val="none"/><c:tickLblPos val="' . ($horiz ? 'nextTo' : 'low') . '"/>'
            . '<c:spPr><a:noFill/><a:ln w="9525">' . self::fill(self::AXIS) . '</a:ln></c:spPr>' . $this->txPr(900, self::MUTED)
            . '<c:crossAx val="' . $cross . '"/><c:crosses val="autoZero"/><c:auto val="1"/><c:lblAlgn val="ctr"/><c:lblOffset val="100"/><c:noMultiLvlLbl val="0"/></c:catAx>';
    }

    private function valAx(int $id, int $cross, bool $horiz, bool $secondary, bool $crossMax, string $fmt, $min, $max, $unit): string
    {
        return '<c:valAx><c:axId val="' . $id . '"/><c:scaling><c:orientation val="minMax"/>'
            . ($max !== null ? '<c:max val="' . JcXlsx::num($max) . '"/>' : '') . ($min !== null ? '<c:min val="' . JcXlsx::num($min) . '"/>' : '') . '</c:scaling>'
            . '<c:delete val="0"/><c:axPos val="' . ($horiz ? 'b' : ($secondary ? 'r' : 'l')) . '"/>'
            . ($secondary ? '' : '<c:majorGridlines><c:spPr><a:ln w="9525">' . self::fill(self::GRID) . '</a:ln></c:spPr></c:majorGridlines>')
            . '<c:numFmt formatCode="' . JcXlsx::esc($fmt) . '" sourceLinked="0"/><c:majorTickMark val="none"/><c:minorTickMark val="none"/><c:tickLblPos val="nextTo"/>'
            . '<c:spPr><a:noFill/><a:ln><a:noFill/></a:ln></c:spPr>' . $this->txPr(900, self::MUTED)
            . '<c:crossAx val="' . $cross . '"/><c:crosses val="' . ($crossMax ? 'max' : 'autoZero') . '"/><c:crossBetween val="between"/>'
            . ($unit !== null ? '<c:majorUnit val="' . JcXlsx::num($unit) . '"/>' : '') . '</c:valAx>';
    }

    /** True when every value the series point at is ≥ 0 (then the value axis starts at zero, like jcChart's beginAtZero). */
    private function nonNegative(bool $secondary): bool
    {
        foreach ($this->c['series'] as $s) {
            if (!empty($s['axis2']) !== $secondary) continue;
            [$sh, $r1, $col, $r2] = $s['ref'];
            $sh = $sh ?: $this->host;
            for ($r = $r1; $r <= $r2; $r++) { $v = $sh->value($r, $col); if (is_numeric($v) && $v < 0) return false; }
        }
        return true;
    }

    public function xml(): string
    {
        $c = $this->c;
        $type = $c['type'];
        $round = $type === 'doughnut' || $type === 'pie';
        if (!$round) {
            if ($c['min'] === null && $this->nonNegative(false)) $c['min'] = 0;
            if (!isset($c['min2']) && $this->nonNegative(true)) $c['min2'] = 0;
        }
        $horiz = $type === 'bar';
        $stacked = (bool)$c['stacked'];
        $plot = '';
        $axes = '';
        [$CAT, $VAL, $CAT2, $VAL2] = [50010001, 50010002, 50010003, 50010004];

        if ($round) {
            $s = $c['series'][0] ?? [];
            $plot = ($type === 'pie' ? '<c:pieChart>' : '<c:doughnutChart>') . '<c:varyColors val="1"/>' . $this->series('round', 0, $s, false)
                  . '<c:firstSliceAng val="0"/>' . ($type === 'pie' ? '</c:pieChart>' : '<c:holeSize val="' . (int)$c['hole'] . '"/></c:doughnutChart>');
        } else {
            $groups = [];
            foreach ($c['series'] as $i => $s) {
                $t = $s['type'] ?? $type;
                $t = $t === 'bar' || $t === 'col' ? 'barc' : $t;
                $groups[$t . '|' . (!empty($s['axis2']) ? 2 : 1)][] = [$i, $s];
            }
            $has2 = false;
            foreach ($groups as $key => $list) {
                [$t, $ax] = explode('|', $key);
                $ids = $ax === '2' ? [$CAT2, $VAL2] : [$CAT, $VAL];
                if ($ax === '2') $has2 = true;
                $ser = '';
                foreach ($list as [$i, $s]) $ser .= $this->series($t === 'barc' ? 'bar' : $t, $i, $s, $stacked && $t !== 'line');
                $axIds = '<c:axId val="' . $ids[0] . '"/><c:axId val="' . $ids[1] . '"/>';
                if ($t === 'barc') {
                    $gap = $c['gap'] ?? ($stacked ? 55 : (count($list) > 1 ? 70 : 60));
                    $plot .= '<c:barChart><c:barDir val="' . ($horiz ? 'bar' : 'col') . '"/><c:grouping val="' . ($stacked ? 'stacked' : 'clustered') . '"/><c:varyColors val="0"/>'
                           . $ser . '<c:gapWidth val="' . (int)$gap . '"/>' . ($stacked ? '<c:overlap val="100"/>' : (count($list) > 1 ? '<c:overlap val="-8"/>' : '')) . $axIds . '</c:barChart>';
                } elseif ($t === 'area') {
                    $plot .= '<c:areaChart><c:grouping val="' . ($stacked ? 'stacked' : 'standard') . '"/><c:varyColors val="0"/>' . $ser . $axIds . '</c:areaChart>';
                } else {
                    $plot .= '<c:lineChart><c:grouping val="standard"/><c:varyColors val="0"/>' . $ser . '<c:marker val="1"/>' . $axIds . '</c:lineChart>';
                }
            }
            $reverse = $c['reverse'] ?? $horiz;   // horizontal bars: first row on top
            $axes = $this->catAx($CAT, $VAL, $horiz, false, $reverse)
                  . $this->valAx($VAL, $CAT, $horiz, false, $horiz && $reverse, $c['valFmt'], $c['min'], $c['max'], $c['majorUnit']);
            if ($has2) {
                $axes .= $this->catAx($CAT2, $VAL2, $horiz, true, false)
                       . $this->valAx($VAL2, $CAT2, $horiz, true, true, $c['val2Fmt'], $c['min2'] ?? null, $c['max2'] ?? null, null);
            }
        }

        $legendPos = $c['legend'] ?? ($round ? 'r' : (count($c['series']) > 1 ? 'b' : 'none'));
        $legend = $legendPos === 'none' ? '' : '<c:legend><c:legendPos val="' . $legendPos . '"/><c:overlay val="0"/>' . $this->txPr(900, self::TEXT) . '</c:legend>';
        $title = '';
        if ($c['title'] !== '') {
            $rpr = ' sz="1100" b="1"><a:solidFill><a:srgbClr val="111827"/></a:solidFill><a:latin typeface="' . JcXlsx::esc($c['font']) . '"/>';
            $title = '<c:title><c:tx><c:rich><a:bodyPr/><a:lstStyle/><a:p><a:pPr><a:defRPr' . $rpr . '</a:defRPr></a:pPr>'
                   . '<a:r><a:rPr lang="en-US"' . $rpr . '</a:rPr><a:t>' . JcXlsx::esc($c['title']) . '</a:t></a:r></a:p></c:rich></c:tx>'
                   . '<c:layout><c:manualLayout><c:xMode val="edge"/><c:yMode val="edge"/><c:x val="0.02"/><c:y val="0.03"/></c:manualLayout></c:layout>'
                   . '<c:overlay val="0"/></c:title>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<c:date1904 val="0"/><c:lang val="en-US"/><c:roundedCorners val="0"/>'
            . '<c:chart>' . $title . '<c:autoTitleDeleted val="' . ($title === '' ? 1 : 0) . '"/>'
            . '<c:plotArea><c:layout/>' . $plot . $axes . '<c:spPr><a:noFill/><a:ln><a:noFill/></a:ln></c:spPr></c:plotArea>'
            . $legend . '<c:plotVisOnly val="1"/><c:dispBlanksAs val="gap"/></c:chart>'
            . '<c:spPr>' . self::fill('FFFFFF') . '<a:ln w="9525">' . self::fill('E5E7EB') . '</a:ln></c:spPr>'
            . '<c:txPr><a:bodyPr/><a:lstStyle/><a:p><a:pPr><a:defRPr sz="900"><a:latin typeface="' . JcXlsx::esc($c['font']) . '"/></a:defRPr></a:pPr><a:endParaRPr lang="en-US"/></a:p></c:txPr>'
            . '</c:chartSpace>';
    }
}

} // class_exists guard
