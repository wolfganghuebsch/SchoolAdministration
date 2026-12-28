<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * Grey words in a letter that is finished in Word: they show where the
 * subject and the text belong (user message 2026-12-27, "Die Betreffzeile
 * muss zumindest angedeutet sein um sie zu finden").
 *
 * They are the placeholder of a Word content control: one click selects the
 * whole hint, typing replaces it in the format of its line, and the control
 * is gone then (w:temporary). A hint nobody replaces is printed.
 *
 * The filled letter carries two marks: SUBJECT stands in place of the
 * subject, BODY behind the salutation. The text belongs into the empty
 * lines below the salutation; without an empty line (a template with a text
 * of its own) there is no hint for it.
 */
final class WritingHints
{
    public const SUBJECT = "\u{E011}";
    public const BODY = "\u{E012}";

    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    /** Anything that makes a paragraph more than an empty line. */
    private const CONTENT = './/w:t[normalize-space(translate(., "' . "\u{00A0}" . '", " ")) != ""]|.//w:tab[parent::w:r]|.//w:br|.//w:cr|.//w:sym|.//w:drawing|.//w:pict|.//w:object|.//w:fldChar|.//w:fldSimple|.//w:sdt|.//w:sectPr';

    private \DOMXPath $xp;
    private int $id = 0;

    private function __construct(private readonly \DOMDocument $dom, private readonly string $style)
    {
        $this->xp = new \DOMXPath($dom);
        $this->xp->registerNamespace('w', self::W);
    }

    /** The letter with its hints instead of the marks; an empty hint is left out. */
    public static function insert(string $docx, string $subject, string $body): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_hint');
        file_put_contents($tmp, $docx);
        $zip = new \ZipArchive();
        try {
            if ($zip->open($tmp) !== true) {
                return $docx;
            }
            [$style, $styles] = self::placeholderStyle((string) $zip->getFromName('word/styles.xml'));
            $used = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $xml = preg_match('#^word/(document|header\d*|footer\d*)\.xml$#', $name) ? (string) $zip->getFromIndex($i) : '';
                if (!str_contains($xml, self::SUBJECT) && !str_contains($xml, self::BODY)) {
                    continue;
                }
                $dom = new \DOMDocument();
                if (@$dom->loadXML($xml, LIBXML_NONET)) {
                    $hints = new self($dom, $style);
                    $hints->subjects(trim($subject));
                    $hints->bodies(trim($body));
                    $used = $used || $hints->id > 0;
                    // else the marks come back as numeric entities
                    $dom->encoding = 'UTF-8';
                    $xml = (string) $dom->saveXML();
                }
                $zip->addFromString($name, str_replace([self::SUBJECT, self::BODY], ["\u{00A0}", ''], $xml));
            }
            if ($used && $styles !== null) {
                $zip->addFromString('word/styles.xml', $styles);
            }
            $zip->close();
            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Word's own style "Placeholder Text" (grey), added if the template has none.
     *
     * @return array{0: string, 1: ?string} its id, and the changed styles.xml
     */
    private static function placeholderStyle(string $xml): array
    {
        $dom = new \DOMDocument();
        if ($xml === '' || !@$dom->loadXML($xml, LIBXML_NONET)) {
            return ['', null];
        }
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('w', self::W);
        $id = (string) $xp->evaluate('string(/w:styles/w:style[@w:type="character"][translate(w:name/@w:val, "PT", "pt")="placeholder text"]/@w:styleId)');
        if ($id !== '') {
            return [$id, null];
        }
        $id = 'XsaPlaceholderText';
        $new = $dom->createDocumentFragment();
        $new->appendXML('<w:style xmlns:w="' . self::W . '" w:type="character" w:styleId="' . $id . '"><w:name w:val="Placeholder Text"/>'
            . '<w:uiPriority w:val="99"/><w:semiHidden/><w:rPr><w:color w:val="808080"/></w:rPr></w:style>');
        $dom->documentElement->appendChild($new);
        return [$id, (string) $dom->saveXML()];
    }

    private function subjects(string $hint): void
    {
        if ($hint === '') {
            return;
        }
        foreach (iterator_to_array($this->xp->query('//w:r/w:t[contains(., "' . self::SUBJECT . '")]')) as $t) {
            $run = $t->parentNode;
            $format = $this->xp->query('w:rPr', $run)->item(0);
            // the run may hold more than the field, e.g. "Betreff: «Betreff»"
            [$before, $after] = explode(self::SUBJECT, $t->textContent, 2);
            $rest = $this->run($format, $after);
            while ($t->nextSibling !== null) {
                $rest->appendChild($t->nextSibling);
            }
            $run->parentNode->insertBefore($this->control($format, $hint, false), $run->nextSibling);
            if ($this->xp->query('*[not(self::w:rPr)]', $rest)->length > 0) {
                $run->parentNode->insertBefore($rest, $run->nextSibling->nextSibling);
            }
            $t->nodeValue = '';
            $t->appendChild($this->dom->createTextNode($before));
            if ($before === '') {
                $run->removeChild($t);
            }
            if ($this->xp->query('*[not(self::w:rPr)]', $run)->length === 0) {
                $run->parentNode->removeChild($run);
            }
        }
    }

    private function bodies(string $hint): void
    {
        if ($hint === '') {
            return;
        }
        foreach (iterator_to_array($this->xp->query('//w:p[w:r/w:t[contains(., "' . self::BODY . '")]]')) as $p) {
            $empty = [];
            for ($next = $p->nextSibling; $next !== null; $next = $next->nextSibling) {
                if (!$next instanceof \DOMElement || str_starts_with($next->localName, 'bookmark') || $next->localName === 'proofErr') {
                    continue;
                }
                if ($next->localName !== 'p' || $this->xp->query(self::CONTENT, $next)->length > 0) {
                    break;
                }
                $empty[] = $next;
            }
            // one empty line stays below the salutation
            $line = $empty[1] ?? $empty[0] ?? null;
            if ($line === null) {
                continue;
            }
            $format = $this->xp->query('w:pPr/w:rPr', $line)->item(0) ?? $this->xp->query('w:r/w:rPr', $line)->item(0);
            foreach (iterator_to_array($this->xp->query('w:r', $line)) as $run) {
                $line->removeChild($run);
            }
            $sdt = $this->control($format, $hint, true);
            $line->parentNode->replaceChild($sdt, $line);
            $line->appendChild($this->hintRun($format, $hint));
            $sdt->lastChild->appendChild($line);
        }
    }

    /** The content control: around the hint in its line, or ($block) around a whole paragraph the caller puts in. */
    private function control(?\DOMNode $format, string $hint, bool $block): \DOMElement
    {
        $sdt = $this->element('sdt');
        $pr = $sdt->appendChild($this->element('sdtPr'));
        if ($format !== null) {
            $pr->appendChild($this->format($format));
        }
        // the name on the frame while the cursor is in it
        $pr->appendChild($this->element('alias', $hint));
        $pr->appendChild($this->element('id', (string) (910000 + ++$this->id)));
        $pr->appendChild($this->element('temporary'));
        $pr->appendChild($this->element('showingPlcHdr'));
        $content = $sdt->appendChild($this->element('sdtContent'));
        if (!$block) {
            $content->appendChild($this->hintRun($format, $hint));
        }
        return $sdt;
    }

    private function hintRun(?\DOMNode $format, string $hint): \DOMElement
    {
        $rPr = $format !== null ? $this->format($format) : $this->element('rPr');
        // the grey of the style counts, not a colour of the line
        foreach (iterator_to_array($this->xp->query('w:rStyle|w:color', $rPr)) as $own) {
            $rPr->removeChild($own);
        }
        $rPr->insertBefore($this->style !== '' ? $this->element('rStyle', $this->style) : $this->element('color', '808080'), $rPr->firstChild);
        return $this->run($rPr, $hint);
    }

    private function run(?\DOMNode $format, string $text): \DOMElement
    {
        $run = $this->element('r');
        if ($format !== null) {
            $run->appendChild($format->cloneNode(true));
        }
        if ($text === '') {
            return $run;
        }
        $t = $run->appendChild($this->element('t'));
        $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        $t->appendChild($this->dom->createTextNode($text));
        return $run;
    }

    /** A copy of the character format, without the marks of tracked changes a paragraph mark can have. */
    private function format(\DOMNode $rPr): \DOMElement
    {
        $copy = $rPr->cloneNode(true);
        foreach (iterator_to_array($this->xp->query('w:ins|w:del|w:moveFrom|w:moveTo|w:rPrChange', $copy)) as $node) {
            $copy->removeChild($node);
        }
        return $copy;
    }

    private function element(string $name, ?string $val = null): \DOMElement
    {
        $element = $this->dom->createElementNS(self::W, 'w:' . $name);
        if ($val !== null) {
            $element->setAttributeNS(self::W, 'w:val', $val);
        }
        return $element;
    }
}
