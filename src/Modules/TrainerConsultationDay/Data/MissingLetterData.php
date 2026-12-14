<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Letters\TemplateMerger;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\EntryTemplates;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\RecipientGrouper;
use SchoolAdministration\Recipients\Trainee;

/**
 * Which data the letters need and do not have, per trainee:
 * - fields of the active template that have a column in the field mapping
 *   (a field of the letter itself, e.g. the contact person, counts for
 *   every trainee of the letter; a field of the repeated block per trainee),
 * - further columns chosen in the overview (mostly filled, empty for some).
 * Automatic and unmapped fields are no data of the person and never count.
 * What was missing once stays listed (MissingRepository) and is marked as
 * entered with its value once it has one.
 */
final class MissingLetterData
{
    /** A further column is suggested if more than this share of the rows has a value. */
    public const MOSTLY_FILLED = 0.5;

    private MissingRepository $repo;
    private SourceRepository $sources;

    public function __construct(private readonly \ilDBInterface $db, private readonly \ILIAS\ResourceStorage\Services $irss)
    {
        $this->repo = new MissingRepository($db);
        $this->sources = new SourceRepository($db);
    }

    /**
     * Synchronises the log with the current data and returns the list.
     *
     * @return list<array{class: string, last: string, first: string, company: string, email: string, recipient: string, open: list<string>, done: list<array{field: string, value: string}>}>
     */
    public function report(int $entryId): array
    {
        $fields = $this->fields($entryId);
        $mapping = $this->sources->getPlaceholderMapping($entryId);
        $recipients = (new RecipientGrouper())->group($this->sources->getTrainees($entryId), $mapping->groupColumn());
        $people = self::people($recipients, $fields);
        $current = array_map(static fn(array $p) => $p['missing'], $people);
        $sync = self::sync($current, $this->repo->log($entryId), time());
        foreach ($sync['add'] as [$person, $field]) {
            $this->repo->add($entryId, $person, $field);
        }
        foreach ($sync['resolve'] as [$person, $field]) {
            $this->repo->setResolved($entryId, $person, $field, time());
        }
        foreach ($sync['reopen'] as [$person, $field]) {
            $this->repo->setResolved($entryId, $person, $field, 0);
        }
        return self::rows($people, $sync['state'], $fields);
    }

    /**
     * Mostly filled columns (more than half of the rows) that are empty for
     * some and not yet used by the letter: column => filled share in percent.
     *
     * @return array<string, int>
     */
    public function candidates(int $entryId): array
    {
        $header = $this->sources->getReferenceHeader($entryId) ?? [];
        $used = array_map(static fn(array $f) => $f['column'], array_filter($this->fields($entryId), static fn(array $f) => !$f['extra']));
        return self::mostlyFilled($this->sources->getTrainees($entryId), array_values(array_diff($header, $used)));
    }

    /**
     * Fields to check: label => column, per trainee or of the letter, further column.
     *
     * @return array<string, array{column: string, block: bool, extra: bool}>
     */
    public function fields(int $entryId): array
    {
        $fields = [];
        $templates = new EntryTemplates($entryId, $this->db, $this->irss);
        $template = $templates->getSelected();
        if ($template !== null) {
            try {
                $info = (new TemplateMerger($templates->getContent($template), $template['file_name']))->getPlaceholderInfo();
                $inBlock = [];
                foreach ($info as $f) {
                    $inBlock[$f['name']] = ($inBlock[$f['name']] ?? false) || $f['in_block'];
                }
                foreach ($this->sources->getPlaceholderMapping($entryId)->effective(array_keys($inBlock)) as $name => $column) {
                    $fields['[' . $name . ']'] = ['column' => $column, 'block' => $inBlock[$name] ?? false, 'extra' => false];
                }
            } catch (\Throwable) {
                // without a readable template only the further columns
            }
        }
        $header = $this->sources->getReferenceHeader($entryId) ?? [];
        foreach ($this->repo->extraColumns($entryId) as $column) {
            if (in_array($column, $header, true) && !isset($fields[$column])) {
                $fields[$column] = ['column' => $column, 'block' => true, 'extra' => true];
            }
        }
        return $fields;
    }

    /** Identity of a trainee across new versions of the file: hash of class, last and first name. */
    public static function personKey(Trainee $t): string
    {
        $part = static fn(F $f) => mb_strtolower(trim($t->get($f->value)));
        return sha1($part(F::TRAINEE_CLASS) . '|' . $part(F::TRAINEE_LAST_NAME) . '|' . $part(F::TRAINEE_FIRST_NAME));
    }

    /**
     * Every trainee once (first row) with the fields that have no value.
     *
     * @param array<string, Recipient> $recipients
     * @param array<string, array{column: string, block: bool, extra: bool}> $fields
     * @return array<string, array{trainee: Trainee, recipient: Recipient, missing: list<string>}> person key => data
     */
    public static function people(array $recipients, array $fields): array
    {
        $people = [];
        foreach ($recipients as $recipient) {
            foreach ($recipient->getTrainees() as $trainee) {
                $key = self::personKey($trainee);
                if (isset($people[$key])) {
                    continue;
                }
                $missing = [];
                foreach ($fields as $label => $f) {
                    $value = $f['block'] ? $trainee->get($f['column']) : $recipient->get($f['column']);
                    if (trim($value) === '') {
                        $missing[] = (string) $label;
                    }
                }
                $people[$key] = ['trainee' => $trainee, 'recipient' => $recipient, 'missing' => $missing];
            }
        }
        return $people;
    }

    /**
     * What to write into the log: new missing fields, fields that got a
     * value, fields missing again; and the resulting state.
     *
     * @param array<string, list<string>> $current person => missing fields now
     * @param array<string, int> $log "<person>|<field>" => resolved (0 = missing)
     * @return array{add: list<array{0: string, 1: string}>, resolve: list<array{0: string, 1: string}>, reopen: list<array{0: string, 1: string}>, state: array<string, int>}
     */
    public static function sync(array $current, array $log, int $now): array
    {
        $result = ['add' => [], 'resolve' => [], 'reopen' => [], 'state' => $log];
        $now = max(1, $now);
        $missingNow = [];
        foreach ($current as $person => $fields) {
            foreach ($fields as $field) {
                $key = $person . '|' . $field;
                $missingNow[$key] = true;
                if (!array_key_exists($key, $log)) {
                    $result['add'][] = [(string) $person, $field];
                    $result['state'][$key] = 0;
                } elseif ($log[$key] > 0) {
                    $result['reopen'][] = [(string) $person, $field];
                    $result['state'][$key] = 0;
                }
            }
        }
        foreach ($log as $key => $resolved) {
            // only persons still in the data get a value; others stay as they are
            [$person, $field] = explode('|', (string) $key, 2);
            if ($resolved === 0 && !isset($missingNow[$key]) && isset($current[$person])) {
                $result['resolve'][] = [$person, $field];
                $result['state'][$key] = $now;
            }
        }
        return $result;
    }

    /**
     * Rows of the list: trainees that miss or missed something, by class and name.
     *
     * @param array<string, array{trainee: Trainee, recipient: Recipient, missing: list<string>}> $people
     * @param array<string, int> $state
     * @param array<string, array{column: string, block: bool, extra: bool}> $fields
     */
    public static function rows(array $people, array $state, array $fields): array
    {
        $byPerson = [];
        foreach ($state as $key => $resolved) {
            [$person, $field] = explode('|', (string) $key, 2);
            $byPerson[$person][$field] = $resolved;
        }
        $rows = [];
        foreach ($people as $person => $p) {
            if (!isset($byPerson[$person])) {
                continue;
            }
            $t = $p['trainee'];
            $r = $p['recipient'];
            $open = [];
            $done = [];
            foreach ($byPerson[$person] as $field => $resolved) {
                if ($resolved === 0) {
                    $open[] = (string) $field;
                } else {
                    $f = $fields[$field] ?? null;
                    $value = $f === null ? '' : ($f['block'] ? $t->get($f['column']) : $r->get($f['column']));
                    $done[] = ['field' => (string) $field, 'value' => trim($value)];
                }
            }
            $rows[] = [
                'class' => $t->get(F::TRAINEE_CLASS->value),
                'last' => $t->get(F::TRAINEE_LAST_NAME->value),
                'first' => $t->get(F::TRAINEE_FIRST_NAME->value),
                'company' => $r->get(F::COMPANY->value),
                'email' => $r->getEmail(),
                'recipient' => $r->key,
                'open' => $open,
                'done' => $done,
            ];
        }
        usort($rows, static fn(array $a, array $b) => [mb_strtolower($a['class']), mb_strtolower($a['last']), mb_strtolower($a['first'])]
            <=> [mb_strtolower($b['class']), mb_strtolower($b['last']), mb_strtolower($b['first'])]);
        return $rows;
    }

    /**
     * @param list<Trainee> $trainees
     * @param list<string> $columns
     * @return array<string, int> column => filled share in percent (only "mostly filled" and not complete)
     */
    public static function mostlyFilled(array $trainees, array $columns): array
    {
        $total = count($trainees);
        $result = [];
        if ($total === 0) {
            return $result;
        }
        foreach ($columns as $column) {
            $filled = count(array_filter($trainees, static fn(Trainee $t) => trim($t->get($column)) !== ''));
            if ($filled < $total && $filled / $total > self::MOSTLY_FILLED) {
                $result[$column] = (int) floor(100 * $filled / $total);
            }
        }
        return $result;
    }
}
