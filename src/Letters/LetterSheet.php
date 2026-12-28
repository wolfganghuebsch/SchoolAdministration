<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * The first page of a filled DOCX letter as an HTML sheet that looks like
 * the letter in Word: page size and margins, header with logo, text boxes
 * at their place, tab stops, fonts and alignment, footer. Made from the
 * same file that is downloaded, without LibreOffice. All lengths are
 * multiples of --xsa-pt (templates/css/letter.css), so the sheet shrinks as
 * a whole on a small screen.
 *
 * It is a preview, no word processor: what it does not know (lists, wrapped
 * text around pictures) is left out or shown simply.
 */
final class LetterSheet
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const NS = [
        'w' => self::W,
        'mc' => 'http://schemas.openxmlformats.org/markup-compatibility/2006',
        'wp' => 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing',
        'a' => 'http://schemas.openxmlformats.org/drawingml/2006/main',
        'wps' => 'http://schemas.microsoft.com/office/word/2010/wordprocessingShape',
        'r' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
        'v' => 'urn:schemas-microsoft-com:vml',
        'rel' => 'http://schemas.openxmlformats.org/package/2006/relationships',
    ];
    /** EMU and twips of a point. */
    private const EMU = 12700;
    private const TWIP = 20;
    /** Formats every browser shows. */
    private const IMAGES = ['png' => 'png', 'jpg' => 'jpeg', 'jpeg' => 'jpeg', 'gif' => 'gif'];
    private const FONTS = [
        'arial' => "Arial,'Liberation Sans',Helvetica,sans-serif",
        'helvetica' => "Arial,'Liberation Sans',Helvetica,sans-serif",
        'calibri' => 'Calibri,Carlito,Arial,sans-serif',
        'verdana' => 'Verdana,sans-serif',
        'times new roman' => "'Times New Roman','Liberation Serif',Times,serif",
        'cambria' => 'Cambria,Caladea,serif',
        'courier new' => "'Courier New','Liberation Mono',monospace",
    ];
    /** Characters of the fonts Symbol and Wingdings that letters use. */
    private const SYMBOLS = ['B7' => '•', '9F' => '•', 'A7' => '▪', '6F' => '□', 'A8' => '□', 'FE' => '☒', 'FD' => '☒', 'FC' => '✓', '2D' => '–'];

    /** @var array<string, array{based: string, r: array<string, string>, p: array<string, string>}> */
    private array $styles = [];
    /** @var array{r: array<string, string>, p: array<string, string>} */
    private array $defaults = ['r' => [], 'p' => []];
    private string $normal = '';
    private float $tab = 35.4;
    /** @var array<string, string> relation id => target of the part being read */
    private array $relations = [];
    private \DOMXPath $xp;
    /** Boxes placed on the page, not in a paragraph. */
    private string $onPage = '';

    private function __construct(private readonly \ZipArchive $zip)
    {
    }

    /** The sheet, or '' if the file can't be read. */
    public static function html(string $docx): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_sheet');
        file_put_contents($tmp, $docx);
        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            return '';
        }
        try {
            return (new self($zip))->sheet();
        } finally {
            $zip->close();
            @unlink($tmp);
        }
    }

    private function sheet(): string
    {
        $body = $this->part('word/document.xml')?->query('/w:document/w:body')->item(0);
        if (!$body instanceof \DOMElement) {
            return '';
        }
        $this->readStyles();
        $xp = $this->xp;
        // the first section is the letter; its properties stand at its end
        $section = $xp->query('.//w:sectPr[not(ancestor::w:sectPrChange)]', $body)->item(0);
        $size = fn(string $path, float $default): float => ($v = $xp->evaluate('string(' . $path . ')', $section ?? $body)) !== '' ? (float) $v / self::TWIP : $default;
        $page = ['w' => $size('w:pgSz/@w:w', 595.3), 'h' => $size('w:pgSz/@w:h', 841.9)];
        $m = [];
        foreach (['top' => 70.9, 'right' => 70.9, 'bottom' => 56.7, 'left' => 70.9, 'header' => 35.4, 'footer' => 35.4] as $side => $default) {
            $m[$side] = abs($size('w:pgMar/@w:' . $side, $default));
        }
        $refs = [];
        if ($section instanceof \DOMElement) {
            $first = $xp->query('w:titlePg[not(@w:val="0" or @w:val="false")]', $section)->length > 0;
            foreach (['header', 'footer'] as $kind) {
                $type = $first ? 'first' : 'default';
                $refs[$kind] = $xp->evaluate('string(w:' . $kind . 'Reference[@w:type="' . $type . '"]/@r:id)', $section);
            }
        }
        $targets = $this->relations;
        $main = $this->blocks($body, $m);
        $parts = [];
        foreach ($refs as $kind => $id) {
            $root = $id !== '' && isset($targets[$id]) ? $this->part('word/' . ltrim($targets[$id], '/'))?->document->documentElement : null;
            $parts[$kind] = $root instanceof \DOMElement ? $this->blocks($root, $m) : '';
        }
        $pt = self::pt(...);
        return '<div class="xsa-paper" style="--xsa-w:' . self::number($page['w']) . '"><div class="xsa-paper-page" style="'
            . 'min-height:' . $pt($page['h']) . ';tab-size:' . $pt($this->tab) . '">'
            . '<div style="padding:' . $pt($m['header']) . ' ' . $pt($m['right']) . ' 0 ' . $pt($m['left']) . ';min-height:' . $pt($m['top']) . '">' . ($parts['header'] ?? '') . '</div>'
            . '<div style="padding:0 ' . $pt($m['right']) . ' 0 ' . $pt($m['left']) . '">' . $main . '</div>'
            . '<div class="xsa-paper-foot" style="padding:0 ' . $pt($m['right']) . ' ' . $pt($m['footer']) . ' ' . $pt($m['left']) . '">' . ($parts['footer'] ?? '') . '</div>'
            . $this->onPage . '</div></div>';
    }

    // ------------------------------------------------------------------
    // files

    /** Opens a part and its relations; null if it is missing or no XML. */
    private function part(string $name): ?\DOMXPath
    {
        $dom = new \DOMDocument();
        $xml = (string) $this->zip->getFromName($name);
        if ($xml === '' || !@$dom->loadXML($xml, LIBXML_NONET)) {
            return null;
        }
        $this->relations = [];
        $rels = new \DOMDocument();
        $xml = (string) $this->zip->getFromName(dirname($name) . '/_rels/' . basename($name) . '.rels');
        if ($xml !== '' && @$rels->loadXML($xml, LIBXML_NONET)) {
            foreach ($rels->documentElement->childNodes as $rel) {
                if ($rel instanceof \DOMElement && $rel->getAttribute('TargetMode') !== 'External') {
                    $this->relations[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
                }
            }
        }
        $xp = new \DOMXPath($dom);
        foreach (self::NS as $prefix => $uri) {
            $xp->registerNamespace($prefix, $uri);
        }
        return $this->xp = $xp;
    }

    private function readStyles(): void
    {
        $relations = $this->relations;
        $document = $this->xp;
        $settings = $this->part('word/settings.xml');
        $tab = $settings !== null ? (string) $settings->evaluate('string(//w:defaultTabStop/@w:val)') : '';
        $this->tab = (float) ($tab !== '' && (int) $tab > 0 ? $tab : 720) / self::TWIP;
        $xp = $this->part('word/styles.xml');
        if ($xp !== null) {
            $this->defaults = [
                'r' => $this->run($xp->query('//w:docDefaults/w:rPrDefault/w:rPr')->item(0)),
                'p' => $this->paragraph($xp->query('//w:docDefaults/w:pPrDefault/w:pPr')->item(0)),
            ];
            foreach ($xp->query('/w:styles/w:style') as $style) {
                $id = $style->getAttributeNS(self::W, 'styleId');
                $this->styles[$id] = [
                    'based' => (string) $xp->evaluate('string(w:basedOn/@w:val)', $style),
                    'r' => $this->run($xp->query('w:rPr', $style)->item(0)),
                    'p' => $this->paragraph($xp->query('w:pPr', $style)->item(0)),
                ];
                if ($style->getAttributeNS(self::W, 'type') === 'paragraph' && $style->getAttributeNS(self::W, 'default') === '1') {
                    $this->normal = $id;
                }
            }
        }
        $this->relations = $relations;
        $this->xp = $document;
    }

    /** @return array{r: array<string, string>, p: array<string, string>} the style with everything it is based on */
    private function style(string $id): array
    {
        $chain = [];
        for ($n = 0; $id !== '' && isset($this->styles[$id]) && $n < 12; $n++) {
            array_unshift($chain, $this->styles[$id]);
            $id = $this->styles[$id]['based'];
        }
        $result = ['r' => [], 'p' => []];
        foreach ($chain as $style) {
            $result = ['r' => $style['r'] + $result['r'], 'p' => $this->mergeTabs($result['p'], $style['p'])];
        }
        return $result;
    }

    // ------------------------------------------------------------------
    // properties

    /** @return array<string, string> properties of a w:rPr */
    private function run(?\DOMNode $rPr): array
    {
        $result = [];
        foreach ($rPr?->childNodes ?? [] as $p) {
            if (!$p instanceof \DOMElement) {
                continue;
            }
            $val = $p->getAttributeNS(self::W, 'val');
            $on = in_array($val, ['0', 'false', 'none', 'off'], true) ? '0' : '1';
            match ($p->localName) {
                'b', 'i', 'u', 'caps', 'strike', 'vanish' => $result[$p->localName] = $on,
                'sz' => $result['sz'] = $val,
                'color' => $result['color'] = $val,
                'vertAlign' => $result['vert'] = $val,
                'rFonts' => $result['font'] = $p->getAttributeNS(self::W, 'ascii') ?: ($result['font'] ?? ''),
                default => null,
            };
        }
        return array_filter($result, static fn(string $v): bool => $v !== '');
    }

    /** @return array<string, string> properties of a w:pPr */
    private function paragraph(?\DOMNode $pPr): array
    {
        $result = [];
        foreach ($pPr?->childNodes ?? [] as $p) {
            if (!$p instanceof \DOMElement) {
                continue;
            }
            $a = static fn(string $name): string => $p->getAttributeNS(self::W, $name);
            switch ($p->localName) {
                case 'jc':
                    $result['jc'] = $a('val');
                    break;
                case 'spacing':
                    foreach (['before', 'after', 'line', 'lineRule'] as $key) {
                        $result[$key] = $a($key);
                    }
                    break;
                case 'ind':
                    $result['left'] = $a('left') !== '' ? $a('left') : $a('start');
                    $result['right'] = $a('right') !== '' ? $a('right') : $a('end');
                    $result['first'] = $a('hanging') !== '' ? '-' . $a('hanging') : $a('firstLine');
                    break;
                case 'tabs':
                    $tabs = [];
                    foreach ($p->childNodes as $t) {
                        if ($t instanceof \DOMElement) {
                            $tabs[] = (int) $t->getAttributeNS(self::W, 'pos') . ':' . $t->getAttributeNS(self::W, 'val');
                        }
                    }
                    $result['tabs'] = implode(',', $tabs);
                    break;
            }
        }
        return array_filter($result, static fn(string $v): bool => $v !== '');
    }

    /** Later properties win; tab stops add up, "clear" takes one away. */
    private function mergeTabs(array $base, array $over): array
    {
        $tabs = [];
        foreach (explode(',', ($base['tabs'] ?? '') . ',' . ($over['tabs'] ?? '')) as $tab) {
            [$pos, $kind] = explode(':', $tab . ':');
            if ($kind === 'clear') {
                unset($tabs[(int) $pos]);
            } elseif ($pos !== '') {
                $tabs[(int) $pos] = $pos . ':' . $kind;
            }
        }
        ksort($tabs);
        return ['tabs' => implode(',', $tabs)] + $over + $base;
    }

    private function css(array $r): string
    {
        $css = 'font-family:' . self::font($r['font'] ?? '') . ';font-size:' . self::pt((float) ($r['sz'] ?? 20) / 2);
        $css .= ($r['b'] ?? '0') === '1' ? ';font-weight:bold' : '';
        $css .= ($r['i'] ?? '0') === '1' ? ';font-style:italic' : '';
        $lines = array_filter(['underline' => $r['u'] ?? '0', 'line-through' => $r['strike'] ?? '0'], static fn(string $v): bool => $v === '1');
        $css .= $lines !== [] ? ';text-decoration:' . implode(' ', array_keys($lines)) : '';
        $css .= ($r['caps'] ?? '0') === '1' ? ';text-transform:uppercase' : '';
        $css .= preg_match('/^[0-9A-Fa-f]{6}$/', $r['color'] ?? '') === 1 ? ';color:#' . $r['color'] : '';
        return $css . (in_array($r['vert'] ?? '', ['superscript', 'subscript'], true) ? ';vertical-align:' . substr($r['vert'], 0, -6) : '');
    }

    private static function font(string $name): string
    {
        $name = trim((string) preg_replace('/[^\p{L}\p{N} \-]/u', '', $name));
        return self::FONTS[mb_strtolower($name)] ?? ($name !== '' ? "'" . $name . "'," : '') . 'sans-serif';
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private static function pt(float $value): string
    {
        return 'calc(var(--xsa-pt)*' . self::number($value) . ')';
    }

    // ------------------------------------------------------------------
    // text

    /** Paragraphs and tables of a body, header, box or cell. */
    private function blocks(\DOMElement $parent, array $margins): string
    {
        $html = '';
        foreach ($parent->childNodes as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $html .= match ($node->localName) {
                'p' => $this->block($node, $margins),
                'tbl' => $this->table($node, $margins),
                'sdt', 'sdtContent', 'customXml', 'smartTag', 'ins' => $this->blocks($node, $margins),
                default => '',
            };
        }
        return $html;
    }

    private function block(\DOMElement $p, array $margins): string
    {
        $xp = $this->xp;
        $pPr = $xp->query('w:pPr', $p)->item(0);
        $id = (string) $xp->evaluate('string(w:pPr/w:pStyle/@w:val)', $p);
        $style = $this->style($id !== '' ? $id : $this->normal);
        $props = $this->mergeTabs($style['p'] + $this->defaults['p'], $this->paragraph($pPr));
        $runs = $style['r'] + $this->defaults['r'];

        /** @var list<string> $parts text between the tabs of the paragraph */
        $parts = [''];
        $boxes = '';
        $this->inline($p, $runs, $parts, $boxes, $margins);
        $stops = array_values(array_filter(explode(',', $props['tabs'] ?? '')));
        $html = $this->withTabs($parts, $stops);
        // an empty line is as high as its paragraph mark
        $mark = $this->run($xp->query('w:pPr/w:rPr', $p)->item(0)) + $runs;
        $empty = trim(strip_tags($html, ['img', 'br'])) === '';

        $css = '';
        $line = (float) ($props['line'] ?? 240);
        $css .= match ($props['lineRule'] ?? 'auto') {
            'exact', 'atLeast' => 'line-height:' . self::pt($line / self::TWIP) . ';',
            default => 'line-height:' . self::number($line / 240 * 1.15) . ';',
        };
        $align = ['center' => 'center', 'right' => 'right', 'end' => 'right', 'both' => 'justify'][$props['jc'] ?? ''] ?? '';
        $css .= $align !== '' ? 'text-align:' . $align . ';' : '';
        foreach (['before' => 'margin-top', 'after' => 'margin-bottom', 'left' => 'margin-left', 'right' => 'margin-right', 'first' => 'text-indent'] as $key => $name) {
            if ((float) ($props[$key] ?? 0) !== 0.0) {
                $css .= $name . ':' . self::pt((float) $props[$key] / self::TWIP) . ';';
            }
        }
        // the block's own font sets the height of a line: that of its first text
        $first = $empty ? $mark : $this->run($xp->query('w:r[w:t]/w:rPr|w:sdt/w:sdtContent/w:r[w:t]/w:rPr', $p)->item(0)) + $runs;
        return '<div class="xsa-paper-p" style="' . $css . $this->css(['b' => '0', 'i' => '0', 'u' => '0'] + $first) . '">' . $boxes . ($empty ? '&#8203;' : $html) . '</div>';
    }

    /**
     * Own tab stops: the text in front of one fills the way to it. Without
     * them the tabs stay, their width is the default one (CSS tab-size).
     *
     * @param list<string> $parts
     * @param list<string> $stops "position in twips:kind"
     */
    private function withTabs(array $parts, array $stops): string
    {
        $html = '';
        $at = 0.0;
        $last = count($parts) - 1;
        for ($i = 0; $i < $last; $i++) {
            $part = $parts[$i];
            if (!isset($stops[$i])) {
                $html .= $part . "\t";
                continue;
            }
            [$pos, $kind] = explode(':', $stops[$i]);
            $to = (float) $pos / self::TWIP;
            if ($kind === 'right' || $kind === 'center') {
                // the text behind the tab ends (or is centred) at the stop
                $html .= $part . '<span class="xsa-paper-tab" style="left:' . self::pt($to) . ';transform:translateX(' . ($kind === 'right' ? '-100%' : '-50%') . ')">' . $parts[$i + 1] . '</span>';
                $parts[$i + 1] = '';
            } else {
                $html .= '<span style="display:inline-block;text-indent:0;min-width:' . self::pt(max(0.0, $to - $at)) . '">' . $part . '</span>';
            }
            $at = $to;
        }
        return $html . $parts[$last];
    }

    /** @param list<string> $parts */
    private function inline(\DOMElement $parent, array $inherited, array &$parts, string &$boxes, array $margins): void
    {
        foreach ($parent->childNodes as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            if ($node->localName === 'r') {
                $this->textRun($node, $inherited, $parts, $boxes, $margins);
            } elseif (in_array($node->localName, ['hyperlink', 'ins', 'smartTag', 'sdt', 'sdtContent', 'fldSimple', 'customXml'], true)) {
                $this->inline($node, $inherited, $parts, $boxes, $margins);
            }
        }
    }

    /** @param list<string> $parts */
    private function textRun(\DOMElement $run, array $inherited, array &$parts, string &$boxes, array $margins): void
    {
        $xp = $this->xp;
        $own = $this->run($xp->query('w:rPr', $run)->item(0));
        $character = (string) $xp->evaluate('string(w:rPr/w:rStyle/@w:val)', $run);
        $props = $own + ($character !== '' ? $this->style($character)['r'] : []) + $inherited;
        if (($props['vanish'] ?? '0') === '1') {
            return;
        }
        $css = $this->css($props);
        $add = static function (string $html) use (&$parts, $css): void {
            $parts[count($parts) - 1] .= '<span style="' . $css . '">' . $html . '</span>';
        };
        foreach ($xp->query('w:t|w:tab|w:br|w:cr|w:sym|w:noBreakHyphen|w:drawing|w:pict|mc:AlternateContent/mc:Choice/w:drawing', $run) as $node) {
            switch ($node->localName) {
                case 't':
                    // characters of a symbol font lie in the private area of Unicode
                    $text = (string) preg_replace_callback('/[\x{F020}-\x{F0FF}]/u', static fn(array $m): string => self::SYMBOLS[sprintf('%02X', mb_ord($m[0]) & 0xFF)] ?? '', $node->textContent);
                    $add(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                    break;
                case 'tab':
                    $parts[] = '';
                    break;
                case 'br':
                case 'cr':
                    $parts[count($parts) - 1] .= in_array($node->getAttributeNS(self::W, 'type'), ['page', 'column'], true) ? '' : '<br>';
                    break;
                case 'noBreakHyphen':
                    $add('&#8209;');
                    break;
                case 'sym':
                    $add(self::SYMBOLS[strtoupper(substr($node->getAttributeNS(self::W, 'char'), -2))] ?? '');
                    break;
                case 'drawing':
                    $html = $this->drawing($node, $margins);
                    if ($xp->query('wp:anchor', $node)->length > 0) {
                        $boxes .= $html;
                    } else {
                        $parts[count($parts) - 1] .= $html;
                    }
                    break;
                case 'pict':
                    $boxes .= $this->picture($node, $margins);
                    break;
            }
        }
    }

    private function table(\DOMElement $tbl, array $margins): string
    {
        $html = '';
        foreach ($this->xp->query('w:tr', $tbl) as $tr) {
            $html .= '<tr>';
            foreach ($this->xp->query('w:tc', $tr) as $tc) {
                $width = (float) $this->xp->evaluate('number(w:tcPr/w:tcW[@w:type="dxa"]/@w:w)', $tc);
                $span = (int) $this->xp->evaluate('number(w:tcPr/w:gridSpan/@w:val)', $tc);
                $html .= '<td' . ($span > 1 ? ' colspan="' . $span . '"' : '')
                    . ($width > 0 ? ' style="width:' . self::pt($width / self::TWIP) . '"' : '') . '>' . $this->blocks($tc, $margins) . '</td>';
            }
            $html .= '</tr>';
        }
        $lines = $this->xp->query('w:tblPr/w:tblBorders/*[not(@w:val="nil" or @w:val="none")]|w:tblPr/w:tblStyle[@w:val="Tabellenraster" or @w:val="TableGrid"]', $tbl)->length > 0;
        return '<table' . ($lines ? ' class="xsa-paper-lines"' : '') . '>' . $html . '</table>';
    }

    // ------------------------------------------------------------------
    // pictures and text boxes

    private function image(string $relation): string
    {
        $target = $this->relations[$relation] ?? '';
        $type = self::IMAGES[strtolower(pathinfo($target, PATHINFO_EXTENSION))] ?? '';
        $bytes = $type !== '' ? (string) $this->zip->getFromName(str_starts_with($target, '/') ? ltrim($target, '/') : 'word/' . $target) : '';
        return $bytes === '' ? '' : 'data:image/' . $type . ';base64,' . base64_encode($bytes);
    }

    private function drawing(\DOMElement $drawing, array $margins): string
    {
        $xp = $this->xp;
        $w = (float) $xp->evaluate('number(*/wp:extent/@cx)', $drawing) / self::EMU;
        $h = (float) $xp->evaluate('number(*/wp:extent/@cy)', $drawing) / self::EMU;
        $box = $xp->query('.//wps:txbx/w:txbxContent', $drawing)->item(0);
        $src = $box === null ? $this->image((string) $xp->evaluate('string(.//a:blip/@r:embed)', $drawing)) : '';
        if ($box === null && $src === '') {
            return '';
        }
        $size = 'width:' . self::pt($w) . ';height:' . self::pt($h);
        $anchor = $xp->query('wp:anchor', $drawing)->item(0);
        if ($anchor === null) {
            return $src === '' ? '' : '<img src="' . $src . '" alt="" style="' . $size . '">';
        }
        $side = static fn(string $axis, string $path): string => (string) $xp->evaluate('string(wp:position' . $axis . '/' . $path . ')', $anchor);
        $inset = 'padding:';
        foreach (['tIns' => 3.6, 'rIns' => 7.2, 'bIns' => 3.6, 'lIns' => 7.2] as $name => $default) {
            $value = $box === null ? '0' : (string) $xp->evaluate('string(.//wps:bodyPr/@' . $name . ')', $drawing);
            $inset .= self::pt($value === '' ? $default : (float) $value / self::EMU) . ' ';
        }
        return $this->place(
            $src !== '' ? '<img src="' . $src . '" alt="" style="width:100%;height:100%">' : $this->blocks($box, $margins),
            $size . ';' . rtrim($inset),
            $side('H', '@relativeFrom'),
            (float) $side('H', 'wp:posOffset') / self::EMU,
            $side('H', 'wp:align'),
            $side('V', '@relativeFrom'),
            (float) $side('V', 'wp:posOffset') / self::EMU,
            $margins
        );
    }

    /** Older files (VML): a text box or picture with its place in the style. */
    private function picture(\DOMElement $pict, array $margins): string
    {
        $xp = $this->xp;
        $shape = $xp->query('v:shape|v:rect|v:group/v:shape', $pict)->item(0);
        if (!$shape instanceof \DOMElement) {
            return '';
        }
        $css = [];
        foreach (explode(';', $shape->getAttribute('style')) as $rule) {
            [$name, $value] = array_map('trim', explode(':', $rule . ':'));
            $css[$name] = $value;
        }
        $points = static fn(string $name): float => (float) ($css[$name] ?? 0) * (str_ends_with($css[$name] ?? '', 'in') ? 72 : 1);
        $box = $xp->query('v:textbox/w:txbxContent', $shape)->item(0);
        $src = $box === null ? $this->image((string) $xp->evaluate('string(v:imagedata/@r:id)', $shape)) : '';
        if ($box === null && $src === '') {
            return '';
        }
        return $this->place(
            $box !== null ? $this->blocks($box, $margins) : '<img src="' . $src . '" alt="" style="width:100%;height:100%">',
            'width:' . self::pt($points('width')) . ';height:' . self::pt($points('height')),
            $css['mso-position-horizontal-relative'] ?? 'column',
            $points('margin-left'),
            $css['mso-position-horizontal'] ?? '',
            $css['mso-position-vertical-relative'] ?? 'paragraph',
            $points('margin-top'),
            $margins
        );
    }

    /** At its paragraph, or (measured from the page) on the page. */
    private function place(string $html, string $css, string $fromX, float $x, string $align, string $fromY, float $y, array $margins): string
    {
        $onPage = in_array($fromY, ['page', 'margin', 'topMargin'], true);
        $left = $x + match (true) {
            $onPage && $fromX !== 'page' => $margins['left'],
            !$onPage && $fromX === 'page' => -$margins['left'],
            default => 0.0,
        };
        $horizontal = match ($align) {
            'right' => 'right:' . ($onPage && $fromX !== 'page' ? self::pt($margins['right']) : '0'),
            'center' => 'left:50%;transform:translateX(-50%)',
            default => 'left:' . self::pt($align === 'left' ? $left - $x : $left),
        };
        $box = '<div class="xsa-paper-box" style="' . $horizontal . ';top:' . self::pt($y + ($fromY === 'margin' ? $margins['top'] : 0.0)) . ';' . $css . '">' . $html . '</div>';
        if ($onPage) {
            $this->onPage .= $box;
            return '';
        }
        return $box;
    }
}
