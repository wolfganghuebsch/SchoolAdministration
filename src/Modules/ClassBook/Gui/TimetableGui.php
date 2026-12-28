<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Gui;

use SchoolAdministration\Config\Gui\TableSource;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Modules\ClassBook\BookTexts;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\Modules\ClassBook\Data\Blocks;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;
use SchoolAdministration\Modules\ClassBook\Data\Timetable;
use SchoolAdministration\School\ClassSubjects;
use SchoolAdministration\UI\CopyText;
use SchoolAdministration\UI\Intro;

/**
 * "Einrichten" › "Stundenplan" of a class book: the week as a sheet to fill
 * in, collapsed below it the file. A file only fills the sheet, it is stored with "Speichern".
 */
final class TimetableGui
{
    /** The page; the other commands begin with it. */
    public const COMMAND = 'cbTimetable';
    public const COMMANDS = [self::COMMAND, 'cbTimetableSave', 'cbTimetableUpload', 'cbTimetableWeek', 'cbTimetableDays'];
    private const F_CELL = 'cb_tt';
    private const F_TWO = 'cb_tt_two';
    private const F_DAYS = 'cb_tt_days';
    private const F_KEEP = 'cb_tt_keep';
    /** Planned hours shown; all of them are in the file to download */
    private const SHOWN = 20;

    private \ILIAS\DI\Container $dic;
    private \ilCtrlInterface $ctrl;
    private Entry $entry;
    private Blocks $blocks;

    public function __construct(private readonly \ilSchoolAdministrationEntryGUI $gui, private readonly \ilPlugin $plugin, private readonly BookRepository $repo)
    {
        global $DIC;
        $this->dic = $DIC;
        $this->ctrl = $DIC->ctrl();
        $this->entry = $gui->getEntry();
        $this->blocks = (new ClassBookSettings())->blocks();
    }

    public function execute(string $command): string
    {
        return match ($command) {
            'cbTimetableSave' => $this->save(),
            'cbTimetableUpload' => $this->upload(),
            'cbTimetableWeek', 'cbTimetableDays' => $this->download($command === 'cbTimetableDays'),
            default => $this->page($this->repo->timetable($this->entry->id)),
        };
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    /** Also escapes braces: the ILIAS templates swallow {word}. */
    private function e(string $value): string
    {
        return str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /** "Zeiträume | Stundenplan", on both pages of "Einrichten". */
    public static function views(\ilCtrlInterface $ctrl, \ilSchoolAdministrationEntryGUI $gui, \ilPlugin $plugin, string $active): string
    {
        $html = '';
        foreach (['cbSetup' => 'cb_setup_general', self::COMMAND => 'cb_timetable'] as $command => $key) {
            $html .= '<a href="' . htmlspecialchars($ctrl->getLinkTarget($gui, $command), ENT_QUOTES) . '" class="xsa-cb-block' . ($command === $active ? ' xsa-cb-active" aria-current="true' : '') . '">' . htmlspecialchars($plugin->txt($key)) . '</a>';
        }
        return '<nav class="xsa-cb-blocks xsa-cb-alone" aria-label="' . htmlspecialchars($plugin->txt('cb_view')) . '">' . $html . '</nav>';
    }

    /** @return array<int, string> the weekdays of the class book and others the timetable has */
    private function weekdays(Timetable $table): array
    {
        $days = array_unique([...$this->repo->settings($this->entry->id)['weekdays'], ...array_keys($table->weeks[Timetable::ODD]), ...array_keys($table->weeks[Timetable::EVEN])]);
        sort($days);
        $names = [];
        foreach ($days as $d) {
            $names[$d] = $this->txt('cb_day_' . $d);
        }
        return $names;
    }

    private function page(Timetable $table, bool $filled = false): string
    {
        $weekdays = $this->weekdays($table);
        $sheets = '';
        foreach ([Timetable::ODD, Timetable::EVEN] as $week) {
            $rows = '';
            foreach ($this->blocks->all() as $block => $times) {
                $block = (string) $block;
                $rows .= '<tr><th scope="row">' . $this->e(Blocks::label($block)) . (Blocks::times($times) !== '' ? '<small>' . $this->e(Blocks::times($times)) . '</small>' : '') . '</th>';
                foreach ($weekdays as $d => $name) {
                    $rows .= '<td data-day="' . $this->e($name) . '"><input type="text" class="form-control" list="xsa_cb_subjects" autocomplete="off" maxlength="' . BookRepository::SUBJECT_LENGTH . '" name="' . self::F_CELL . '[' . $week . '][' . $d . '][' . $block . ']" value="'
                        . $this->e($table->weekly($week, $d, $block)) . '" aria-label="' . $this->e($name . ', ' . Blocks::label($block)) . '"></td>';
                }
                $rows .= '</tr>';
            }
            $heading = $this->e($this->txt('cb_week_' . $week));
            $sheets .= '<div class="xsa-cb-tt-week" data-week="' . $week . '"' . ($week === Timetable::EVEN && !$table->two ? ' hidden' : '') . '>'
                . '<h3' . ($table->two ? '' : ' hidden') . '>' . $heading . '</h3><div class="xsa-cb-scroll"><table class="xsa-cb-tt"><thead><tr><th>' . $this->e($this->txt('cb_hour')) . '</th>'
                . implode('', array_map(fn(string $n): string => '<th>' . $this->e($n) . '</th>', $weekdays)) . '</tr></thead><tbody>' . $rows . '</tbody></table></div></div>';
        }
        $options = '';
        foreach ((new ClassSubjects($this->dic->database(), $this->entry->objId))->all() as $subject) {
            if (mb_strlen($subject) <= BookRepository::SUBJECT_LENGTH) {
                $options .= '<option value="' . $this->e($subject) . '"></option>';
            }
        }
        $form = '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'cbTimetableSave')) . '" class="xsa-cb-setup xsa-cb-timetable"' . ($filled ? ' data-unsaved' : '') . '>'
            . '<p class="xsa-cb-weekdays"><label><input type="checkbox" class="xsa-cb-two" name="' . self::F_TWO . '" value="1"' . ($table->two ? ' checked' : '') . '> ' . $this->e($this->txt('cb_tt_two')) . '</label></p>'
            . $sheets . '<datalist id="xsa_cb_subjects">' . $options . '</datalist>' . $this->planned($table)
            . '<button type="submit" class="btn btn-primary" name="cmd[cbTimetableSave]">' . $this->e($this->dic->language()->txt('save')) . '</button></form>';
        $accordion = new \ilAccordionGUI();
        $accordion->setId('xsa_cb_timetable_file');
        $accordion->setBehaviour(\ilAccordionGUI::ALL_CLOSED);
        $accordion->addItem($this->e($this->txt('cb_tt_file')), $this->fileBox());
        return self::views($this->ctrl, $this->gui, $this->plugin, self::COMMAND) . Intro::html($this->plugin, 'cb_tt_info') . $form . $accordion->getHTML();
    }

    /** Single planned hours: only to read, they come from a file. */
    private function planned(Timetable $table): string
    {
        if ($table->days === []) {
            return '';
        }
        $rows = '';
        $all = 0;
        foreach ($table->days as $day => $blocks) {
            foreach ($blocks as $block => $l) {
                if ((string) $day >= date('Y-m-d') && ++$all <= self::SHOWN) {
                    $rows .= '<tr><td>' . $this->e(BookTexts::date((string) $day)) . '</td><td>' . $this->e(Blocks::label((string) $block)) . '</td><td>' . $this->e($l['subject']) . '</td><td>' . nl2br($this->e($l['content'])) . '</td></tr>';
                }
            }
        }
        return '<fieldset class="xsa-cb-planned"><legend>' . $this->e(sprintf($this->txt('cb_tt_planned'), $all)) . '</legend>'
            . '<input type="hidden" name="' . self::F_DAYS . '" value="' . $this->e((string) json_encode($table->days, JSON_UNESCAPED_UNICODE)) . '">'
            . ($rows !== '' ? '<div class="xsa-cb-scroll"><table class="xsa-cb-tt-list"><tbody>' . $rows . '</tbody></table></div>' : '')
            . ($all > self::SHOWN ? '<p>' . $this->e(sprintf($this->txt('cb_tt_more'), $all - self::SHOWN)) . '</p>' : '')
            . '<label class="xsa-cb-keep"><input type="checkbox" name="' . self::F_KEEP . '" value="1" checked> ' . $this->e($this->txt('cb_tt_keep')) . '</label></fieldset>';
    }

    private function save(): never
    {
        $body = $this->dic->http()->request()->getParsedBody();
        $body = is_array($body) ? $body : [];
        if (isset($body[self::F_CELL])) {
            $days = isset($body[self::F_KEEP]) && is_string($body[self::F_DAYS] ?? null) ? json_decode($body[self::F_DAYS], true) : [];
            $this->repo->saveTimetable($this->entry->id, Timetable::clean($body[self::F_CELL], isset($body[self::F_TWO]), $days));
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->txt('cb_tt_saved'), true);
        }
        $this->ctrl->redirect($this->gui, self::COMMAND);
        exit;
    }

    private function uploadForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'cbTimetableUpload'));
        $form->setShowTopButtons(false);
        TableSource::addTo($form, $this->plugin, 'cb_timetable_file', $this->txt('cfg_list_source'), $this->txt('cb_tt_file_info'), ['csv', 'xlsx']);
        $form->addCommandButton('cbTimetableUpload', $this->txt('cb_tt_read'));
        return $form;
    }

    private function fileBox(): string
    {
        $dir = $this->plugin->getDirectory() . '/resources/classbook_timetable_prompt_';
        $prompt = trim((string) @file_get_contents($dir . ($this->dic->user()->getLanguage() === 'de' ? 'de' : 'en') . '.txt'));
        $button = fn(string $key, string $command): string => $this->dic->ui()->renderer()->render($this->dic->ui()->factory()->button()->standard($this->txt($key), $this->ctrl->getLinkTarget($this->gui, $command)));
        return $this->uploadForm()->getHTML()
            . '<p>' . $button('cb_tt_template', 'cbTimetableWeek') . ' ' . $button('cb_tt_template_days', 'cbTimetableDays') . '</p>'
            . '<p>' . $this->e($this->txt('cb_tt_prompt_info')) . '</p>'
            . CopyText::html('xsa_cb_timetable_prompt', $prompt, $this->txt('cfg_prompt_copy'), $this->txt('cfg_prompt_copied'), $this->txt('cfg_prompt_heading'));
    }

    /** The file is only read, never kept. */
    private function upload(): string
    {
        $form = $this->uploadForm();
        if ($this->dic->http()->request()->getMethod() !== 'POST' || !$form->checkInput()) {
            $this->ctrl->redirect($this->gui, self::COMMAND);
        }
        try {
            $file = TableSource::read($this->dic, $form, ['csv', 'xlsx']);
            $read = $file !== null ? Timetable::fromTable($file, $this->blocks) : null;
        } catch (\Throwable) {
            $read = null;
        }
        $old = $this->repo->timetable($this->entry->id);
        $tpl = $this->dic->ui()->mainTemplate();
        if ($read === null) {
            $tpl->setOnScreenMessage('failure', $this->txt('cb_tt_none'));
            return $this->page($old);
        }
        $hints = [$this->txt('cb_tt_filled')];
        foreach (['cut' => 'cb_tt_cut', 'double' => 'cb_tt_double'] as $note => $key) {
            if ($read->notes[$note] > 0) {
                $hints[] = $this->txt($key);
            }
        }
        $tpl->setOnScreenMessage('info', implode(' ', $hints));
        return $this->page($old->with($read), true);
    }

    private function download(bool $days): never
    {
        $table = $this->repo->timetable($this->entry->id);
        $words = ['hour' => $this->txt('cb_hour'), 'week' => $this->txt('cb_tt_week'), Timetable::ODD => $this->txt('cb_tt_odd'), Timetable::EVEN => $this->txt('cb_tt_even')];
        $first = (string) array_key_first($this->blocks->all());
        $bytes = $days
            ? $table->list([$this->txt('cb_col_date'), $words['hour'], $this->txt('cb_subject'), $this->txt('cb_tt_content')], [date('d.m.Y'), Blocks::label($first), explode('|', $this->txt('demo_cb_subjects'))[0], explode('|', $this->txt('demo_cb_contents'))[0]])
            : $table->sheet($this->weekdays($table), $this->blocks, $words);
        $name = $this->txt($days ? 'cb_tt_planned_name' : 'cb_timetable') . ' ' . \ilObjSchoolAdministration::lookupClassTitle($this->entry->objId);
        \ilUtil::deliverData($bytes, trim((string) preg_replace('/[^\p{L}\p{N} ._-]+/u', '_', $name)) . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        exit;
    }
}
