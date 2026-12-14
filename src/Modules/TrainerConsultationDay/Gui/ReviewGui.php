<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use ILIAS\Filesystem\Stream\Streams;
use SchoolAdministration\Check\Rule\IncompleteRowRule;
use SchoolAdministration\Check\Severity;
use SchoolAdministration\Import\CorrectedFileWriter;
use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\CheckRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\HeaderCheck;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlaceholderMapping;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlaceholderMapRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlausibilityService;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\Source;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\StoredFinding;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\EntryTemplates;
use SchoolAdministration\Letters\TemplateMerger;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Plausibility check of one data source (sub page of "Data sources"):
 * - list of the open findings (UI Data Table with filter), handled ones
 *   in a closed section below, each can be undone,
 * - review mode "Check problems", one finding at a time like the spell
 *   check of a word processor: the whole record as a form, the field with
 *   the finding highlighted; every field can be corrected. Corrections are
 *   stored as overrides; the file is never changed silently,
 * - "Save as new version in ILIAS" (ILIAS files, write permission) writes
 *   the corrections into the file as a new version of the file object, the
 *   way core does it (ilObjFile::appendStream, see "Upload new version");
 *   otherwise the corrected file can be downloaded.
 */
final class ReviewGui
{
    /** Id of the correction form ("form_<id>" in the page). */
    private const REVIEW_FORM = 'xsa_chk_record';

    public const COMMANDS = [
        'findings', 'review', 'reviewSave', 'record', 'recordSave', 'recordSaveNext', 'saveList', 'confirmApplyAll', 'applyAll', 'reviewPrev', 'reviewNext', 'unignoreColumn', 'unignoreRow', 'autoFixes', 'undoFinding',
        'confirmSaveVersion', 'saveVersion', 'downloadCorrected',
    ];
    public const PARAM_SOURCE = 'xsa_src_id';
    private const PARAM_FINDING = 'xsa_fid';
    private const NS = 'xsa_chk';
    private const POST_CELL = 'xsa_cell_';
    private const PARAM_COLUMN = 'xsa_col';
    /** Id of the problem table; its last order is used by the record view. */
    private const TABLE_ID = 'xsa_tcd_findings';
    private const PARAM_LINE = 'xsa_line';
    private const PARAM_HINTS = 'xsa_hints';
    /** Session key: also show hints (warnings), off by default. */
    private const SESSION_HINTS = 'xsa_chk_hints';

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private \ilCtrlInterface $ctrl;
    private SourceRepository $repo;
    private CheckRepository $checks;
    private Source $source;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->ctrl = $DIC->ctrl();
        $this->repo = new SourceRepository($DIC->database());
        $this->checks = new CheckRepository($DIC->database());
    }

    public function execute(string $command): string
    {
        $this->source = $this->requireSource();
        $this->ctrl->setParameter($this->gui, self::PARAM_SOURCE, $this->source->id);
        $query = $this->dic->http()->wrapper()->query();
        if ($query->has(self::PARAM_HINTS)) {
            \ilSession::set(self::SESSION_HINTS, $query->retrieve(self::PARAM_HINTS, $this->dic->refinery()->kindlyTo()->int()) === 1);
        }
        // sources checked with older rules are checked again
        (new PlausibilityService($this->dic->database(), $this->dic->resourceStorage()))->ensureChecked($this->gui->getEntry()->id);
        return match ($command) {
            // "review" (old links, "Resolve issues") opens the record view too
            'review', 'record' => $this->recordView($this->currentFinding()),
            'reviewSave', 'recordSave' => $this->saveRecord(false),
            'recordSaveNext' => $this->saveRecord(true),
            'saveList' => $this->saveList(),
            'confirmApplyAll' => $this->confirmApplyAll(),
            'applyAll' => $this->applyAll(),
            'unignoreColumn' => $this->unignoreColumn(),
            'unignoreRow' => $this->unignoreRow(),
            'undoFinding' => $this->undoFinding(),
            'autoFixes' => $this->autoFixes(),
            // old buttons of the dialog
            'reviewPrev', 'reviewNext' => $this->redirect('findings'),
            'confirmSaveVersion' => $this->confirmSaveVersion(),
            'saveVersion' => $this->saveVersion(),
            'downloadCorrected' => $this->download(),
            default => $this->findings(),
        };
    }

    /** Status of a source for the data source table (HTML, colored like the severity). */
    public static function statusHtml(\ilPlugin $plugin, array $status): string
    {
        $parts = [];
        if ($status['checked_at'] === 0) {
            return '<span class="text-muted">' . htmlspecialchars($plugin->txt('chk_unchecked')) . '</span>';
        }
        if ($status['errors'] > 0) {
            $parts[] = '<span class="text-danger"><strong>' . htmlspecialchars(sprintf($plugin->txt('chk_n_errors'), $status['errors'])) . '</strong></span>';
        }
        if ($parts === []) {
            $parts[] = '<span class="text-success"><strong>' . htmlspecialchars($plugin->txt('chk_ok')) . '</strong></span>';
        }
        if ($status['warnings'] > 0) {
            // hints never block printing
            $parts[] = '<span class="text-muted">' . htmlspecialchars(sprintf($plugin->txt('chk_n_warnings'), $status['warnings'])) . '</span>';
        }
        return implode(', ', $parts);
    }

    // ---------------------------------------------------------------------
    // List of findings
    // ---------------------------------------------------------------------

    /**
     * The list is one form: one block per record (name · class, company),
     * per field with a problem the sentences, the state in words, the
     * value to edit, "take the suggestion" and "ignore this field" (only
     * this field of this record). One "Save" at the end saves everything;
     * the order (file order) does not change. Row numbers only in "Details".
     */
    private function findings(): string
    {
        $findings = $this->shownFindings();
        $this->toolbar($findings, true);
        $status = $this->checks->getStatus($this->source->id);
        $open = array_values(array_filter($findings, static fn(StoredFinding $f) => $f->isOpen()));
        $html = Intro::compose(
            $this->plugin,
            '<p>' . $this->e($this->txt('chk_list_info')) . '</p>',
            '<p>' . $this->e(sprintf($this->txt('chk_list_info_more'), $this->source->title)) . '</p>',
            'chk_list'
        );
        $html .= $this->renderIgnoredColumns() . $this->renderIgnoredRows();
        if ($status['checked_at'] === 0) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('chk_not_checked'))) . $this->end();
        }
        if ($findings === []) {
            return $html . $this->render($this->ui->messageBox()->success($this->txt('chk_no_findings'))) . $this->end();
        }

        // one counter line and the bulk action
        [$openRecords, $decidedRecords] = self::recordCounts($findings);
        $html .= '<p><strong>' . $this->e(sprintf($this->txt('chk_records_count'), $openRecords, $decidedRecords)) . '</strong></p>';
        $suggestions = count(self::applicable($open));
        if ($suggestions > 0) {
            $html .= '<p>' . $this->render($this->ui->button()->standard(
                sprintf($this->txt('chk_apply_all'), $suggestions),
                $this->ctrl->getLinkTarget($this->gui, 'confirmApplyAll')
            )) . '</p>';
        }

        // filter: severity, state, field
        $labels = $this->fieldLabels();
        $columns = [];
        foreach ($findings as $f) {
            $columns[$f->column] = $this->fieldLabel($f->column, $labels);
        }
        asort($columns, SORT_NATURAL | SORT_FLAG_CASE);
        $field = $this->ui->input()->field();
        $filter = $this->dic->uiService()->filter()->standard(
            'xsa_chk_filter',
            $this->ctrl->getLinkTarget($this->gui, 'findings'),
            [
                'severity' => $field->select($this->txt('chk_col_severity'), [
                    Severity::ERROR->value => $this->txt('chk_badge_error'),
                    Severity::WARNING->value => $this->txt('chk_badge_warning'),
                ]),
                'state' => $field->select($this->txt('chk_col_state'), [
                    self::FILTER_ALL => $this->txt('chk_filter_all'),
                    self::FILTER_OPEN => $this->txt('chk_filter_open'),
                    self::FILTER_DECIDED => $this->txt('chk_filter_decided'),
                ])->withValue(self::FILTER_ALL),
                'column' => $field->select($this->txt('chk_col_field'), $columns),
            ],
            [true, true, true],
            true,
            true
        );
        $data = $this->dic->uiService()->filter()->getData($filter) ?? [];
        $shown = array_values(array_filter($findings, static fn(StoredFinding $f) => !(
            ($data['severity'] ?? '') !== '' && $data['severity'] !== null && $f->severity->value !== $data['severity']
            || ($data['column'] ?? '') !== '' && $data['column'] !== null && $f->column !== $data['column']
        )));
        $groups = self::filterRecords(self::byRecord($shown), (string) ($data['state'] ?? self::FILTER_ALL));
        // the record view ("Details") steps through the records in this order
        ListTable::rememberOrder(self::TABLE_ID, array_map(static fn(StoredFinding $f) => (string) $f->id, array_merge(...array_values($groups ?: [[]]))));

        $page = $this->page();
        $pages = max(1, (int) ceil(count($groups) / self::PAGE_SIZE));
        $page = min($page, $pages - 1);
        $pagination = $this->ui->viewControl()->pagination()
            ->withTargetURL($this->ctrl->getLinkTarget($this->gui, 'findings'), self::PARAM_PAGE)
            ->withTotalEntries(count($groups))
            ->withPageSize(self::PAGE_SIZE)
            ->withCurrentPage($page);
        $html .= $this->render($filter);
        if ($groups === []) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('chk_filter_none'))) . $this->end();
        }
        $people = $this->people();
        $cells = $this->cells();
        $global = $this->ignoredForAll();
        $blocks = '';
        $this->ctrl->setParameter($this->gui, self::PARAM_PAGE, $page > 0 ? $page : null);
        foreach (array_slice($groups, $page * self::PAGE_SIZE, self::PAGE_SIZE, true) as $line => $group) {
            $blocks .= $this->recordBlock($line, $group, $people[$line] ?? null, $labels, $cells[$line] ?? null, $global);
        }
        $action = $this->ctrl->getFormAction($this->gui, 'saveList');
        $this->ctrl->setParameter($this->gui, self::PARAM_PAGE, null);
        $nav = $pages > 1 ? '<p>' . $this->render($pagination) . '</p>' : '';
        $save = '<p><button type="submit" class="btn btn-default" name="cmd[saveList]">' . $this->e($this->txt('chk_list_save')) . '</button> '
            . '<span class="help-block" style="display:inline">' . $this->e($this->txt($pages > 1 ? 'chk_list_save_info_pages' : 'chk_list_save_info')) . '</span></p>';
        return $html . $nav
            . '<form method="post" action="' . $this->e($action) . '">' . $blocks . $save . '</form>'
            . $nav . $this->end();
    }

    private const PAGE_SIZE = 20;
    private const PARAM_PAGE = 'xsa_page';
    private const FILTER_ALL = 'all';
    private const FILTER_OPEN = 'open';
    private const FILTER_DECIDED = 'decided';
    /** Inputs of the list: value / take the suggestion / ignore, as [line][column index]. */
    private const POST_LIST_VALUE = 'xsa_lv';
    private const POST_LIST_SUGGESTION = 'xsa_ls';
    private const POST_LIST_IGNORE = 'xsa_li';
    /** Same in "Details": per column index. */
    private const POST_SUGGESTION = 'xsa_sugg_';
    private const POST_IGNORE = 'xsa_ign_';

    private function page(): int
    {
        $query = $this->dic->http()->wrapper()->query();
        return $query->has(self::PARAM_PAGE) ? max(0, $query->retrieve(self::PARAM_PAGE, $this->dic->refinery()->kindlyTo()->int())) : 0;
    }

    /**
     * Records with at least one open problem, and records whose problems
     * are all decided.
     *
     * @param list<StoredFinding> $findings
     * @return array{0: int, 1: int}
     */
    public static function recordCounts(array $findings): array
    {
        $open = 0;
        $decided = 0;
        foreach (self::byRecord($findings) as $group) {
            self::isDone($group) ? $decided++ : $open++;
        }
        return [$open, $decided];
    }

    /** @param list<StoredFinding> $group */
    public static function isDone(array $group): bool
    {
        return array_filter($group, static fn(StoredFinding $f) => $f->isOpen()) === [];
    }

    /**
     * Filter "Open" (records with an open problem), "Decided" (all
     * decided) or "All".
     *
     * @param array<int, list<StoredFinding>> $groups
     * @return array<int, list<StoredFinding>>
     */
    public static function filterRecords(array $groups, string $state): array
    {
        return match ($state) {
            self::FILTER_OPEN => array_filter($groups, static fn(array $g) => !self::isDone($g)),
            self::FILTER_DECIDED => array_filter($groups, static fn(array $g) => self::isDone($g)),
            default => $groups,
        };
    }

    /**
     * Findings per record (line), in file order: nothing moves when a
     * problem is decided. Inside a record errors first.
     *
     * @param list<StoredFinding> $findings
     * @return array<int, list<StoredFinding>>
     */
    public static function byRecord(array $findings): array
    {
        $groups = [];
        foreach ($findings as $f) {
            $groups[$f->line][] = $f;
        }
        ksort($groups);
        foreach ($groups as &$group) {
            usort($group, static fn(StoredFinding $a, StoredFinding $b) => [$a->severity !== Severity::ERROR, $a->id] <=> [$b->severity !== Severity::ERROR, $b->id]);
        }
        unset($group);
        return $groups;
    }

    /**
     * Findings of a record per field (column), in the order of the record.
     *
     * @param list<StoredFinding> $group
     * @return array<string, list<StoredFinding>>
     */
    public static function byField(array $group): array
    {
        $fields = [];
        foreach ($group as $f) {
            $fields[$f->column][] = $f;
        }
        return $fields;
    }

    /**
     * Open findings whose suggestion can be applied (not "incomplete row").
     *
     * @param list<StoredFinding> $findings
     * @return list<StoredFinding>
     */
    public static function applicable(array $findings): array
    {
        return array_values(array_filter(
            $findings,
            static fn(StoredFinding $f) => $f->isOpen() && $f->suggestion !== null && $f->rule !== IncompleteRowRule::ID
        ));
    }

    /**
     * One record: "Anna Korn · E1 – done", the company, and per field with
     * a problem its block.
     *
     * @param list<StoredFinding> $group
     * @param array{name: string, class: string, company: string}|null $person
     * @param array<string, string> $labels
     * @param array{0: list<string>, 1: list<string>}|null $cells values as in the file and with corrections
     * @param callable(StoredFinding): bool $global
     */
    private function recordBlock(int $line, array $group, ?array $person, array $labels, ?array $cells, callable $global): string
    {
        // the panel title is not escaped by the core renderer
        $title = $this->e($this->recordTitle($person) . ' – ' . $this->txt(self::isDone($group) ? 'chk_record_done' : 'chk_record_open'));
        $body = $person !== null && $person['company'] !== '' ? '<p class="text-muted">' . $this->e($person['company']) . '</p>' : '';
        foreach (self::byField($group) as $column => $findings) {
            $index = array_search($column, $this->source->header, true);
            $body .= $this->fieldBlock(
                $line,
                $index === false ? null : $index,
                $findings,
                $labels,
                $index === false || $cells === null ? '' : (string) ($cells[1][$index] ?? ''),
                $global
            );
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_FINDING, $group[0]->id);
        $details = $this->ui->button()->shy($this->txt('chk_menu_details'), $this->ctrl->getLinkTarget($this->gui, 'record'));
        $this->ctrl->setParameter($this->gui, self::PARAM_FINDING, null);
        $body .= '<p>' . $this->render($details) . '</p>';
        return $this->render($this->ui->panel()->sub($title, $this->ui->legacy($body)));
    }

    /**
     * A field with problems: label, the sentences ("is missing (must)"),
     * the state in words ("ignored by … on …"), the value to edit,
     * "Take the suggestion: X" and "Ignore this field".
     *
     * @param list<StoredFinding> $findings
     * @param array<string, string> $labels
     * @param callable(StoredFinding): bool $global
     */
    private function fieldBlock(int $line, ?int $index, array $findings, array $labels, string $current, callable $global): string
    {
        $f0 = $findings[0];
        $name = fn(string $post) => $post . '[' . $line . '][' . (int) $index . ']';
        $id = fn(string $post) => $post . '_' . $line . '_' . (int) $index;
        $html = '<div class="form-group">';
        $sentences = [];
        foreach ($findings as $f) {
            $sentences[] = $this->sentence($f, $labels) . ' (' . $this->txt($f->severity === Severity::ERROR ? 'chk_badge_error' : 'chk_badge_warning') . ')';
        }
        $html .= '<p><strong>' . $this->e(implode('. ', $sentences)) . '</strong></p>';
        $html .= '<p class="text-muted">' . $this->e($this->stateText($findings, $global)) . '</p>';
        if (array_filter($findings, $global) !== []) {
            // ignored for all (column, value or record): changed in the list above
            return $html . '</div>';
        }
        $isRow = $f0->rule === IncompleteRowRule::ID;
        if (!$isRow && $index !== null) {
            $html .= '<label class="sr-only" for="' . $id(self::POST_LIST_VALUE) . '">' . $this->e($this->fieldLabel($f0->column, $labels)) . '</label>'
                . '<input type="text" class="form-control" maxlength="4000" id="' . $id(self::POST_LIST_VALUE) . '" name="'
                . $name(self::POST_LIST_VALUE) . '" value="' . $this->e($current) . '">';
            foreach ($findings as $f) {
                if ($f->isOpen() && $f->suggestion !== null) {
                    $html .= '<div class="checkbox"><label><input type="checkbox" value="1" name="' . $name(self::POST_LIST_SUGGESTION) . '"> '
                        . $this->e(sprintf($this->txt('chk_take_suggestion'), $f->suggestion)) . '</label>'
                        . '<span class="help-block">' . $this->e(ltrim($this->suggestionReason($f, false))) . '</span></div>';
                    break;
                }
            }
        }
        $ignored = array_filter($findings, static fn(StoredFinding $f) => $f->state !== StoredFinding::IGNORED) === [];
        $html .= '<div class="checkbox"><label><input type="checkbox" value="1" name="' . $name(self::POST_LIST_IGNORE) . '"'
            . ($ignored ? ' checked' : '') . '> ' . $this->e($this->txt('chk_ignore_field')) . '</label></div>';
        return $html . '</div>';
    }

    /**
     * State of a field in words: "Open", "Corrected by … on …: new value",
     * "Ignored by … on …".
     *
     * @param list<StoredFinding> $findings
     * @param callable(StoredFinding): bool $global
     */
    private function stateText(array $findings, callable $global): string
    {
        foreach ($findings as $f) {
            if ($f->isOpen()) {
                return $this->txt('chk_field_open');
            }
        }
        $f = $findings[0];
        if ($global($f)) {
            return $this->txt('chk_field_ignored_all');
        }
        $who = $f->changedBy > 0 ? \ilObjUser::_lookupFullname($f->changedBy) : '?';
        $when = $f->changedAt > 0 ? \ilDatePresentation::formatDate(new \ilDateTime($f->changedAt, IL_CAL_UNIX)) : '?';
        return $f->state === StoredFinding::FIXED
            ? sprintf($this->txt('chk_decided_fixed_value'), $who, $when, $this->visible((string) $f->corrected))
            : sprintf($this->txt('chk_decided_ignored'), $who, $when);
    }

    /**
     * Is a finding ignored for more than its field (a whole column, a value
     * everywhere, a whole record)? Those are changed in the lists above.
     *
     * @return callable(StoredFinding): bool
     */
    private function ignoredForAll(): callable
    {
        $entryId = $this->gui->getEntry()->id;
        $rows = $this->checks->getIgnoredRows($entryId)[$this->source->id] ?? [];
        $columns = array_map([HeaderCheck::class, 'key'], $this->checks->getIgnoredColumns($entryId));
        $values = $this->checks->getIgnored($entryId);
        return static fn(StoredFinding $f) => $f->state === StoredFinding::IGNORED && (
            in_array($f->line, $rows, true)
            || in_array(HeaderCheck::key($f->column), $columns, true)
            || isset($values[CheckRepository::ignoreKey($f->rule, $f->original)])
        );
    }

    /**
     * Values of every record of this file: as in the file and with corrections.
     *
     * @return array<int, array{0: list<string>, 1: list<string>}>
     */
    private function cells(): array
    {
        $raw = $this->repo->getTable($this->source, null, true);
        $current = $this->repo->getTable($this->source, null, false, true);
        $cells = [];
        foreach ($raw->rows as $i => $row) {
            $cells[$raw->lineOf($i)] = [array_map('strval', $row), array_map('strval', $current->rows[$i] ?? [])];
        }
        return $cells;
    }

    /**
     * Saves one field of a record: "ignore" (only this field; the value
     * stays as in the file), else the value or the suggestion. The
     * findings of the field get their state; who and when are stored with
     * it. Only real changes are written.
     *
     * @param list<StoredFinding> $findings findings of this field
     * @return bool something changed
     */
    private function saveField(int $line, string $column, string $raw, string $current, ?string $value, bool $suggestion, bool $ignore, array $findings, callable $global): bool
    {
        $own = array_values(array_filter($findings, static fn(StoredFinding $f) => !$global($f)));
        if ($own === []) {
            return false;
        }
        $user = $this->dic->user()->getId();
        $changed = false;
        if ($ignore) {
            if ($current !== $raw && $value !== null) {
                $this->checks->removeOverride($this->source->id, $line, $column);
                $changed = true;
            }
            foreach ($own as $f) {
                if ($f->state !== StoredFinding::IGNORED) {
                    $this->checks->setState($f->id, StoredFinding::IGNORED, null, $user);
                    $changed = true;
                }
            }
            return $changed;
        }
        if ($suggestion) {
            foreach ($own as $f) {
                if ($f->suggestion !== null) {
                    $value = $f->suggestion;
                    break;
                }
            }
        }
        $new = $current;
        if ($value !== null && $value !== $current) {
            if ($value === $raw) {
                $this->checks->removeOverride($this->source->id, $line, $column);
            } else {
                $this->checks->setOverride($this->source->id, $line, $column, $raw, $value, $user);
            }
            $new = $value;
            $changed = true;
        }
        foreach ($own as $f) {
            $fixed = $new !== $raw && $f->original === $raw;
            if ($fixed && ($f->state !== StoredFinding::FIXED || $f->corrected !== $new)) {
                $this->checks->setState($f->id, StoredFinding::FIXED, $new, $user);
                $changed = true;
            } elseif (!$fixed && !$f->isOpen()) {
                $this->checks->setState($f->id, StoredFinding::OPEN, null, $user);
                $changed = true;
            }
        }
        return $changed;
    }

    /** "Save" of the list: every field of the page at once; back to the same page. */
    private function saveList(): string
    {
        $body = (array) ($this->dic->http()->request()->getParsedBody() ?? []);
        $values = (array) ($body[self::POST_LIST_VALUE] ?? []);
        $suggestions = (array) ($body[self::POST_LIST_SUGGESTION] ?? []);
        $ignores = (array) ($body[self::POST_LIST_IGNORE] ?? []);
        $lines = array_unique(array_merge(array_keys($values), array_keys($ignores), array_keys($suggestions)));
        $cells = $this->cells();
        $global = $this->ignoredForAll();
        $count = 0;
        $byLine = self::byRecord($this->checks->getFindings($this->source->id));
        foreach ($lines as $line) {
            $line = (int) $line;
            if (!isset($byLine[$line], $cells[$line])) {
                continue;
            }
            foreach (self::byField($byLine[$line]) as $column => $findings) {
                $index = array_search($column, $this->source->header, true);
                $key = $index === false ? 0 : $index;
                // a field shown on the page has a value input or at least the ignore checkbox
                $shown = isset($values[$line][$key]) || ($index === false || $findings[0]->rule === IncompleteRowRule::ID);
                if (!$shown) {
                    continue;
                }
                $value = $index !== false && isset($values[$line][$key]) ? (string) $values[$line][$key] : null;
                $count += (int) $this->saveField(
                    $line,
                    $column,
                    $index === false ? '' : (string) ($cells[$line][0][$index] ?? ''),
                    $index === false ? '' : (string) ($cells[$line][1][$index] ?? ''),
                    $value,
                    !empty($suggestions[$line][$key]),
                    !empty($ignores[$line][$key]),
                    $findings,
                    $global
                );
            }
        }
        if ($count > 0) {
            // corrected or ignored values change the letters: accounts must be renewed before printing
            \SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess::markOutdatedQuietly($this->gui->getEntry());
        }
        $this->message('success', $count === 0 ? $this->txt('chk_list_nothing') : sprintf($this->txt('chk_list_saved'), $count), true);
        $page = $this->page();
        $this->ctrl->setParameter($this->gui, self::PARAM_PAGE, $page > 0 ? $page : null);
        $this->redirect('findings');
    }

    /** @param array{name: string, class: string, company: string}|null $person */
    private function recordTitle(?array $person): string
    {
        if ($person === null) {
            return $this->txt('chk_record_unnamed');
        }
        $parts = array_filter([$person['name'], $person['class']], static fn(string $p) => $p !== '');
        if ($parts !== []) {
            return implode(' · ', $parts);
        }
        return $person['company'] !== '' ? $person['company'] : $this->txt('chk_record_unnamed');
    }

    private function trimmed(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * "Contact person is missing", "E-mail looks wrong: „x“" – with the
     * field name of the letter, never the rule id; no row number.
     *
     * @param array<string, string> $labels
     */
    private function sentence(StoredFinding $f, array $labels): string
    {
        $key = 'chk_sent_' . $f->rule;
        $text = $this->txt($key);
        if (str_starts_with($text, '-') && str_ends_with($text, '-')) {
            $text = $this->txt('chk_sent_other');
        }
        return sprintf($text, $this->fieldLabel($f->column, $labels), $this->visible($f->original));
    }

    /** @return array<string, string> column key => field name of the letter (first one, without brackets) */
    private function fieldLabels(): array
    {
        return array_map(static fn(string $names) => trim(explode(', ', $names)[0], '[]'), $this->mappedFields());
    }

    /** @param array<string, string> $labels */
    private function fieldLabel(string $column, array $labels): string
    {
        return $labels[HeaderCheck::key($column)] ?? $column;
    }

    /**
     * Name, class and company per line of this file (values as in the file
     * with corrections), from the field mapping; nothing else.
     *
     * @return array<int, array{name: string, class: string, company: string}>
     */
    private function people(): array
    {
        $roles = $this->repo->ensureMapping($this->gui->getEntry()->id) ?? [];
        $index = [];
        foreach ($this->source->header as $i => $column) {
            $role = $roles[HeaderCheck::key($column)] ?? null;
            if ($role !== null) {
                $index[$role->value] ??= $i;
            }
        }
        $table = $this->repo->getTable($this->source, null, false, true);
        $value = static fn(array $row, F $role) => isset($index[$role->value]) ? trim((string) ($row[$index[$role->value]] ?? '')) : '';
        $people = [];
        foreach ($table->rows as $i => $row) {
            $people[$table->lineOf($i)] = [
                'name' => trim($value($row, F::TRAINEE_FIRST_NAME) . ' ' . $value($row, F::TRAINEE_LAST_NAME)),
                'class' => $value($row, F::TRAINEE_CLASS),
                'company' => $value($row, F::COMPANY),
            ];
        }
        return $people;
    }

    /**
     * End of every page of the check: "Go to 3. Access ›" (primary) and
     * "Back to the files" (secondary).
     */
    private function end(): string
    {
        $this->ctrl->setParameter($this->gui, self::PARAM_SOURCE, null);
        $back = $this->ui->button()->standard($this->txt('chk_back_sources'), $this->ctrl->getLinkTarget($this->gui, 'sources'));
        $html = (new StepStatus($this->gui, $this->plugin))->next(2, $back);
        $this->ctrl->setParameter($this->gui, self::PARAM_SOURCE, $this->source->id);
        return $html;
    }

    /** Confirmation (core) of "Apply all suggestions". */
    private function confirmApplyAll(): string
    {
        $count = count(self::applicable($this->shownFindings()));
        if ($count === 0) {
            $this->redirect('findings');
        }
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'applyAll'));
        $confirm->setHeaderText($this->e(sprintf($this->txt('chk_apply_all_confirm'), $count)));
        $confirm->setConfirm(sprintf($this->txt('chk_apply_all'), $count), 'applyAll');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'findings');
        return $confirm->getHTML();
    }

    private function applyAll(): string
    {
        $lines = [];
        foreach (self::applicable($this->shownFindings()) as $f) {
            $this->correct($f, (string) $f->suggestion);
            $lines[] = $f->line;
        }
        $this->refreshLines(array_values(array_unique($lines)));
        $this->redirect('findings');
    }

    /** A correction of the cell of a finding (the file value stays the reference). */
    private function correct(StoredFinding $f, string $value): void
    {
        $this->checks->setOverride($this->source->id, $f->line, $f->column, $f->original, $value, $this->dic->user()->getId());
    }

    /**
     * Findings of these records: corrected if their cell has a correction
     * of the same file value, open again if the correction is gone.
     *
     * @param list<int> $lines
     */
    private function refreshLines(array $lines): void
    {
        $user = $this->dic->user()->getId();
        $overrides = $this->checks->getOverrides($this->source->id);
        foreach ($this->checks->getFindings($this->source->id) as $f) {
            if (!in_array($f->line, $lines, true) || $f->state === StoredFinding::IGNORED) {
                continue;
            }
            $o = $overrides[$f->line][$f->column] ?? null;
            if ($o !== null && $o['original'] === $f->original) {
                $this->checks->setState($f->id, StoredFinding::FIXED, $o['corrected'], $user);
            } elseif ($f->state === StoredFinding::FIXED) {
                $this->checks->setState($f->id, StoredFinding::OPEN, null, $user);
            }
        }
    }

    /**
     * "Undo": the entry is open again. A correction is discarded; "always
     * ignore this value" is lifted for all entries with that value. Entries
     * of an ignored row or column are undone in their list above.
     */
    private function undoFinding(): string
    {
        $finding = $this->requireFinding();
        $entryId = $this->gui->getEntry()->id;
        $user = $this->dic->user()->getId();
        if ($finding->state === StoredFinding::IGNORED) {
            $rows = $this->checks->getIgnoredRows($entryId)[$this->source->id] ?? [];
            $columns = array_map([HeaderCheck::class, 'key'], $this->checks->getIgnoredColumns($entryId));
            if (in_array($finding->line, $rows, true) || in_array(HeaderCheck::key($finding->column), $columns, true)) {
                $this->message('info', $this->txt('chk_undo_in_list'), true);
                $this->redirect('findings');
            }
            if (isset($this->checks->getIgnored($entryId)[CheckRepository::ignoreKey($finding->rule, $finding->original)])) {
                $this->checks->unignoreAlways($entryId, $finding->rule, $finding->original);
                foreach ($this->repo->getByEntry($entryId) as $source) {
                    foreach ($this->checks->getFindings($source->id) as $f) {
                        if ($f->state === StoredFinding::IGNORED && $f->rule === $finding->rule && $f->original === $finding->original) {
                            $this->checks->setState($f->id, StoredFinding::OPEN, null, $user);
                        }
                    }
                }
            }
        } elseif ($finding->state === StoredFinding::FIXED) {
            $this->checks->removeOverride($this->source->id, $finding->line, $finding->column);
        }
        $this->checks->setState($finding->id, StoredFinding::OPEN, null, $user);
        (new PlausibilityService($this->dic->database(), $this->dic->resourceStorage()))->check($entryId, [$this->source->id]);
        $this->ctrl->setParameter($this->gui, self::PARAM_FINDING, null);
        $this->redirect('findings');
    }

    /** Columns that are not checked in this entry, each with "check again". */
    private function renderIgnoredColumns(): string
    {
        $columns = $this->checks->getIgnoredColumns($this->gui->getEntry()->id);
        if ($columns === []) {
            return '';
        }
        $items = [];
        foreach ($columns as $column) {
            $this->ctrl->setParameter($this->gui, self::PARAM_COLUMN, $column);
            $items[] = $this->e($column) . ' – ' . $this->render($this->ui->link()->standard(
                $this->txt('chk_check_again'),
                $this->ctrl->getLinkTarget($this->gui, 'unignoreColumn')
            ));
            $this->ctrl->setParameter($this->gui, self::PARAM_COLUMN, null);
        }
        return $this->render($this->ui->panel()->standard($this->txt('chk_ignored_columns'), [
            $this->ui->legacy('<p>' . $this->e($this->txt('chk_ignored_columns_info')) . '</p>'),
            $this->ui->listing()->unordered($items),
        ]));
    }

    /**
     * List of the automatic corrections (row, column, before -> after), so
     * that they stay transparent; they are part of the corrected file.
     */
    private function autoFixes(): string
    {
        $this->toolbar($this->shownFindings(), false);
        $fixes = $this->checks->getAutoFixes($this->source->id);
        $html = Intro::compose(
            $this->plugin,
            '<p>' . $this->e(sprintf($this->txt('chk_auto_info'), $this->source->title)) . '</p>',
            '<p>' . $this->e($this->txt('chk_auto_info_more')) . '</p>',
            'chk_auto'
        );
        if ($fixes === []) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('chk_auto_none')));
        }
        $records = [];
        foreach ($fixes as $i => $fix) {
            $records[] = [
                'id' => (string) $i,
                'data' => [
                    'line' => $fix['line'],
                    'column' => ListTable::text($fix['column']),
                    'before' => ListTable::text($this->visible($fix['before'])),
                    'after' => ListTable::text($this->visible($fix['after'])),
                ],
                'sort' => ['line' => $fix['line'], 'column' => $fix['column'], 'before' => $fix['before'], 'after' => $fix['after']],
            ];
        }
        $column = $this->ui->table()->column();
        return $html . (new ListTable('xsa_tcd_autofix', $this->txt('chk_auto_title'), [
            'line' => $column->number($this->txt('chk_col_line')),
            'column' => $column->text($this->txt('chk_col_column')),
            'before' => $column->text($this->txt('chk_auto_before')),
            'after' => $column->text($this->txt('chk_auto_after')),
        ], $records, 100))->render();
    }

    /** Value with invisible characters made visible: ␣ space at the ends or doubled, ⍽ non-breaking space, ⇥ tab, ⏎ line break. */
    private function visible(string $value): string
    {
        if ($value === '') {
            return $this->txt('chk_empty_value');
        }
        $value = strtr($value, ["\r\n" => '⏎', "\n" => '⏎', "\r" => '⏎', "\t" => '⇥', "\u{00A0}" => '⍽']);
        $value = (string) preg_replace_callback('/^ +| +$| {2,}/', static fn(array $m) => str_repeat('␣', strlen($m[0])), $value);
        return '„' . $value . '“';
    }

    /** Rows ignored with "Ignore whole row" (this source), each with "use again". */
    private function renderIgnoredRows(): string
    {
        $lines = $this->checks->getIgnoredRows($this->gui->getEntry()->id)[$this->source->id] ?? [];
        if ($lines === []) {
            return '';
        }
        sort($lines);
        $items = [];
        $people = $this->people();
        foreach ($lines as $line) {
            $this->ctrl->setParameter($this->gui, self::PARAM_LINE, $line);
            $items[] = $this->e($this->recordTitle($people[$line] ?? null)) . ' – ' . $this->render($this->ui->link()->standard(
                $this->txt('chk_use_row_again'),
                $this->ctrl->getLinkTarget($this->gui, 'unignoreRow')
            ));
            $this->ctrl->setParameter($this->gui, self::PARAM_LINE, null);
        }
        return $this->render($this->ui->panel()->standard($this->txt('chk_ignored_rows'), [
            $this->ui->legacy('<p>' . $this->e($this->txt('chk_ignored_rows_info')) . '</p>'),
            $this->ui->listing()->unordered($items),
        ]));
    }

    /** "Use again": the row is used for letters again, its ignored findings are open again. */
    private function unignoreRow(): string
    {
        $query = $this->dic->http()->wrapper()->query();
        $line = $query->has(self::PARAM_LINE) ? $query->retrieve(self::PARAM_LINE, $this->dic->refinery()->kindlyTo()->int()) : 0;
        $entryId = $this->gui->getEntry()->id;
        $this->checks->unignoreRow($entryId, $this->source->id, $line);
        foreach ($this->checks->getFindings($this->source->id) as $f) {
            if ($f->line === $line && $f->state === StoredFinding::IGNORED) {
                $this->checks->setState($f->id, StoredFinding::OPEN, null, $this->dic->user()->getId());
            }
        }
        (new PlausibilityService($this->dic->database(), $this->dic->resourceStorage()))->check($entryId);
        $this->message('success', sprintf($this->txt('chk_row_used_again'), $this->recordTitle($this->people()[$line] ?? null)), true);
        $this->redirect('findings');
    }

    /** Updates which rows are used for letters (after ignoring a row). */
    private function applyRowStates(int $entryId): void
    {
        (new PlausibilityService($this->dic->database(), $this->dic->resourceStorage()))->check($entryId, [$this->source->id]);
    }

    /** "Check again": the column is checked again, its ignored findings are open again. */
    private function unignoreColumn(): string
    {
        $query = $this->dic->http()->wrapper()->query();
        $column = $query->has(self::PARAM_COLUMN) ? $query->retrieve(self::PARAM_COLUMN, $this->dic->refinery()->kindlyTo()->string()) : '';
        $entryId = $this->gui->getEntry()->id;
        $this->checks->unignoreColumn($entryId, $column);
        $key = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $column)));
        foreach ($this->repo->getByEntry($entryId) as $source) {
            foreach ($this->checks->getFindings($source->id) as $f) {
                if ($f->state === StoredFinding::IGNORED && mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $f->column))) === $key) {
                    $this->checks->setState($f->id, StoredFinding::OPEN, null, $this->dic->user()->getId());
                }
            }
        }
        // value ignores ("always ignore") apply again
        (new PlausibilityService($this->dic->database(), $this->dic->resourceStorage()))->check($entryId);
        $this->message('success', sprintf($this->txt('chk_column_checked_again'), $column), true);
        $this->redirect('findings');
    }

    private function showHints(): bool
    {
        return \ilSession::get(self::SESSION_HINTS) === true;
    }

    /**
     * Findings shown: errors only (they break a letter), with "Also show
     * hints" the hints too (they never block printing).
     *
     * @return list<StoredFinding>
     */
    private function shownFindings(): array
    {
        $findings = $this->checks->getFindings($this->source->id);
        return $this->showHints() ? $findings : array_values(array_filter($findings, static fn(StoredFinding $f) => $f->severity === Severity::ERROR));
    }

    /** @param list<StoredFinding> $findings */
    private function toolbar(array $findings, bool $onList, bool $dialog = false): void
    {
        $toolbar = $this->dic->toolbar();
        $command = $onList ? 'findings' : 'review';
        $this->ctrl->setParameter($this->gui, self::PARAM_HINTS, 0);
        $errorsOnly = $this->ctrl->getLinkTarget($this->gui, $command);
        $this->ctrl->setParameter($this->gui, self::PARAM_HINTS, 1);
        $withHints = $this->ctrl->getLinkTarget($this->gui, $command);
        $this->ctrl->setParameter($this->gui, self::PARAM_HINTS, null);
        $toolbar->addComponent($this->ui->viewControl()->mode([
            $this->txt('chk_errors_only') => $errorsOnly,
            $this->txt('chk_with_hints') => $withHints,
        ], $this->txt('chk_hints_mode'))->withActive($this->txt($this->showHints() ? 'chk_with_hints' : 'chk_errors_only')));
        $toolbar->addSeparator();
        // "Back to the files" is at the end of the page, next to "Go to 3. Access ›"
        if ($onList) {
            if (array_filter($findings, static fn(StoredFinding $f) => $f->isOpen()) !== []) {
                $toolbar->addComponent($this->ui->button()->primary($this->txt('chk_review'), $this->ctrl->getLinkTarget($this->gui, 'record')));
            }
        } elseif (!$dialog) {
            // the correction dialog has "Cancel" below the form instead
            $toolbar->addComponent($this->ui->button()->standard($this->txt('chk_to_list'), $this->ctrl->getLinkTarget($this->gui, 'findings')));
        }
        if ($this->checks->countOverrides($this->source->id) > 0) {
            if ($this->canWriteFile()) {
                $toolbar->addComponent($this->ui->button()->standard($this->txt('chk_save_version'), $this->ctrl->getLinkTarget($this->gui, 'confirmSaveVersion')));
            }
            $toolbar->addComponent($this->ui->button()->standard($this->txt('chk_download'), $this->ctrl->getLinkTarget($this->gui, 'downloadCorrected')));
        }
    }

    // ---------------------------------------------------------------------
    // Review mode
    // ---------------------------------------------------------------------

    /**
     * Record view of one row of the file: "Row 33 · 3 of 10" (position in
     * the list of problems as last shown, filtered and sorted), navigation
     * (previous, back to the list, next), the fields with a problem first
     * (marked with rule and severity, input and actions), then all other
     * columns "column: value" with the mapped letter field. Saving stays
     * here; "Save and next ›" is the one primary button.
     */
    private function recordView(?StoredFinding $finding): string
    {
        if ($finding === null) {
            $this->message('info', $this->txt('chk_no_findings'), true);
            $this->redirect('findings');
        }
        $findings = $this->shownFindings();
        $this->toolbar($findings, false, true);
        $nav = self::navigation($this->listOrder($findings), $finding->line);
        $title = $nav['position'] > 0
            ? sprintf($this->txt('chk_rec_title'), $finding->line, $nav['position'], $nav['count'])
            : sprintf($this->txt('chk_rec_title_line'), $finding->line);
        return '<h2>' . $this->e($title) . '</h2>'
            . Intro::html($this->plugin, 'chk_rec_info')
            . $this->render($this->sectionControl($nav['prev'], $nav['next']))
            . $this->recordViewForm($finding, $findings)->getHTML()
            . $this->saveNextButton();
    }

    /**
     * Position of a row in the list and the first finding of the row
     * before and after it. The list is of findings; a row with several
     * findings counts once, where it first appears.
     *
     * @param list<StoredFinding> $order findings as listed
     * @return array{position: int, count: int, prev: ?int, next: ?int} position 0 = not in the list
     */
    public static function navigation(array $order, int $line): array
    {
        $first = [];
        foreach ($order as $f) {
            $first[$f->line] ??= $f->id;
        }
        $lines = array_keys($first);
        $index = array_search($line, $lines, true);
        if ($index === false) {
            return ['position' => 0, 'count' => count($lines), 'prev' => null, 'next' => isset($lines[0]) ? $first[$lines[0]] : null];
        }
        return [
            'position' => $index + 1,
            'count' => count($lines),
            'prev' => $index > 0 ? $first[$lines[$index - 1]] : null,
            'next' => isset($lines[$index + 1]) ? $first[$lines[$index + 1]] : null,
        ];
    }

    /**
     * Findings in the order the list showed them last (filter and sort of
     * the table, remembered by ListTable); without a list yet the open
     * ones by row.
     *
     * @param list<StoredFinding> $findings shown findings
     * @return list<StoredFinding>
     */
    private function listOrder(array $findings): array
    {
        $byId = [];
        foreach ($findings as $f) {
            $byId[(string) $f->id] = $f;
        }
        $order = array_values(array_filter(array_map(
            static fn(string $id) => $byId[$id] ?? null,
            ListTable::lastOrder(self::TABLE_ID)
        )));
        if ($order !== []) {
            return $order;
        }
        $open = array_values(array_filter($findings, static fn(StoredFinding $f) => $f->isOpen()));
        usort($open, static fn(StoredFinding $a, StoredFinding $b) => [$a->line, $a->id] <=> [$b->line, $b->id]);
        return $open;
    }

    /** "‹ Previous" | "Back to the list" | "Next ›" (core ViewControl Section). */
    private function sectionControl(?int $prev, ?int $next): \ILIAS\UI\Component\ViewControl\Section
    {
        $button = function (string $label, ?int $id): \ILIAS\UI\Component\Button\Standard {
            if ($id === null) {
                return $this->ui->button()->standard($this->txt($label), '#')->withUnavailableAction();
            }
            $this->ctrl->setParameter($this->gui, self::PARAM_FINDING, $id);
            $link = $this->ctrl->getLinkTarget($this->gui, 'record');
            $this->ctrl->setParameter($this->gui, self::PARAM_FINDING, null);
            return $this->ui->button()->standard($this->txt($label), $link);
        };
        $this->ctrl->setParameter($this->gui, self::PARAM_FINDING, null);
        return $this->ui->viewControl()->section(
            $button('chk_rec_prev', $prev),
            $this->ui->button()->standard($this->txt('chk_rec_list'), $this->ctrl->getLinkTarget($this->gui, 'findings')),
            $button('chk_rec_next', $next)
        );
    }

    /** "Save and next ›": the one primary button, submits the record form (HTML "form" attribute). */
    private function saveNextButton(): string
    {
        return '<p><button type="submit" class="btn btn-primary" form="form_' . self::REVIEW_FORM
            . '" name="cmd[recordSaveNext]">' . $this->e($this->txt('chk_rec_save_next')) . '</button></p>';
    }

    /**
     * Fields with a problem first (marks, input, actions; "Ignore whole
     * row" below them), then every other column read-only.
     *
     * @param list<StoredFinding> $shown
     */
    private function recordViewForm(StoredFinding $finding, array $shown): \ilPropertyFormGUI
    {
        [$raw, $current] = $this->record($finding->line);
        $overrides = $this->checks->getOverrides($this->source->id)[$finding->line] ?? [];
        $byColumn = [];
        foreach ($shown as $f) {
            if ($f->line === $finding->line) {
                $byColumn[$f->column][] = $f;
            }
        }
        $fields = $this->mappedFields();
        $global = $this->ignoredForAll();
        $this->ctrl->setParameter($this->gui, self::PARAM_FINDING, $finding->id);
        $form = new \ilPropertyFormGUI();
        $form->setId(self::REVIEW_FORM);
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'recordSave'));
        $form->setShowTopButtons(false);

        $section = new \ilFormSectionHeaderGUI();
        $section->setTitle($this->txt('chk_rec_problems'));
        $section->setInfo($this->e($this->source->title));
        $form->addItem($section);
        foreach ($this->source->header as $index => $column) {
            if (!isset($byColumn[$column])) {
                continue;
            }
            $input = $this->cellInput($index, $column, $current);
            $info = [$this->marks($byColumn[$column])];
            $text = [];
            if (isset($fields[HeaderCheck::key($column)])) {
                $text[] = $fields[HeaderCheck::key($column)] . '.';
            }
            foreach ($byColumn[$column] as $f) {
                if ($f->isOpen() && $f->suggestion !== null) {
                    $text[] = ltrim($this->suggestionReason($f, true));
                }
            }
            if (isset($overrides[$column]) && ($raw[$index] ?? '') === $overrides[$column]['original']) {
                $text[] = sprintf($this->txt($overrides[$column]['auto'] ? 'chk_in_file_auto' : 'chk_in_file'), $this->visible($overrides[$column]['original']));
            }
            $input->setInfo(implode(' ', $info) . ' ' . $this->e(implode(' ', $text)));
            $form->addItem($input);
            if (array_filter($byColumn[$column], $global) === []) {
                foreach ($byColumn[$column] as $f) {
                    if ($f->isOpen() && $f->suggestion !== null) {
                        $take = new \ilCheckboxInputGUI(sprintf($this->txt('chk_take_suggestion'), $f->suggestion), self::POST_SUGGESTION . $index);
                        $form->addItem($take);
                        break;
                    }
                }
                $ignore = new \ilCheckboxInputGUI($this->txt('chk_ignore_field'), self::POST_IGNORE . $index);
                $ignore->setChecked(array_filter($byColumn[$column], static fn(StoredFinding $f) => $f->state !== StoredFinding::IGNORED) === []);
                $ignore->setInfo($this->e($this->stateText($byColumn[$column], $global)));
                $form->addItem($ignore);
            }
        }

        $section = new \ilFormSectionHeaderGUI();
        $section->setTitle($this->txt('chk_rec_others'));
        $form->addItem($section);
        foreach ($this->source->header as $index => $column) {
            if (isset($byColumn[$column])) {
                continue;
            }
            $value = (string) ($current[$index] ?? '');
            $item = new \ilNonEditableValueGUI($column, '', true);
            $item->setValue($this->e(trim($value) === '' ? $this->txt('chk_empty_value') : $value));
            if (isset($fields[HeaderCheck::key($column)])) {
                $item->setInfo($this->e($fields[HeaderCheck::key($column)]));
            }
            $form->addItem($item);
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_FINDING, null);
        return $form;
    }

    /**
     * Why an empty field gets its suggestion: the other trainees of the
     * same company that have this value ("because Anna Korn (row 12) of
     * company X has it"). '' for other suggestions.
     */
    private function suggestionReason(StoredFinding $f, bool $withRows): string
    {
        if ($f->rule !== 'empty' || $f->suggestion === null) {
            return '';
        }
        $trainees = $this->repo->getTrainees($this->gui->getEntry()->id);
        $company = '';
        foreach ($trainees as $t) {
            if ($t->sourceLabel === $this->source->title && $t->rowNumber === $f->line) {
                $company = $t->get(F::COMPANY->value);
                break;
            }
        }
        $names = self::sameCompanyNames($trainees, $company, $f->column, $f->suggestion, $this->source->title, $f->line, $withRows ? $this->txt('chk_rec_title_line') : '');
        if ($names === []) {
            return '';
        }
        $shown = array_slice($names, 0, 2);
        $more = count($names) - count($shown);
        return ' ' . sprintf(
            $this->txt($more > 0 ? 'chk_suggestion_reason_more' : 'chk_suggestion_reason'),
            implode(', ', $shown),
            trim($company),
            $more
        );
    }

    /**
     * Other trainees of the same company (spaces and case do not matter)
     * with exactly this value in the column: "Anna Korn (Zeile 12)".
     *
     * @param list<\SchoolAdministration\Recipients\Trainee> $trainees
     * @return list<string>
     */
    public static function sameCompanyNames(array $trainees, string $company, string $column, string $value, string $sourceTitle, int $line, string $rowLabel = 'row %d'): array
    {
        $key = static fn(string $c) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $c)));
        if ($key($company) === '') {
            return [];
        }
        $names = [];
        foreach ($trainees as $t) {
            if (($t->sourceLabel === $sourceTitle && $t->rowNumber === $line)
                || $key($t->get(F::COMPANY->value)) !== $key($company) || trim($t->get($column)) !== $value) {
                continue;
            }
            $name = trim($t->get(F::TRAINEE_FIRST_NAME->value) . ' ' . $t->get(F::TRAINEE_LAST_NAME->value));
            $names[] = ($name !== '' ? $name : '?') . ($rowLabel !== '' ? ' (' . sprintf($rowLabel, $t->rowNumber) . ')' : '');
        }
        return $names;
    }

    /**
     * Marks of the problems of a field (core UI Tag, not clickable): rule
     * and severity, state if handled.
     *
     * @param list<StoredFinding> $findings
     */
    private function marks(array $findings): string
    {
        // plain text, no button look: "Required field is empty (must)"
        $labels = $this->fieldLabels();
        return '<strong>' . $this->e(implode('. ', array_map(
            fn(StoredFinding $f) => $this->sentence($f, $labels) . ' (' . $this->txt($f->severity === Severity::ERROR ? 'chk_badge_error' : 'chk_badge_warning') . ')',
            $findings
        ))) . '</strong>';
    }

    /**
     * Letter fields mapped to the columns of this day: column key => "[Field], …"
     * (and "E-Mail (Versand)"). Empty if the template cannot be read.
     *
     * @return array<string, string>
     */
    private function mappedFields(): array
    {
        $entryId = $this->gui->getEntry()->id;
        $db = $this->dic->database();
        $names = [PlaceholderMapping::EMAIL => $this->txt('map_fixed_email')];
        try {
            $templates = new EntryTemplates($entryId, $db, $this->dic->resourceStorage());
            $template = $templates->getSelected();
            if ($template !== null) {
                foreach ((new TemplateMerger($templates->getContent($template), $template['file_name']))->getPlaceholderInfo() as $f) {
                    $names[$f['key']] = '[' . $f['name'] . ']';
                }
            }
        } catch (\Throwable $e) {
            // without the template only "E-Mail (Versand)" is named
        }
        $fields = [];
        foreach ((new PlaceholderMapRepository($db))->get($entryId)['map'] as $key => $column) {
            if ($column !== '' && isset($names[$key])) {
                $fields[HeaderCheck::key($column)][] = $names[$key];
            }
        }
        return array_map(static fn(array $n) => implode(', ', array_unique($n)), $fields);
    }

    /** @param list<string> $current */
    private function cellInput(int $index, string $column, array $current): \ilTextInputGUI
    {
        $input = new \ilTextInputGUI($column, self::POST_CELL . $index);
        $input->setValue($current[$index] ?? '');
        $input->setMaxLength(4000);
        return $input;
    }

    /**
     * Saves the posted record like the list: per field with a problem the
     * value, "take the suggestion" and "ignore this field" (only this
     * field). Then the record view again, or with "Save and next ›" the next
     * record of the list (the list after the last one).
     */
    private function saveRecord(bool $next): string
    {
        $finding = $this->requireFinding();
        $post = $this->dic->http()->wrapper()->post();
        $toString = $this->dic->refinery()->kindlyTo()->string();
        [$raw, $current] = $this->record($finding->line);
        $global = $this->ignoredForAll();
        $group = self::byRecord($this->checks->getFindings($this->source->id))[$finding->line] ?? [];
        foreach (self::byField($group) as $column => $findings) {
            $index = array_search($column, $this->source->header, true);
            if ($index === false) {
                continue;
            }
            $this->saveField(
                $finding->line,
                $column,
                (string) ($raw[$index] ?? ''),
                (string) ($current[$index] ?? ''),
                $post->has(self::POST_CELL . $index) ? $post->retrieve(self::POST_CELL . $index, $toString) : null,
                $post->has(self::POST_SUGGESTION . $index),
                $post->has(self::POST_IGNORE . $index),
                $findings,
                $global
            );
        }
        \SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess::markOutdatedQuietly($this->gui->getEntry());
        $this->message('success', $this->txt('chk_saved'), true);
        $this->afterSave($finding, $next);
    }

    /** Stays on the record, or the next record of the list, or the list after the last one. */
    private function afterSave(StoredFinding $finding, bool $next): never
    {
        $id = $finding->id;
        if ($next) {
            $id = self::navigation($this->listOrder($this->shownFindings()), $finding->line)['next'];
            if ($id === null) {
                $this->redirect('findings');
            }
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_FINDING, $id);
        $this->redirect('record');
    }

    /** Requested finding, else the first open one, else the first one. */
    private function currentFinding(): ?StoredFinding
    {
        $id = $this->findingId();
        if ($id > 0) {
            return $this->requireFinding();
        }
        $findings = $this->shownFindings();
        foreach ($findings as $f) {
            if ($f->isOpen()) {
                return $f;
            }
        }
        return $findings[0] ?? null;
    }

    private function findingId(): int
    {
        $query = $this->dic->http()->wrapper()->query();
        if ($query->has(self::PARAM_FINDING)) {
            return $query->retrieve(self::PARAM_FINDING, $this->dic->refinery()->kindlyTo()->int());
        }
        return ListTable::getRequestedId(self::NS);
    }

    private function requireFinding(): StoredFinding
    {
        $finding = $this->checks->getFinding($this->findingId());
        if ($finding === null || $finding->sourceId !== $this->source->id) {
            $this->message('failure', $this->txt('chk_finding_missing'), true);
            $this->redirect('findings');
        }
        return $finding;
    }

    /** @return array{0: list<string>, 1: list<string>} values of a line as in the file and with corrections */
    private function record(int $line): array
    {
        $raw = $this->repo->getTable($this->source, null, true);
        $current = $this->repo->getTable($this->source, null, false, true);
        $index = array_search($line, $raw->lines, true);
        if ($index === false) {
            $this->message('failure', $this->txt('chk_finding_missing'), true);
            $this->redirect('findings');
        }
        return [array_map('strval', $raw->rows[$index]), array_map('strval', $current->rows[$index])];
    }

    // ---------------------------------------------------------------------
    // Corrected file
    // ---------------------------------------------------------------------

    private function canWriteFile(): bool
    {
        return $this->source->isRepositoryFile()
            && \ilObject::_lookupType($this->source->fileRefId, true) === 'file'
            && !\ilObject::_isInTrash($this->source->fileRefId)
            && $this->dic->access()->checkAccess('write', '', $this->source->fileRefId);
    }

    private function confirmSaveVersion(): string
    {
        if (!$this->canWriteFile()) {
            $this->message('failure', $this->txt('chk_no_write'), true);
            $this->redirect('findings');
        }
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'saveVersion'));
        $confirm->setHeaderText(sprintf($this->txt('chk_confirm_version'), $this->source->title, $this->checks->countOverrides($this->source->id)));
        $confirm->setConfirm($this->txt('chk_save_version'), 'saveVersion');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'findings');
        return $confirm->getHTML();
    }

    /**
     * Writes all corrections into the file and adds it as a new version of
     * the ILIAS file object (core: ilObjFile::appendStream, like "Upload new
     * version"). Then the file is read again, the corrections are cleared
     * (the file has them now) and the data is checked again.
     */
    private function saveVersion(): string
    {
        if (!$this->canWriteFile()) {
            $this->message('failure', $this->txt('chk_no_write'), true);
            $this->redirect('findings');
        }
        try {
            [$name, $bytes] = $this->correctedFile();
            $file = new \ilObjFile($this->source->fileRefId);
            $version = $file->appendStream(Streams::ofString($bytes), $name);
            $this->checks->deleteOverrides($this->source->id);
            $sources = new SourcesGui($this->gui, $this->plugin);
            [, $table] = $sources->readFileObject($this->source->fileRefId, $this->source->options);
            $this->repo->replaceTable($this->source, $table);
            (new PlausibilityService($this->dic->database(), $this->dic->resourceStorage()))->check($this->gui->getEntry()->id, [$this->source->id]);
            \SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess::runQuietly($this->gui->getEntry());
        } catch (\Throwable $e) {
            $this->message('failure', $this->e($this->txt('chk_version_failed') . ' ' . $e->getMessage()), true);
            $this->redirect('findings');
        }
        $this->message('success', sprintf($this->txt('chk_version_saved'), $version), true);
        $this->redirect('findings');
    }

    private function download(): string
    {
        try {
            [$name, $bytes] = $this->correctedFile();
        } catch (\Throwable $e) {
            $this->message('failure', $this->e($this->txt('chk_version_failed') . ' ' . $e->getMessage()), true);
            $this->redirect('findings');
        }
        $base = pathinfo($name, PATHINFO_FILENAME);
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $download = (preg_replace('/[^\p{L}\p{N}_.-]+/u', '_', $base) ?: 'data') . '_' . $this->txt('chk_file_suffix') . '.' . $ext;
        $http = $this->dic->http();
        $http->saveResponse($http->response()
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $download . '"')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody(Streams::ofString($bytes)));
        $http->sendResponse();
        $http->close();
        exit;
    }

    /**
     * The file with all corrections: for ILIAS files the current version
     * with the corrected cells, for uploads (not stored) a new XLSX.
     *
     * @return array{0: string, 1: string} file name and bytes
     */
    private function correctedFile(): array
    {
        $writer = new CorrectedFileWriter();
        if (!$this->source->isRepositoryFile()) {
            $name = pathinfo($this->source->title, PATHINFO_FILENAME) . '.xlsx';
            return [$name, $writer->fromTable($this->repo->getTable($this->source))];
        }
        $sources = new SourcesGui($this->gui, $this->plugin);
        [$name, $bytes] = $sources->readFileBytes($this->source->fileRefId);
        $raw = $this->repo->getTable($this->source, null, true);
        $lines = array_flip($raw->lines);
        $columns = array_flip($this->source->header);
        $cells = [];
        foreach ($this->checks->getOverrides($this->source->id) as $line => $overrides) {
            foreach ($overrides as $column => $o) {
                $row = $lines[$line] ?? null;
                $index = $columns[$column] ?? null;
                if ($row !== null && $index !== null && (string) ($raw->rows[$row][$index] ?? '') === $o['original']) {
                    $cells[$line][$index] = $o['corrected'];
                }
            }
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $delimiter = (string) ($this->source->options['delimiter'] ?? '');
        $bytes = in_array($ext, ['csv', 'txt'], true)
            ? $writer->csv($bytes, $delimiter === 'tab' ? "\t" : ($delimiter === '' ? null : $delimiter), $cells)
            : $writer->spreadsheet($bytes, $ext, (string) ($this->source->options['sheet'] ?? ''), $cells);
        return [$name, $bytes];
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function requireSource(): Source
    {
        $query = $this->dic->http()->wrapper()->query();
        $id = $query->has(self::PARAM_SOURCE)
            ? $query->retrieve(self::PARAM_SOURCE, $this->dic->refinery()->kindlyTo()->int())
            : ListTable::getRequestedId(SourcesGui::NS);
        $source = $this->repo->get($id, $this->gui->getEntry()->id);
        if ($source === null) {
            $this->message('failure', $this->txt('tcd_source_not_found'), true);
            $this->ctrl->setParameter($this->gui, self::PARAM_SOURCE, null);
            $this->redirect('sources');
        }
        return $source;
    }

    /** Value for display: spaces made visible, empty as "(leer)". */
    private function shown(string $value): string
    {
        return $value === '' ? $this->txt('chk_empty_value') : '„' . str_replace("\u{00A0}", '·', $value) . '“';
    }

    private function redirect(string $command): never
    {
        $this->ctrl->redirect($this->gui, $command);
        exit;
    }

    private function message(string $type, string $text, bool $keep = false): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $text, $keep);
    }

    private function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
