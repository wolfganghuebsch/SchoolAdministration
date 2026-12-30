<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\School\GapCheck;
use SchoolAdministration\School\GapIgnores;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;

/**
 * Schüler*innen › Lücken finden (user decision 2026-12-17): what is missing
 * or looks wrong in the student records, grouped per student, with
 * suggestions taken over by one click ("Übernehmen", or one button per
 * kind of suggestion on top, e.g. "Alle 12 bereinigen"; every change goes
 * to "Fürs Sekretariat"), "Ausblenden" per
 * finding and "Öffnen" into the single view of its group. Below: how
 * complete the data are.
 */
final class GapsTab extends ConfigTab
{
    use SingleView;

    private const P_STUDENT = 'xsa_gap_sid';
    private const P_ITEM = 'xsa_gap_item';
    private const P_RULE = 'xsa_gap_rule';
    /** Filter; on a single view it also says that it was opened from here (SingleView) */
    public const P_MODE = 'xsa_gap_mode';
    private const P_KIND = 'xsa_gap_kind';
    public const MODES = ['all', 'suggestion', 'missing', 'wrong', 'hidden'];

    /** @var list<string>|null only these fields (inside a module), null = all */
    private ?array $only = null;
    /** @var list<string> */
    private array $required = [];
    /** @var (\Closure(array, \SchoolAdministration\Modules\Absent\Data\Student): bool)|null which findings count (inside a module), null = all */
    private ?\Closure $counts = null;

    public function getId(): string
    {
        return 'gaps';
    }

    /**
     * Only the gaps a module needs (user decision 2026-12-25).
     *
     * @param list<string> $only
     * @param list<string> $required missing even if nobody has a value
     * @param (\Closure(array, \SchoolAdministration\Modules\Absent\Data\Student): bool)|null $counts finding and student => counts here
     */
    public function withItems(array $only, array $required, ?\Closure $counts = null): self
    {
        $tab = clone $this;
        $tab->only = $only;
        $tab->required = $required;
        $tab->counts = $counts;
        return $tab;
    }

    /** Hints that are not hidden. */
    public function count(): int
    {
        return count($this->findings()['visible']);
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'take' => $this->take(),
            'takeAll' => $this->takeAll(),
            'hide' => $this->hide(true),
            'unhide' => $this->hide(false),
            default => $this->page(),
        };
    }

    private function ignores(): GapIgnores
    {
        return new GapIgnores($this->dic->database(), $this->gui->getSchoolObjId());
    }

    /**
     * @return array{visible: list<array>, hidden: list<array>}
     */
    private function findings(): array
    {
        $students = $this->editor()->students();
        $hidden = $this->ignores()->keys();
        $byId = [];
        foreach ($students as $s) {
            $byId[$s->id] = $s;
        }
        $result = ['visible' => [], 'hidden' => []];
        foreach (GapCheck::findings($students, $this->editor()->map(), null, $this->only, $this->required) as $f) {
            if ($this->counts !== null && !($this->counts)($f, $byId[$f['student']])) {
                continue;
            }
            $result[isset($hidden[GapIgnores::key($f['student'], $f['item'], $f['rule'], $f['value'])]) ? 'hidden' : 'visible'][] = $f;
        }
        return $result;
    }

    private function mode(): string
    {
        $mode = $this->queryString(self::P_MODE);
        return in_array($mode, self::MODES, true) ? $mode : 'all';
    }

    /** @param list<array> $findings */
    private static function filter(array $findings, string $mode): array
    {
        return array_values(array_filter($findings, static fn(array $f): bool => match ($mode) {
            'suggestion' => $f['suggestion'] !== null,
            'missing' => $f['kind'] === GapCheck::MISSING,
            'wrong' => $f['kind'] === GapCheck::WRONG,
            default => true,
        }));
    }

    private function modeLink(string $mode): string
    {
        $this->ctrl->setParameter($this->gui, self::P_MODE, $mode);
        $link = $this->link('show');
        $this->ctrl->setParameter($this->gui, self::P_MODE, null);
        return $link;
    }

    /** Link to a command for one finding (the filter stays). */
    private function findingLink(string $action, array $f, string $mode): string
    {
        $this->ctrl->setParameter($this->gui, self::P_STUDENT, $f['student']);
        $this->ctrl->setParameter($this->gui, self::P_ITEM, $f['item']);
        $this->ctrl->setParameter($this->gui, self::P_RULE, $f['rule']);
        $this->ctrl->setParameter($this->gui, self::P_MODE, $mode);
        $link = $this->link($action);
        foreach ([self::P_STUDENT, self::P_ITEM, self::P_RULE, self::P_MODE] as $p) {
            $this->ctrl->setParameter($this->gui, $p, null);
        }
        return $link;
    }

    /** The single view of the finding's group; it leads back here with the filter. */
    private function openLink(array $f, string $mode): string
    {
        [$command, $param] = match ($f['group']) {
            GapCheck::GROUP_PARENTS => ['parents_edit', 'xsa_par_sid'],
            GapCheck::GROUP_COMPANY => ['companies_edit', 'xsa_cmp_sid'],
            default => ['classes_edit', 'xsa_stu_id'],
        };
        $this->ctrl->setParameter($this->gui, $param, $f['student']);
        $this->ctrl->setParameter($this->gui, self::P_MODE, $mode);
        $link = $this->ctrl->getLinkTarget($this->gui, $command);
        $this->ctrl->setParameter($this->gui, $param, null);
        $this->ctrl->setParameter($this->gui, self::P_MODE, null);
        return $link;
    }

    private function problem(array $f): string
    {
        if ($f['rule'] === 'empty' || $f['rule'] === 'no_parents') {
            return $this->txt('gap_rule_' . $f['rule']);
        }
        return sprintf($this->txt('gap_rule_' . $f['rule']), $f['value']);
    }

    private function suggestion(array $f): string
    {
        if ($f['suggestion'] === null) {
            return '';
        }
        $text = $f['suggestion'];
        if ($f['group'] === GapCheck::GROUP_COMPANY && $f['source'] !== '') {
            return sprintf($this->txt('gap_from_company'), $text, $f['source']);
        }
        if ($f['group'] === GapCheck::GROUP_PARENTS && $f['kind'] === GapCheck::MISSING) {
            return sprintf($this->txt('gap_from_student'), $text);
        }
        return $text;
    }

    private function studentName(int $id): string
    {
        $s = $this->editor()->student($id);
        return $s !== null ? trim($s->lastName() . ', ' . $s->firstName(), ', ') : '';
    }

    private function page(): string
    {
        $html = Intro::html($this->plugin, $this->only === null ? 'gap_info' : 'tcd_gap_info');
        if ($this->editor()->students() === []) {
            return $html . $this->info($this->txt('gap_no_students'));
        }
        $all = $this->findings();
        $mode = $this->mode();
        $modes = [];
        foreach (self::MODES as $m) {
            $count = count($m === 'hidden' ? $all['hidden'] : self::filter($all['visible'], $m));
            $modes[sprintf($this->txt('gap_mode_' . $m), $count)] = $this->modeLink($m);
        }
        $active = array_keys($modes)[array_search($mode, self::MODES, true)];
        $html .= '<p>' . $this->render($this->ui->viewControl()->mode($modes, $this->txt('mng_sub_gaps'))->withActive($active)) . '</p>';

        if ($mode !== 'hidden') {
            $html .= $this->batches($all['visible'], $mode);
        }

        $list = $mode === 'hidden' ? $all['hidden'] : self::filter($all['visible'], $mode);
        if ($list === []) {
            $html .= $this->info($this->txt($mode === 'all' ? 'gap_none' : 'gap_none_here'));
        }
        $byStudent = [];
        foreach ($list as $f) {
            $byStudent[$f['student']][] = $f;
        }
        foreach ($byStudent as $student => $findings) {
            $html .= $this->render($this->ui->panel()->standard(
                Html::e($this->studentName((int) $student)),
                $this->ui->legacy($this->findingTable($findings, $mode))
            ));
        }
        return $html . $this->statistics();
    }

    /**
     * Kind of a suggestion for the buttons on top: the rule of a wrong value
     * (e.g. "decimals"), for a missing one where it comes from.
     */
    public static function batchKind(array $f): string
    {
        if ($f['kind'] === GapCheck::MISSING) {
            return 'empty_' . $f['group'];
        }
        return $f['rule'];
    }

    /**
     * "Auf einen Klick": one line per kind of suggestion with its count and
     * one button that takes all of them.
     *
     * @param list<array> $visible
     */
    private function batches(array $visible, string $mode): string
    {
        $counts = [];
        foreach (self::filter($visible, 'suggestion') as $f) {
            $kind = self::batchKind($f);
            $counts[$kind] = ($counts[$kind] ?? 0) + 1;
        }
        if ($counts === []) {
            return '';
        }
        $rows = '';
        foreach ($counts as $kind => $count) {
            $this->ctrl->setParameter($this->gui, self::P_KIND, $kind);
            $this->ctrl->setParameter($this->gui, self::P_MODE, $mode);
            $button = $this->ui->button()->standard(sprintf($this->txt('gap_batch_take'), $count), $this->link('takeAll'));
            $this->ctrl->setParameter($this->gui, self::P_KIND, null);
            $this->ctrl->setParameter($this->gui, self::P_MODE, null);
            $rows .= '<tr><td>' . $this->e(sprintf($this->batchLabel($kind), $count)) . '</td><td class="text-right">' . $this->render($button) . '</td></tr>';
        }
        return $this->render($this->ui->panel()->standard(
            $this->txt('gap_batch_title'),
            $this->ui->legacy('<table class="table"><tbody>' . $rows . '</tbody></table>')
        ));
    }

    private function batchLabel(string $kind): string
    {
        $key = 'gap_batch_' . $kind;
        $text = $this->txt($key);
        // a kind without its own text (a new rule): the general one
        return str_contains($text, $key) ? $this->txt('gap_batch_other') : $text;
    }

    private function findingTable(array $findings, string $mode): string
    {
        $html = '<table class="table table-striped"><thead><tr><th>' . $this->e($this->txt('gap_col_field')) . '</th><th>'
            . $this->e($this->txt('gap_col_problem')) . '</th><th>' . $this->e($this->txt('gap_col_suggestion')) . '</th><th></th></tr></thead><tbody>';
        foreach ($findings as $f) {
            $buttons = [];
            if ($mode === 'hidden') {
                $buttons[] = $this->ui->button()->shy($this->txt('gap_unhide'), $this->findingLink('unhide', $f, $mode));
            } else {
                if ($f['suggestion'] !== null) {
                    $buttons[] = $this->ui->button()->standard($this->txt('gap_take'), $this->findingLink('take', $f, $mode));
                }
                $buttons[] = $this->ui->button()->shy($this->txt('gap_open'), $this->openLink($f, $mode));
                $buttons[] = $this->ui->button()->shy($this->txt('gap_hide'), $this->findingLink('hide', $f, $mode));
            }
            $html .= '<tr><td>' . $this->e($this->itemLabel($f['rule'] === 'no_parents' ? 'p1_last_name' : $f['item'], $f['rule'] === 'no_parents' ? $this->txt('mng_tab_parents') : null))
                . '</td><td>' . $this->e($this->problem($f)) . '</td><td>' . $this->e($this->suggestion($f))
                . '</td><td>' . implode(' ', array_map(fn($b): string => $this->render($b), $buttons)) . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /** "So vollständig sind die Daten" */
    private function statistics(): string
    {
        $stats = GapCheck::statistics($this->editor()->students(), $this->editor()->map());
        if ($this->only !== null) {
            $stats = array_intersect_key($stats, array_flip($this->only));
        }
        if ($stats === []) {
            return '';
        }
        $html = '<table class="table table-striped"><thead><tr><th>' . $this->e($this->txt('gap_col_group')) . '</th><th>'
            . $this->e($this->txt('gap_col_field')) . '</th><th>' . $this->e($this->txt('gap_col_filled')) . '</th></tr></thead><tbody>';
        foreach ($stats as $item => $s) {
            $html .= '<tr><td>' . $this->e($this->txt('gap_group_' . GapCheck::groupOf($item))) . '</td><td>' . $this->e($this->itemLabel($item))
                . '</td><td>' . $this->e(sprintf($this->txt('gap_filled'), $s['filled'], $s['total'], (int) round(100 * $s['filled'] / $s['total']))) . '</td></tr>';
        }
        $html .= '</tbody></table>';
        return $this->render($this->ui->panel()->standard($this->txt('gap_stats'), $this->ui->legacy($html)));
    }

    /** The finding of the request (still there and not hidden), null if gone. */
    private function requested(bool $hidden = false): ?array
    {
        $student = $this->queryInt(self::P_STUDENT);
        $item = $this->queryString(self::P_ITEM);
        $rule = $this->queryString(self::P_RULE);
        foreach ($this->findings()[$hidden ? 'hidden' : 'visible'] as $f) {
            if ($f['student'] === $student && $f['item'] === $item && $f['rule'] === $rule) {
                return $f;
            }
        }
        return null;
    }

    private function back(): never
    {
        $this->ctrl->setParameter($this->gui, self::P_MODE, $this->mode());
        $this->redirect('show');
    }

    private function take(): never
    {
        $f = $this->requested();
        $student = $f !== null ? $this->editor()->student($f['student']) : null;
        if ($f !== null && $f['suggestion'] !== null && $student !== null) {
            $this->editor()->save($student, [$f['item'] => $f['suggestion']]);
            $this->success('gap_taken');
        }
        $this->back();
    }

    /** Takes all suggestions of one kind (button on top); every change is logged. */
    private function takeAll(): never
    {
        $kind = $this->queryString(self::P_KIND);
        $byStudent = [];
        foreach (self::filter($this->findings()['visible'], 'suggestion') as $f) {
            if ($kind !== '' && self::batchKind($f) !== $kind) {
                continue;
            }
            $byStudent[$f['student']][$f['item']] = (string) $f['suggestion'];
        }
        $count = 0;
        foreach ($byStudent as $id => $values) {
            $student = $this->editor()->student((int) $id);
            if ($student !== null) {
                $count += $this->editor()->save($student, $values);
            }
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('gap_taken_all'), $count), true);
        $this->back();
    }

    private function hide(bool $hide): never
    {
        $f = $this->requested(!$hide);
        if ($f !== null) {
            if ($hide) {
                $this->ignores()->hide($f['student'], $f['item'], $f['rule'], $f['value'], (int) $this->dic->user()->getId());
            } else {
                $this->ignores()->show($f['student'], $f['item'], $f['rule']);
            }
        }
        $this->back();
    }
}
