<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * Removes personal data from a copy of a Word template before it leaves
 * the plugin (download, export, revising with an AI): Word keeps the value
 * of the last mail merge in every merge field (e.g. a real student's
 * name), the path of the merge data source and the names of the authors.
 * Every merge field result becomes «FieldName»; the mail merge settings,
 * the data source and author names are removed. Fields, text and layout
 * stay. The original file is never changed.
 */
final class TemplateCleaner
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public static function clean(string $docx): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_clean');
        file_put_contents($tmp, $docx);
        $zip = new \ZipArchive();
        try {
            if ($zip->open($tmp) !== true) {
                return $docx;
            }
            $remove = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('#^word/(document|header\d*|footer\d*|footnotes|endnotes)\.xml$#', $name)) {
                    $zip->addFromString($name, self::cleanFields((string) $zip->getFromIndex($i)));
                } elseif ($name === 'word/settings.xml') {
                    // mail merge: data source path, query, last record
                    $zip->addFromString($name, (string) preg_replace('#<w:mailMerge\b.*?</w:mailMerge>|<w:mailMerge\b[^>]*/>#s', '', (string) $zip->getFromIndex($i)));
                } elseif ($name === 'word/_rels/settings.xml.rels') {
                    $zip->addFromString($name, (string) preg_replace('#<Relationship\b[^>]*(mailMergeSource|recipientData|attachedTemplate)[^>]*/>#', '', (string) $zip->getFromIndex($i)));
                } elseif (preg_match('#^word/recipientData\d*\.xml$#', $name)) {
                    $remove[] = $name;
                } elseif ($name === 'docProps/core.xml') {
                    $zip->addFromString($name, (string) preg_replace(
                        '#<(dc:creator|cp:lastModifiedBy)([^>]*)>.*?</\1>#s',
                        '<$1$2></$1>',
                        (string) $zip->getFromIndex($i)
                    ));
                }
            }
            foreach ($remove as $name) {
                $zip->deleteName($name);
            }
            $zip->close();
            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /** Every merge field result in this part becomes «FieldName». */
    public static function cleanFields(string $xml): string
    {
        $dom = new \DOMDocument();
        if ($xml === '' || !@$dom->loadXML($xml, LIBXML_NONET)) {
            return $xml;
        }
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('w', self::W);
        // simple fields
        foreach (iterator_to_array($xp->query('//w:fldSimple')) as $field) {
            $name = FieldConverter::mergeFieldName($field->getAttributeNS(self::W, 'instr'));
            if ($name !== null) {
                self::setResult($dom, $xp, iterator_to_array($xp->query('.//w:r', $field)), $field, null, $name);
            }
        }
        // complex fields: begin, instruction, separate, result runs, end
        $depth = 0;
        $instr = '';
        $inResult = false;
        $resultRuns = [];
        foreach (iterator_to_array($xp->query('//w:r')) as $run) {
            $char = $xp->query('w:fldChar', $run)->item(0);
            $type = $char instanceof \DOMElement ? $char->getAttributeNS(self::W, 'fldCharType') : '';
            if ($type === 'begin') {
                $depth++;
                if ($depth === 1) {
                    $instr = '';
                    $inResult = false;
                    $resultRuns = [];
                }
                continue;
            }
            if ($depth === 1 && $type === 'separate') {
                $inResult = true;
                continue;
            }
            if ($type === 'end') {
                if ($depth === 1) {
                    $name = FieldConverter::mergeFieldName($instr);
                    if ($name !== null) {
                        self::setResult($dom, $xp, $resultRuns, $run->parentNode, $run, $name);
                    }
                }
                $depth = max(0, $depth - 1);
                continue;
            }
            if ($depth === 1 && !$inResult) {
                foreach ($xp->query('w:instrText', $run) as $t) {
                    $instr .= $t->textContent;
                }
            } elseif ($depth === 1 && $inResult) {
                $resultRuns[] = $run;
            }
        }
        $dom->encoding = 'UTF-8';
        return FieldConverter::expandEmptyText((string) $dom->saveXML());
    }

    /**
     * @param list<\DOMElement> $runs result runs of the field
     */
    private static function setResult(\DOMDocument $dom, \DOMXPath $xp, array $runs, \DOMNode $parent, ?\DOMNode $before, string $name): void
    {
        $placeholder = '«' . $name . '»';
        $first = null;
        foreach ($runs as $run) {
            foreach (iterator_to_array($xp->query('w:t | w:tab | w:br | w:cr', $run)) as $node) {
                if ($first === null && $node->localName === 't') {
                    $first = $node;
                    continue;
                }
                $run->removeChild($node);
            }
        }
        if ($first !== null) {
            $first->textContent = $placeholder;
            return;
        }
        $run = $runs[0] ?? $dom->createElementNS(self::W, 'w:r');
        $t = $dom->createElementNS(self::W, 'w:t');
        $t->textContent = $placeholder;
        $run->appendChild($t);
        if (!isset($runs[0])) {
            $before !== null ? $before->parentNode->insertBefore($run, $before) : $parent->appendChild($run);
        }
    }
}
