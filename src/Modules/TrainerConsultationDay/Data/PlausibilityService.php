<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Check\AutoFix;
use SchoolAdministration\Check\CheckContext;
use SchoolAdministration\Check\Checker;
use SchoolAdministration\Check\CheckRow;
use SchoolAdministration\Check\Finding;
use SchoolAdministration\Check\Severity;
use SchoolAdministration\Letters\TemplateMerger;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\EntryTemplates;

/**
 * Runs the plausibility check for the data sources of an entry and saves
 * the findings. All rows of the entry are checked together, the values
 * as in the files after the safe automatic corrections. Only what matters
 * for the letters is checked: the columns that fill a field of the active
 * letter template and the "one letter per" column. Errors are only what
 * breaks a letter; everything else is a hint (hidden by default, never
 * blocks printing); other columns never get findings, so findings of
 * columns that are no longer used disappear with the next check. Which
 * column is what comes from the field mapping. Run again whenever the
 * field mapping or the active template changes.
 */
final class PlausibilityService
{
    /**
     * Time of the last change of the rules (unix time): sources checked
     * before are checked again automatically (ensureChecked).
     */
    public const RULES_CHANGED_AT = 1797192700;

    private SourceRepository $sources;
    private CheckRepository $checks;

    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly \ILIAS\ResourceStorage\Services $irss
    ) {
        $this->sources = new SourceRepository($db);
        $this->checks = new CheckRepository($db);
    }

    /**
     * @param list<int>|null $sourceIds sources to save the result for, null = all
     * @return int number of checked sources
     */
    public function check(int $entryId, ?array $sourceIds = null): int
    {
        $all = $this->sources->getByEntry($entryId);
        if ($all === []) {
            return 0;
        }
        $rows = [];
        $raw = [];
        foreach ($all as $source) {
            $table = $this->sources->getTable($source, null, true);
            foreach ($table->rows as $i => $cells) {
                $named = [];
                foreach ($source->header as $c => $column) {
                    $named[$column] ??= (string) ($cells[$c] ?? '');
                }
                $line = $table->lineOf($i);
                $rows[] = new CheckRow($source->id, $line, $named);
                $raw[$source->id][$line] = $named;
            }
        }
        $required = $this->required($entryId);
        $context = new CheckContext(
            $rows,
            $this->sources->ensureMapping($entryId) ?? [],
            $required,
            $required !== [] ? array_map('strval', array_keys($required)) : null,
            $this->mailUsed($entryId)
        );
        // safe automatic corrections (spaces, postal code zero, ...); the
        // rules then see the corrected values, the findings keep the value
        // of the file (corrections by a person refer to it)
        $fixes = (new AutoFix())->run($context);
        $fixed = [];
        foreach ($fixes as $fix) {
            $fixed[$fix['sourceId']][$fix['line']][$fix['column']] = $fix['after'];
        }
        $context = $context->withRows(array_map(
            static fn(CheckRow $r) => isset($fixed[$r->sourceId][$r->line])
                ? new CheckRow($r->sourceId, $r->line, array_replace($r->cells, $fixed[$r->sourceId][$r->line]))
                : $r,
            $rows
        ));
        $checker = new Checker();
        $findings = array_map(static fn(Finding $f) => isset($fixed[$f->sourceId][$f->line][$f->column])
            ? new Finding($f->sourceId, $f->line, $f->column, $f->rule, $f->severity, $raw[$f->sourceId][$f->line][$f->column] ?? $f->original, $f->suggestion)
            : $f, $checker->run($context));
        $empty = [];
        foreach ($checker->emptyRows($context) as $row) {
            $empty[$row->sourceId][] = $row->line;
        }
        $ignoredRows = $this->checks->getIgnoredRows($entryId);

        $done = 0;
        foreach ($all as $source) {
            if ($sourceIds !== null && !in_array($source->id, $sourceIds, true)) {
                continue;
            }
            $this->checks->dropStaleOverrides($source->id, $raw[$source->id] ?? []);
            $this->checks->replaceAutoFixes($source->id, array_values(array_filter($fixes, static fn(array $f) => $f['sourceId'] === $source->id)));
            $this->checks->saveCheck($entryId, $source->id, array_values(array_filter(
                $findings,
                static fn($f) => $f->sourceId === $source->id
            )));
            // empty rows are skipped, ignored rows are not used for letters
            $this->sources->setSkipped($source->id, $empty[$source->id] ?? [], $ignoredRows[$source->id] ?? []);
            $done++;
        }
        return $done;
    }

    /**
     * Are the data of the entry clean? Clean = every data source that is
     * used (merged into the data set) is checked and has no open errors.
     * Nothing is blocked by it: letters and accounts are made for all
     * records; open problems are only shown as a hint.
     *
     * @return array{clean: bool, unchecked: int, errors: int, first: ?int, records: int} first: id of the first source with open problems; records: records with open problems
     */
    public function state(int $entryId): array
    {
        $state = ['clean' => true, 'unchecked' => 0, 'errors' => 0, 'first' => null, 'records' => 0];
        foreach ($this->usedSources($entryId) as $source) {
            $status = $this->checks->getStatus($source->id);
            $lines = [];
            foreach ($this->checks->getFindings($source->id) as $f) {
                if ($f->isOpen()) {
                    $lines[$f->line] = true;
                }
            }
            $state['records'] += count($lines);
            if ($lines !== []) {
                $state['first'] ??= $source->id;
            }
            if ($status['checked_at'] === 0) {
                $state['unchecked']++;
            }
            $state['errors'] += $status['errors'];
            if ($status['checked_at'] === 0 || $status['errors'] > 0) {
                $state['clean'] = false;
                $state['first'] ??= $source->id;
            }
        }
        return $state;
    }

    /** Checks the used data sources that were never checked (e.g. added before the check existed). */
    public function ensureChecked(int $entryId): void
    {
        $ids = [];
        foreach ($this->usedSources($entryId) as $source) {
            if ($this->checks->getStatus($source->id)['checked_at'] < self::RULES_CHANGED_AT) {
                $ids[] = $source->id;
            }
        }
        if ($ids !== []) {
            $this->check($entryId, $ids);
        }
    }

    /** @return list<\SchoolAdministration\Modules\TrainerConsultationDay\Data\Source> sources merged into the data set */
    private function usedSources(int $entryId): array
    {
        $header = $this->sources->getReferenceHeader($entryId);
        if ($header === null) {
            return [];
        }
        return array_values(array_filter(
            $this->sources->getByEntry($entryId),
            fn(Source $s) => $this->sources->isMerged($s, $header)
        ));
    }

    /** @return array<string, Severity> column => severity if empty */
    private function required(int $entryId): array
    {
        $mapping = $this->sources->getPlaceholderMapping($entryId);
        $required = [];
        $templates = new EntryTemplates($entryId, $this->db, $this->irss);
        $template = $templates->getSelected();
        if ($template !== null) {
            try {
                $names = (new TemplateMerger($templates->getContent($template), $template['file_name']))->getPlaceholders();
                foreach ($mapping->effective($names) as $column) {
                    $required[$column] = Severity::WARNING;
                }
            } catch (\Throwable) {
                // without a readable template only the grouping column is required
            }
        }
        // "E-Mail (Versand)" is checked even if it is not in the letter
        $email = $mapping->emailColumn();
        if ($email !== null) {
            $required[$email] ??= Severity::WARNING;
        }
        // further columns chosen in the overview ("missing data"): only hints
        $header = $this->sources->getReferenceHeader($entryId) ?? [];
        foreach ((new MissingRepository($this->db))->extraColumns($entryId) as $column) {
            if (in_array($column, $header, true)) {
                $required[$column] ??= Severity::WARNING;
            }
        }
        $group = $mapping->groupColumn();
        if ($group !== null) {
            $required[$group] = Severity::ERROR;
        }
        return $required;
    }

    /** The plugin sends mails (booking mails switched on) or creates accounts with the address. */
    private function mailUsed(int $entryId): bool
    {
        $day = (new \SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository($this->db))->get($entryId);
        if ($day->notifyBooking || $day->notifyCancel || $day->remindsBefore() > 0) {
            return true;
        }
        return (new \SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository($this->db))->get($entryId)->usesAccounts();
    }
}
