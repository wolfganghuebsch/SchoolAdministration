<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use ILIAS\UI\Component\Input\Container\Form\Standard as StandardForm;
use SchoolAdministration\Import\FieldSuggester;
use SchoolAdministration\Letters\XmlTemplate;
use SchoolAdministration\Letters\TemplateMerger;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\AccessRefresh;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoCodes;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\EntryMappingRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\MappingDraft;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\MappingPattern;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\MappingPatternRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlaceholderMapping;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlausibilityService;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlaceholderMapRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\EntryTemplates;
use SchoolAdministration\Letters\Placeholders;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Sub tab "Data > Field mapping": one list, one row per column of the
 * data (name and the first values on the left, the field of the letter
 * on the right). The fields are detected in the ACTIVE letter template
 * (merge fields and [placeholders], see FieldConverter). Above the list
 * "one letter per" and a status line, below it the letter preview.
 * Stored as placeholder => column (PlaceholderMapRepository).
 *
 * Patterns (MappingPattern): the saved mapping (fields => columns and the
 * grouping column) can be stored as a pattern, private or school-wide,
 * and loaded into other entries. Identical mappings are never stored twice.
 */
final class MappingGui
{
    public const COMMANDS = [
        'mapping', 'saveMapping', 'previewMapping', 'confirmMapping', 'loadPattern', 'addPattern', 'savePattern',
        'editPattern', 'updatePattern', 'makePatternSchool', 'confirmDeletePattern', 'deletePattern',
    ];
    private const EXAMPLE_ROWS = 20;
    private const EXAMPLES = 3;
    private const PARAM_PATTERN = 'pattern_id';
    /** Namespace of the row actions of the pattern table. */
    private const NS = 'xsa_pat';
    private const POST_GROUP = 'xsa_group';
    private const POST_COLUMN = 'xsa_col_';
    /** Confirmation: the mapping to save (JSON) and the number of cleaned numbers. */
    private const POST_PENDING = 'xsa_mapping';
    private const POST_CLEANED = 'xsa_cleaned';
    /** Lines with details shown in the confirmation at most. */
    private const CONFIRM_LINES = 30;

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private SourceRepository $repo;
    private PlaceholderMapRepository $maps;
    private int $entryId;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->repo = new SourceRepository($DIC->database());
        $this->maps = new PlaceholderMapRepository($DIC->database());
        $this->entryId = $gui->getEntry()->id;
    }

    public function execute(string $command): string
    {
        // editing and deleting own patterns works without data or template
        $patternOnly = ['addPattern', 'savePattern', 'editPattern', 'updatePattern', 'makePatternSchool', 'confirmDeletePattern', 'deletePattern'];
        if (in_array($command, $patternOnly, true)) {
            return match ($command) {
                'addPattern' => $this->render($this->patternForm()),
                'savePattern' => $this->savePattern(),
                'editPattern' => $this->render($this->patternForm($this->ownPattern())),
                'updatePattern' => $this->updatePattern(),
                'makePatternSchool' => $this->makeSchool(),
                'confirmDeletePattern' => $this->confirmDelete(),
                default => $this->deletePattern(),
            };
        }
        $header = $this->repo->getReferenceHeader($this->entryId);
        if ($header === null) {
            // nothing to assign yet: only the box
            return $this->render($this->ui->messageBox()->info($this->txt('map_no_data'))->withButtons([
                $this->ui->button()->standard($this->txt('step_to_upload'), $this->dic->ctrl()->getLinkTarget($this->gui, 'sources')),
            ]));
        }
        $fields = $this->templateFields();
        if (is_string($fields)) {
            return $fields;
        }
        return match ($command) {
            'saveMapping' => $this->save($header, $fields),
            'confirmMapping' => $this->confirmSave($header, $fields),
            'previewMapping' => $this->preview($header, $fields),
            'loadPattern' => $this->load($header, $fields),
            default => $this->show($header, $fields),
        };
    }

    /**
     * Fields of the active template (merge fields and placeholders, read
     * anew on every call, so a changed or re-read template counts at once),
     * or the HTML of a hint (no template, template cannot be read).
     *
     * @return list<array{name: string, key: string, in_block: bool}>|string
     */
    private function templateFields(): array|string
    {
        $templates = new EntryTemplates($this->entryId, $this->dic->database(), $this->dic->resourceStorage());
        $template = $templates->getSelected();
        $button = $this->ui->button()->standard($this->txt('map_to_template'), $this->dic->ctrl()->getLinkTarget($this->gui, 'template'));
        if ($template === null) {
            return $this->render($this->ui->messageBox()->info($this->txt('map_no_template'))->withButtons([$button]));
        }
        try {
            return (new TemplateMerger($templates->getContent($template), $template['file_name']))->getPlaceholderInfo();
        } catch (\Throwable $e) {
            return $this->render($this->ui->messageBox()->failure($this->e($this->txt('ltr_invalid') . ' ' . $e->getMessage()))->withButtons([$button]));
        }
    }

    /** Name of the fixed field for the rule based suggestion (name, "@" in the values). */
    private const EMAIL_FIELD = 'E-Mail';

    /** @return list<string> keys of the e-mail fields of the letter */
    private static function emailKeys(array $fields): array
    {
        return array_values(array_map(
            static fn(array $f) => $f['key'],
            array_filter(self::assignable($fields), static fn(array $f) => PlaceholderMapping::isEmailField($f['name']))
        ));
    }

    /**
     * Fields the user can assign a column to: not the ones the plugin fills
     * (always or by default, e.g. [Datum], [Azubis]); those are only listed
     * read only under "Automatically filled fields".
     *
     * @param list<array{name: string, key: string, in_block: bool}> $fields
     * @return list<array{name: string, key: string, in_block: bool}>
     */
    private static function assignable(array $fields): array
    {
        return array_values(array_filter(
            $fields,
            static fn(array $f) => !PlaceholderMapping::isAutomatic($f['name']) && !PlaceholderMapping::hasAutomatic($f['name'])
        ));
    }

    /**
     * Field key per column (column => key) and the columns that are only a
     * suggestion (not saved yet). Saved choices (also "none") and equal
     * names come first; the other fields get at most one suggestion by
     * rules (FieldSuggester: name, then content), from the free columns.
     *
     * @param list<string> $header
     * @param list<array{name: string, key: string, in_block: bool}> $fields
     * @param array<string, list<string>> $samples column => values
     * @return array{0: array<string, string>, 1: array<string, true>}
     */
    private static function byColumn(PlaceholderMapping $mapping, array $header, array $fields, array $samples): array
    {
        $assigned = [];
        $open = [];
        foreach (self::assignable($fields) as $f) {
            $r = $mapping->resolve($f['name']);
            if (in_array($r['status'], [PlaceholderMapping::SAVED, PlaceholderMapping::EXACT], true) && $r['column'] !== null) {
                $assigned[$r['column']] ??= $f['key'];
            } elseif (!$mapping->isSaved($f['name']) && $r['status'] !== PlaceholderMapping::AUTO) {
                $open[$f['name']] = $f['key'];
            }
        }
        $suggested = [];
        $free = array_values(array_filter($header, static fn(string $c) => !isset($assigned[$c])));
        foreach ((new FieldSuggester())->suggest(array_map('strval', array_keys($open)), $free, $samples) as $name => $column) {
            $assigned[$column] = $open[$name];
            $suggested[$column] = true;
        }
        // equal names are not saved yet either
        foreach (self::assignable($fields) as $f) {
            $r = $mapping->resolve($f['name']);
            if ($r['status'] === PlaceholderMapping::EXACT && ($assigned[$r['column']] ?? null) === $f['key']) {
                $suggested[$r['column']] = true;
            }
        }
        // fixed field "E-Mail (Versand)": saved column, else the column of an
        // e-mail field of the letter (one column fills both), else by name or "@"
        $email = $mapping->resolveEmail();
        $emailColumn = null;
        if ($email['status'] === PlaceholderMapping::SAVED) {
            $emailColumn = $email['column'];
        } elseif (!$mapping->isSaved(PlaceholderMapping::EMAIL)) {
            foreach ($assigned as $column => $key) {
                if (PlaceholderMapping::isEmailField((string) $key)) {
                    $emailColumn = (string) $column;
                    break;
                }
            }
            if ($emailColumn === null) {
                $free = array_values(array_filter($header, static fn(string $c) => !isset($assigned[$c])));
                $emailColumn = (new FieldSuggester())->suggest([self::EMAIL_FIELD], $free, $samples)[self::EMAIL_FIELD] ?? null;
            }
            if ($emailColumn !== null) {
                $suggested[$emailColumn] = true;
            }
        }
        if ($emailColumn !== null) {
            $assigned[$emailColumn] = PlaceholderMapping::EMAIL;
        }
        return [$assigned, $suggested];
    }

    /**
     * @param list<string> $header
     * @param list<array{name: string, key: string, in_block: bool}> $fields
     * @param array{map: array<string, string>, group: ?string}|null $override mapping of a loaded pattern
     */
    private function show(array $header, array $fields, ?array $override = null, ?MappingPattern $loaded = null): string
    {
        // unsaved changes of the form (live preview), else forget them
        $draft = $override === null && $loaded === null && MappingDraft::requested($this->entryId) ? MappingDraft::get($this->entryId) : null;
        if ($draft === null) {
            MappingDraft::clear($this->entryId);
        } else {
            $override = MappingDraft::merge($this->maps->get($this->entryId), $draft);
        }
        $saved = $override ?? $this->maps->get($this->entryId);
        $mapping = new PlaceholderMapping($header, $saved['map'], $saved['group']);
        [$examples, $samples, $old] = $this->examples($header);
        [$assigned, $suggested] = self::byColumn($mapping, $header, $fields, $samples);
        $patterns = $this->patterns()->getVisible($this->userId());
        $this->toolbar($patterns, $header);

        $html = Intro::html($this->plugin, 'map_info')
            . $this->renderState($header, $patterns, $loaded);
        if (self::assignable($fields) === []) {
            $html .= $this->render($this->ui->messageBox()->info($this->txt('map_template_empty')));
        }
        if ($old) {
            $html .= $this->canClean()
                ? $this->render($this->ui->messageBox()->info($this->txt('map_old_numbers')))
                : $this->render($this->ui->messageBox()->info($this->txt('map_reread'))->withButtons([
                    $this->ui->button()->standard($this->txt('tcd_tab_sources'), $this->dic->ctrl()->getLinkTarget($this->gui, 'sources')),
                ]));
        }
        $html .= self::changedFilesHint($this->gui, $this->plugin, $this->repo->changedFiles($this->entryId));
        if ($draft !== null) {
            $html .= $this->render($this->ui->messageBox()->info($this->e(implode(' ', [$this->txt('map_draft'), ...$draft['notes']])))->withButtons([
                $this->ui->button()->standard($this->txt('map_draft_discard'), $this->dic->ctrl()->getLinkTarget($this->gui, 'mapping')),
            ]));
        }
        return $html
            . $this->renderStatus($fields, $assigned, $suggested)
            . $this->form($header, $fields, $assigned, $suggested, $mapping->groupColumn(), $examples)->getHTML()
            . $this->renderAutomatic()
            . (new LettersGui($this->gui, $this->plugin))->renderPreviewPanel('mapping', false, $draft !== null)
            . $this->renderPatterns($patterns, $header);
    }

    /**
     * "X of Y letter fields assigned; missing: ...". [Anrede-Brief] and
     * [Azubis] do not count, they are filled automatically without a column.
     *
     * @param array<string, string> $assigned column => field key
     * @param array<string, true> $suggested
     */
    private function renderStatus(array $fields, array $assigned, array $suggested): string
    {
        return $this->renderEmailStatus($assigned, $suggested) . $this->renderFieldStatus($fields, $assigned, $suggested);
    }

    /**
     * "E-Mail für Versand: zugeordnet (Spalte) / vorgeschlagen / fehlt",
     * with what does not work without it.
     *
     * @param array<string, string> $assigned column => field key
     * @param array<string, true> $suggested
     */
    private function renderEmailStatus(array $assigned, array $suggested): string
    {
        $column = array_search(PlaceholderMapping::EMAIL, $assigned, true);
        if ($column === false) {
            return $this->render($this->ui->messageBox()->failure($this->e($this->txt('map_email_missing'))));
        }
        if (isset($suggested[$column])) {
            return $this->render($this->ui->messageBox()->confirmation($this->e(sprintf($this->txt('map_email_suggested'), $column))));
        }
        return $this->render($this->ui->messageBox()->success($this->e(sprintf($this->txt('map_email_ok'), $column))));
    }

    private function renderFieldStatus(array $fields, array $assigned, array $suggested): string
    {
        $needed = self::assignable($fields);
        if ($needed === []) {
            return '';
        }
        $keys = array_flip($assigned);
        $email = isset($keys[PlaceholderMapping::EMAIL]);
        $missing = array_values(array_filter(
            $needed,
            static fn(array $f) => !isset($keys[$f['key']]) && !($email && PlaceholderMapping::isEmailField($f['name']))
        ));
        $text = sprintf($this->txt('map_status_line'), count($needed) - count($missing), count($needed));
        if ($missing !== []) {
            $text .= '; ' . sprintf($this->txt('map_status_missing_list'), implode(', ', array_map(static fn(array $f) => $f['name'], $missing)));
        }
        if ($suggested !== []) {
            $text .= '. ' . $this->txt('map_status_suggestions');
        }
        return $this->render($missing === [] && $suggested === []
            ? $this->ui->messageBox()->success($this->e($text))
            : $this->ui->messageBox()->confirmation($this->e($text)));
    }

    /**
     * One form: "one letter per" on top, then one row per column (name and
     * first values left, field of the letter right), one save button.
     *
     * @param list<string> $header
     * @param array<string, string> $assigned column => field key
     * @param array<string, true> $suggested
     */
    private function form(array $header, array $fields, array $assigned, array $suggested, ?string $group, array $examples): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->dic->ctrl()->getFormAction($this->gui, 'saveMapping'));
        $form->setTitle($this->txt('map_title'));
        $form->setShowTopButtons(false);

        $groupInput = new \ilSelectInputGUI($this->txt('map_group'), self::POST_GROUP);
        $groupInput->setOptions(array_combine($header, $header));
        $groupInput->setValue($group ?? '');
        $groupInput->setInfo($this->txt('map_group_info'));
        $form->addItem($groupInput);

        $section = new \ilFormSectionHeaderGUI();
        $section->setTitle($this->txt('map_columns'));
        $section->setInfo($this->txt('map_columns_info'));
        $form->addItem($section);

        $options = ['' => $this->txt('map_option_none')];
        foreach (self::assignable($fields) as $f) {
            $options[$f['key']] = '[' . $f['name'] . ']'
                . ($f['in_block'] ? ' ' . $this->txt('map_per_trainee') : '');
        }
        // fixed technical fields, not in the letter (the legacy select has no option groups)
        $hasEmailField = array_filter(self::assignable($fields), static fn(array $f) => PlaceholderMapping::isEmailField($f['name'])) !== [];
        $options[PlaceholderMapping::EMAIL] = $this->txt('map_fixed_email') . ' – ' . $this->txt('map_fixed_group')
            . ($hasEmailField ? ' ' . $this->txt('map_fixed_email_also') : '');
        foreach ($header as $index => $column) {
            $title = $this->e($column);
            if ($examples[$column] !== []) {
                $title .= '<br><small>' . $this->e(implode(' · ', $examples[$column])) . '</small>';
            }
            $input = new \ilSelectInputGUI($title, self::POST_COLUMN . $index);
            $input->setOptions($options);
            $input->setValue($assigned[$column] ?? '');
            if (isset($suggested[$column])) {
                $input->setInfo($this->txt('map_suggestion'));
            }
            $form->addItem($input);
        }
        $form->addCommandButton('saveMapping', $this->txt('map_save'));
        // live preview: a changed choice shows status and letter preview at once,
        // without saving (command previewMapping); the page opens at the changed field
        $this->dic->ui()->mainTemplate()->addOnLoadCode(
            "document.querySelectorAll('select[name^=\"" . self::POST_COLUMN . "\"], select[name=\"" . self::POST_GROUP . "\"]').forEach(function (s) {"
            . "s.addEventListener('change', function () {"
            . "var f = s.form, i = document.createElement('input');"
            . "i.type = 'hidden'; i.name = 'cmd[previewMapping]'; i.value = '1'; f.appendChild(i);"
            . "f.action = f.action.split('#')[0] + '#' + s.id; f.submit();"
            . "});});"
        );
        return $form;
    }

    /**
     * Values of the first rows, as used for the letters (automatic and
     * manual corrections applied). Old imports still have numbers like
     * "12345.000": they are shown without the zeros, with the hint to read
     * the data in again.
     *
     * @return array{0: array<string, list<string>>, 1: array<string, list<string>>, 2: bool}
     *         column => first distinct values (shown), column => all values, data is old
     */
    private function examples(array $header): array
    {
        $examples = array_fill_keys($header, []);
        $samples = array_fill_keys($header, []);
        $old = false;
        foreach ($this->repo->getTrainees($this->entryId, self::EXAMPLE_ROWS) as $t) {
            foreach ($header as $column) {
                $value = trim($t->get($column));
                if (preg_match('/^(\d+)\.0+$/', $value, $m)) {
                    $value = $m[1];
                    $old = true;
                }
                if ($value === '') {
                    continue;
                }
                $samples[$column][] = $value;
                if (count($examples[$column]) < self::EXAMPLES && !in_array($value, $examples[$column], true)) {
                    $examples[$column][] = mb_strimwidth($value, 0, 40, '…');
                }
            }
        }
        return [$examples, $samples, $old];
    }

    /**
     * Hint per ILIAS file that changed after it was read, with a button to
     * read it again (never automatic: the teacher decides).
     *
     * @param list<\SchoolAdministration\Modules\TrainerConsultationDay\Data\Source> $sources
     */
    public static function changedFilesHint(\ilSchoolAdministrationEntryGUI $gui, \ilPlugin $plugin, array $sources): string
    {
        global $DIC;
        $html = '';
        $ctrl = $DIC->ctrl();
        $factory = $DIC->ui()->factory();
        foreach ($sources as $source) {
            $ctrl->setParameter($gui, SourcesGui::NS . \ILIAS\UI\URLBuilder::SEPARATOR . ListTable::IDS, (string) $source->id);
            $link = $ctrl->getLinkTarget($gui, 'rereadSource');
            $ctrl->setParameter($gui, SourcesGui::NS . \ILIAS\UI\URLBuilder::SEPARATOR . ListTable::IDS, null);
            $html .= $DIC->ui()->renderer()->render($factory->messageBox()->info(
                htmlspecialchars(sprintf($plugin->txt('src_file_changed'), $source->title), ENT_QUOTES)
            )->withButtons([$factory->button()->standard($plugin->txt('src_reread'), $link)]));
        }
        return $html;
    }

    /** Old numbers can be cleaned if at least one source is no text file. */
    private function canClean(): bool
    {
        foreach ($this->repo->getByEntry($this->entryId) as $source) {
            if (!\SchoolAdministration\Modules\TrainerConsultationDay\Data\OldNumbers::isTextFile($source->title)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Saves the list: the column of every field of the active template ('' =
     * none) and "one letter per"; fields of other templates stay saved.
     * Everything that depends on it follows (see store()).
     *
     * @param list<string> $header
     * @param list<array{name: string, key: string, in_block: bool}> $fields
     */
    private function save(array $header, array $fields): string
    {
        [$map, $group, $twice] = $this->posted($header, $fields);
        if ($twice !== []) {
            $this->message('info', $this->e(implode(' ', $twice)), true);
        }
        return $this->store($header, $fields, $map, $group, false, 0);
    }

    /**
     * Live preview: the choices of the form are kept as a draft (session)
     * and shown with status and letter preview, nothing is saved.
     */
    private function preview(array $header, array $fields): string
    {
        [$map, $group, $twice] = $this->posted($header, $fields);
        MappingDraft::set($this->entryId, $map, $group, $twice);
        $this->dic->ctrl()->setParameter($this->gui, MappingDraft::PARAM, 1);
        $this->redirect('mapping');
    }

    /**
     * Choices of the form: field key => column ('' = none), "one letter
     * per" and notes about columns chosen twice.
     *
     * @return array{0: array<string, string>, 1: ?string, 2: list<string>}
     */
    private function posted(array $header, array $fields): array
    {
        $post = $this->dic->http()->wrapper()->post();
        $toString = $this->dic->refinery()->kindlyTo()->string();
        $names = [PlaceholderMapping::EMAIL => $this->txt('map_fixed_email')];
        $map = [PlaceholderMapping::EMAIL => ''];
        foreach (self::assignable($fields) as $f) {
            $names[$f['key']] = $f['name'];
            $map[$f['key']] = '';
        }
        $twice = [];
        foreach ($header as $index => $column) {
            $key = $post->has(self::POST_COLUMN . $index) ? $post->retrieve(self::POST_COLUMN . $index, $toString) : '';
            if (!isset($map[$key])) {
                continue;
            }
            if ($map[$key] !== '') {
                $twice[] = sprintf($this->txt('map_twice'), $names[$key], $map[$key], $column);
                continue;
            }
            $map[$key] = $column;
        }
        // fields filled by the plugin: automatic again (an older explicit column is dropped)
        foreach ($fields as $f) {
            if (PlaceholderMapping::hasAutomatic($f['name'])) {
                $map[$f['key']] = '';
            }
        }
        $map = PlaceholderMapping::shareEmail($map, self::emailKeys($fields));
        $group = $post->has(self::POST_GROUP) ? $post->retrieve(self::POST_GROUP, $toString) : '';
        return [$map, in_array($group, $header, true) ? $group : null, $twice];
    }

    /**
     * Saves the suggestions for fields without a saved choice (saved choices
     * never change), so letters work without opening the field mapping:
     * after reading data and after changing the template. What a fitting
     * school-wide pattern of the administration fixes (also "E-Mail
     * (Versand)" and "one letter per") is taken from it, never guessed;
     * only the rest is suggested. Existing access is not touched here
     * (that needs the confirmation of the field mapping).
     *
     * @return int number of fields saved
     */
    public function applySuggestionsQuietly(): int
    {
        try {
            $header = $this->repo->getReferenceHeader($this->entryId);
            $fields = $header === null ? [] : $this->templateFields();
            if ($header === null || is_string($fields)) {
                return 0;
            }
            $saved = $this->maps->get($this->entryId);
            $fixed = 0;
            $pattern = MappingPattern::pick($this->patterns()->getSchool(), $header);
            if ($pattern !== null) {
                $fromPattern = $pattern->fixedFor($saved['map'], $saved['group'], $header);
                if ($fromPattern['map'] !== [] || $fromPattern['group'] !== null) {
                    $this->maps->save($this->entryId, $fromPattern['map'], $fromPattern['group'] ?? $saved['group']);
                    $fixed = count($fromPattern['map']);
                    $saved = $this->maps->get($this->entryId);
                }
            }
            $mapping = new PlaceholderMapping($header, $saved['map'], $saved['group']);
            [, $samples] = $this->examples($header);
            [$assigned, $suggested] = self::byColumn($mapping, $header, $fields, $samples);
            $map = [];
            foreach (array_keys($suggested) as $column) {
                $map[$assigned[$column]] = (string) $column;
            }
            $map = PlaceholderMapping::shareEmail($map, array_values(array_filter(
                self::emailKeys($fields),
                static fn(string $key) => !$mapping->isSaved($key)
            )));
            if ($map === []) {
                if ($fixed > 0) {
                    $this->saveRoles($header, $fields);
                }
                return $fixed;
            }
            $this->maps->save($this->entryId, $map, $mapping->groupColumn());
            $this->saveRoles($header, $fields);
            return $fixed + count($map);
        } catch (\Throwable $e) {
            $this->dic->logger()->root()->warning('xsa field mapping suggestions: ' . $e->getMessage());
            return 0;
        }
    }

    /** "Save" in the confirmation: the mapping comes back as JSON and is checked again. */
    private function confirmSave(array $header, array $fields): string
    {
        $post = $this->dic->http()->wrapper()->post();
        $toString = $this->dic->refinery()->kindlyTo()->string();
        $json = $post->has(self::POST_PENDING) ? $post->retrieve(self::POST_PENDING, $toString) : '';
        $cleaned = $post->has(self::POST_CLEANED) ? (int) $post->retrieve(self::POST_CLEANED, $toString) : 0;
        $data = json_decode($json, true);
        if (!is_array($data) || !is_array($data['map'] ?? null)) {
            $this->redirect('mapping');
        }
        $allowed = [PlaceholderMapping::EMAIL => true];
        foreach (self::assignable($fields) as $f) {
            $allowed[$f['key']] = true;
        }
        $map = [];
        foreach ($data['map'] as $key => $column) {
            $column = is_string($column) ? $column : '';
            if (isset($allowed[(string) $key])) {
                $map[(string) $key] = in_array($column, $header, true) ? $column : '';
            }
        }
        $group = is_string($data['group'] ?? null) && in_array($data['group'], $header, true) ? $data['group'] : null;
        return $this->store($header, $fields, $map, $group, true, max(0, $cleaned));
    }

    /**
     * Saves the mapping and brings everything that depends on it up to
     * date: old numbers cleaned, column roles, plausibility check, access
     * (codes or accounts) of new letters, safe fields of existing access.
     * If existing accounts or codes would change, the teacher confirms
     * first; until then the saved mapping stays as it was (showing the
     * letters would otherwise create access for the new letters).
     *
     * @param list<string> $header
     * @param list<array{name: string, key: string, in_block: bool}> $fields
     * @param array<string, string> $map field key => column
     */
    private function store(array $header, array $fields, array $map, ?string $group, bool $confirmed, int $cleaned): string
    {
        $db = $this->dic->database();
        $entry = $this->gui->getEntry();
        $cleaned += $this->repo->cleanOldNumbers($this->entryId);
        $roles = new EntryMappingRepository($db);
        $before = $this->maps->get($this->entryId);
        $rolesBefore = $roles->get($this->entryId);

        $this->maps->save($this->entryId, $map, $group);
        $this->saveRoles($header, $fields);
        $recipients = (new AutoCodes($db))->recipients($this->entryId);
        $refresh = new AccessRefresh($db);
        $plan = $refresh->planFor($entry, $recipients);

        if (!$confirmed && AccessRefresh::needsConfirmation($plan)) {
            $this->maps->replace($this->entryId, $before['map'], $before['group']);
            if ($rolesBefore === null) {
                $roles->delete($this->entryId);
            } else {
                $roles->save($this->entryId, $header, EntryMappingRepository::forHeader($rolesBefore, $header));
            }
            return $this->confirmation($map, $group, $plan, $cleaned);
        }

        MappingDraft::clear($this->entryId);
        $updated = $refresh->apply($this->entryId, $plan);
        (new PlausibilityService($db, $this->dic->resourceStorage()))->check($this->entryId);
        $new = AutoAccess::runQuietly($entry, $recipients);

        $hints = 0;
        $checks = new \SchoolAdministration\Modules\TrainerConsultationDay\Data\CheckRepository($db);
        foreach ($this->repo->getByEntry($this->entryId) as $source) {
            $status = $checks->getStatus($source->id);
            $hints += $status['errors'] + $status['warnings'];
        }
        $summary = [sprintf($this->txt('map_saved_letters'), count($recipients)), sprintf($this->txt('map_saved_hints'), $hints)];
        if ($updated > 0) {
            $summary[] = sprintf($this->txt('map_saved_access_updated'), $updated);
        }
        if ($new > 0) {
            $summary[] = sprintf($this->txt('map_saved_access_new'), $new);
        } elseif ($this->usesAccounts() && $plan['new'] > 0) {
            // accounts are created only with "Aktualisieren" in step 3
            $summary[] = sprintf($this->txt('map_confirm_new_accounts'), $plan['new']);
        }
        if ($plan['used'] > 0) {
            $summary[] = sprintf($this->txt('map_saved_access_used'), $plan['used']);
        }
        if ($plan['orphan'] !== []) {
            $summary[] = sprintf($this->txt('map_saved_access_orphan'), count($plan['orphan']));
        }
        if ($cleaned > 0) {
            $summary[] = sprintf($this->txt('map_saved_cleaned'), $cleaned);
        }
        $this->message('success', $this->e($this->txt('map_saved') . ' ' . implode(', ', $summary) . '.'), true);
        $this->redirect('mapping');
    }

    /** Internal column roles (class, company, e-mail, ...) used by recipients and bookings. */
    private function saveRoles(array $header, array $fields): void
    {
        $names = array_map(static fn(array $f) => $f['name'], self::assignable($fields));
        $mapping = $this->repo->getPlaceholderMapping($this->entryId);
        (new EntryMappingRepository($this->dic->database()))->save($this->entryId, $header, $mapping->roles($mapping->effective($names)));
    }

    /**
     * Core confirmation before existing accounts or codes change: what
     * changes, what stays (used access), which access has no letter any more.
     *
     * @param array<string, string> $map
     */
    private function confirmation(array $map, ?string $group, array $plan, int $cleaned): string
    {
        $ctrl = $this->dic->ctrl();
        $lines = [];
        if ($plan['email'] !== []) {
            $lines[] = sprintf($this->txt('map_confirm_email'), count($plan['email']));
        }
        if ($plan['company'] !== []) {
            $lines[] = sprintf($this->txt('map_confirm_company'), count($plan['company']));
        }
        if ($plan['label'] !== []) {
            $lines[] = sprintf($this->txt('map_confirm_label'), count($plan['label']));
        }
        if ($plan['used'] > 0) {
            $lines[] = sprintf($this->txt('map_confirm_used'), $plan['used']);
        }
        if ($plan['orphan'] !== []) {
            $lines[] = sprintf($this->txt('map_confirm_orphan'), count($plan['orphan']));
        }
        if ($plan['new'] > 0) {
            $lines[] = sprintf($this->txt($this->usesAccounts() ? 'map_confirm_new_accounts' : 'map_confirm_new'), $plan['new']);
        }
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($ctrl->getFormAction($this->gui, 'confirmMapping'));
        $confirm->setHeaderText($this->e($this->txt('map_confirm_intro')) . '<br>' . implode('<br>', array_map(fn(string $l) => $this->e($l), $lines)));
        $confirm->setConfirm($this->txt('map_save'), 'confirmMapping');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'mapping');
        $details = [];
        foreach (array_merge($plan['email'], $plan['company'], $plan['label']) as $c) {
            $details[] = sprintf($this->txt('map_confirm_change'), $c['old'] !== '' ? $c['old'] : '–', $c['new']);
        }
        foreach ($plan['orphan'] as $key) {
            $details[] = sprintf($this->txt('map_confirm_orphan_item'), $key);
        }
        foreach (array_slice($details, 0, self::CONFIRM_LINES) as $i => $text) {
            $confirm->addItem('xsa_line[]', (string) $i, $this->e($text));
        }
        if (count($details) > self::CONFIRM_LINES) {
            $confirm->addItem('xsa_line[]', 'more', $this->e(sprintf($this->txt('map_confirm_more'), count($details) - self::CONFIRM_LINES)));
        }
        $confirm->addHiddenItem(self::POST_PENDING, json_encode(['map' => $map, 'group' => $group], JSON_THROW_ON_ERROR));
        $confirm->addHiddenItem(self::POST_CLEANED, (string) $cleaned);
        return $confirm->getHTML();
    }

    /**
     * Closed section "Automatically filled fields": per field the merge field
     * name for Word, the English alias, an invented example and when it is
     * filled; below the repeating block and the access fields.
     */
    private function renderAutomatic(): string
    {
        $column = $this->dic->ui()->factory()->table()->column();
        $records = [];
        foreach (Placeholders::offered() as $field) {
            $info = Placeholders::FIELDS[$field];
            $notes = [];
            if (($info['mode'] ?? null) !== null) {
                $notes[] = $this->txt($info['mode'] === Placeholders::ACCOUNTS ? 'ph_note_accounts' : 'ph_note_codes');
            }
            if ($info['multiline'] ?? false) {
                $notes[] = $this->txt('ph_note_multiline');
            }
            $records[] = [
                'id' => $field,
                'data' => [
                    'field' => ListTable::text('«' . $field . '»'),
                    'en' => ListTable::text('«' . $info['en'] . '»'),
                    'example' => ListTable::multiline(str_replace(Placeholders::LINE_BREAK, "\n", $info['example'])),
                    'notes' => ListTable::text(implode(' ', $notes)),
                ],
            ];
        }
        $table = (new ListTable('xsa_tcd_auto_fields', $this->txt('map_system'), [
            'field' => $column->text($this->txt('ph_col_field'))->withIsSortable(false),
            'en' => $column->text($this->txt('ph_col_en'))->withIsSortable(false),
            'example' => $column->text($this->txt('ph_col_example'))->withIsSortable(false),
            'notes' => $column->text($this->txt('ph_col_notes'))->withIsSortable(false),
        ], $records))->render();
        $accordion = new \ilAccordionGUI();
        $accordion->setId('xsa_auto_' . $this->entryId);
        $accordion->setBehaviour(\ilAccordionGUI::ALL_CLOSED);
        $accordion->addItem(
            $this->txt('map_system'),
            '<p>' . $this->e($this->txt('ph_fields_info')) . '</p>' . $table
            . '<p>' . $this->e(sprintf($this->txt('ph_block_info'), '[' . XmlTemplate::BLOCK_START . '] … [' . XmlTemplate::BLOCK_END . ']')) . '</p>'
            . '<p>' . $this->e($this->txt('ph_accounts_info')) . '</p>'
            . '<p>' . $this->e($this->txt('ph_codes_info')) . '</p>'
        );
        return $accordion->getHTML();
    }

    // ---------------------------------------------------------------------
    // Patterns
    // ---------------------------------------------------------------------

    /**
     * Toolbar: "Load pattern" (fitting patterns first, the default marked)
     * and "Save as pattern".
     *
     * @param list<MappingPattern> $patterns
     * @param list<string> $header
     */
    private function toolbar(array $patterns, array $header): void
    {
        $toolbar = $this->dic->toolbar();
        if ($patterns !== []) {
            usort($patterns, static fn(MappingPattern $a, MappingPattern $b) => [!$a->fits($header), !$a->isDefault, $a->title] <=> [!$b->fits($header), !$b->isDefault, $b->title]);
            $items = array_map(
                fn(MappingPattern $p) => $this->ui->button()->shy($this->patternLabel($p, $header), $this->patternLink('loadPattern', $p->id)),
                $patterns
            );
            $toolbar->addComponent($this->ui->dropdown()->standard($items)->withLabel($this->txt('map_pattern_load')));
        }
        $toolbar->addComponent($this->ui->button()->standard($this->txt('map_pattern_save'), $this->dic->ctrl()->getLinkTarget($this->gui, 'addPattern')));
    }

    /** "Name (Standard, school-wide)" */
    private function patternLabel(MappingPattern $p, array $header): string
    {
        $marks = [];
        if ($p->isDefault) {
            $marks[] = $this->txt('map_pattern_default');
        }
        $marks[] = $this->txt($p->school ? 'map_pattern_school' : 'map_pattern_own');
        if (!$p->fits($header)) {
            $marks[] = $this->txt('map_pattern_other_columns');
        }
        return $p->title . ' (' . implode(', ', $marks) . ')';
    }

    /**
     * Which pattern the saved mapping is ("Pattern: X" or "Own mapping"),
     * and a suggestion if a fitting pattern (the default first) is not used.
     *
     * @param list<MappingPattern> $patterns
     * @param list<string> $header
     */
    private function renderState(array $header, array $patterns, ?MappingPattern $loaded): string
    {
        $html = '';
        if ($loaded !== null) {
            $html .= $this->render($this->ui->messageBox()->info($this->e(sprintf($this->txt('map_pattern_loaded'), $loaded->title))));
        }
        $saved = $this->maps->get($this->entryId);
        $current = $saved['map'] === [] ? null
            : MappingPattern::findDuplicate($patterns, MappingPattern::hashOf(PlaceholderMapRepository::toPatternMap($saved)));
        $html .= '<p><strong>' . $this->e($current !== null
            ? sprintf($this->txt('map_pattern_in_use'), $current->title)
            : $this->txt('map_pattern_own_mapping')) . '</strong></p>';
        if ($current === null && $loaded === null) {
            $fitting = array_values(array_filter($patterns, static fn(MappingPattern $p) => $p->fits($header)));
            if ($fitting !== []) {
                $buttons = array_map(
                    fn(MappingPattern $p) => $this->ui->button()->standard(
                        sprintf($this->txt('map_pattern_use'), $p->title),
                        $this->patternLink('loadPattern', $p->id)
                    ),
                    array_slice($fitting, 0, 3)
                );
                $html .= $this->render($this->ui->messageBox()->info($this->e($this->txt('map_pattern_fits')))->withButtons($buttons));
            }
        }
        return $html;
    }

    /**
     * Patterns the user can load; own ones can be renamed, own private ones deleted.
     *
     * @param list<MappingPattern> $patterns
     * @param list<string> $header
     */
    private function renderPatterns(array $patterns, array $header): string
    {
        if ($patterns === []) {
            return '';
        }
        $records = [];
        foreach ($patterns as $p) {
            $own = $p->owner === $this->userId();
            $disabled = [];
            if (!$own) {
                $disabled[] = 'edit';
            }
            if (!$own || $p->school) {
                $disabled[] = 'delete';
            }
            $records[] = [
                'id' => (string) $p->id,
                'data' => [
                    'title' => ListTable::text($p->title),
                    'kind' => ListTable::text($this->txt($p->school ? 'map_pattern_school' : 'map_pattern_own')),
                    'default' => $p->isDefault,
                    'fits' => $p->fits($header),
                ],
                'disabled' => $disabled,
            ];
        }
        $column = $this->ui->table()->column();
        $lng = $this->dic->language();
        $ctrl = $this->dic->ctrl();
        return '<p>' . $this->e($this->txt('map_patterns_info')) . '</p>'
            . (new ListTable('xsa_tcd_patterns', $this->txt('map_patterns'), [
                'title' => $column->text($lng->txt('title')),
                'kind' => $column->text($this->txt('map_pattern_kind')),
                'default' => $column->boolean($this->txt('map_pattern_default'), $lng->txt('yes'), $lng->txt('no')),
                'fits' => $column->boolean($this->txt('map_pattern_fits_columns'), $lng->txt('yes'), $lng->txt('no')),
            ], $records))
            ->withRowAction('load', $this->txt('map_pattern_load'), $ctrl->getLinkTarget($this->gui, 'loadPattern'), self::NS)
            ->withRowAction('edit', $lng->txt('edit'), $ctrl->getLinkTarget($this->gui, 'editPattern'), self::NS)
            ->withRowAction('delete', $lng->txt('delete'), $ctrl->getLinkTarget($this->gui, 'confirmDeletePattern'), self::NS)
            ->render();
    }

    /** Fills the table (and the grouping) with a pattern; nothing is saved until "Save". */
    private function load(array $header, array $fields): string
    {
        $pattern = $this->visiblePattern();
        return $this->show($header, $fields, $pattern->toSaved(), $pattern);
    }

    /** Name and "school-wide"; for a new pattern or to edit an own one. */
    private function patternForm(?MappingPattern $pattern = null): StandardForm
    {
        $field = $this->ui->input()->field();
        $ctrl = $this->dic->ctrl();
        if ($pattern !== null) {
            $ctrl->setParameter($this->gui, self::PARAM_PATTERN, $pattern->id);
        }
        $action = $ctrl->getFormAction($this->gui, $pattern === null ? 'savePattern' : 'updatePattern');
        $ctrl->setParameter($this->gui, self::PARAM_PATTERN, null);
        $title = $field->text($this->dic->language()->txt('title'), $this->txt('map_pattern_title_info'))
            ->withRequired(true)
            ->withMaxLength(255);
        $school = $field->checkbox($this->txt('map_pattern_school_option'), $this->txt('map_pattern_school_info'));
        if ($pattern !== null) {
            $title = $title->withValue($pattern->title);
            $school = $school->withValue($pattern->school);
        }
        return $this->ui->input()->container()->form()->standard($action, [
            'pattern' => $field->section(
                ['title' => $title, 'school' => $school],
                $this->txt($pattern === null ? 'map_pattern_save' : 'map_pattern_edit'),
                $this->txt($pattern === null ? 'map_pattern_save_info' : 'map_pattern_edit_info')
            ),
        ]);
    }

    /** Stores the saved mapping of the entry as pattern, unless an identical one exists. */
    private function savePattern(): string
    {
        $form = $this->patternForm()->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->render($form);
        }
        $saved = $this->maps->get($this->entryId);
        $map = PlaceholderMapRepository::toPatternMap($saved);
        if ($saved['map'] === []) {
            $this->message('failure', $this->txt('map_pattern_nothing'), true);
            $this->redirect('mapping');
        }
        $duplicate = $this->patterns()->findDuplicate(MappingPattern::hashOf($map), $this->userId());
        if ($duplicate !== null) {
            return $this->renderDuplicate($duplicate);
        }
        $this->patterns()->create(
            trim((string) $data['pattern']['title']),
            $this->userId(),
            (bool) ($data['pattern']['school'] ?? false),
            $map
        );
        $this->message('success', $this->txt('map_pattern_saved'), true);
        $this->redirect('mapping');
    }

    /** "An identical pattern exists: X", with "Use it" and, for an own private one, "Make school-wide". */
    private function renderDuplicate(MappingPattern $duplicate): string
    {
        $buttons = [$this->ui->button()->standard(sprintf($this->txt('map_pattern_use'), $duplicate->title), $this->patternLink('loadPattern', $duplicate->id))];
        if ($duplicate->owner === $this->userId() && !$duplicate->school) {
            $buttons[] = $this->ui->button()->standard($this->txt('map_pattern_make_school'), $this->patternLink('makePatternSchool', $duplicate->id));
        }
        $buttons[] = $this->ui->button()->standard($this->dic->language()->txt('back'), $this->dic->ctrl()->getLinkTarget($this->gui, 'mapping'));
        return $this->render($this->ui->messageBox()->info($this->e(sprintf($this->txt('map_pattern_duplicate'), $duplicate->title)))->withButtons($buttons));
    }

    private function updatePattern(): string
    {
        $pattern = $this->ownPattern();
        $form = $this->patternForm($pattern)->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->render($form);
        }
        $school = (bool) ($data['pattern']['school'] ?? false);
        if ($school && !$pattern->school && ($error = $this->schoolDuplicate($pattern)) !== null) {
            return $error;
        }
        $pattern->title = trim((string) $data['pattern']['title']);
        $pattern->school = $school;
        $pattern->isDefault = $pattern->isDefault && $school;
        $this->patterns()->update($pattern);
        $this->message('success', $this->dic->language()->txt('msg_obj_modified'), true);
        $this->redirect('mapping');
    }

    private function makeSchool(): string
    {
        $pattern = $this->ownPattern();
        if (($error = $this->schoolDuplicate($pattern)) !== null) {
            return $error;
        }
        $pattern->school = true;
        $this->patterns()->update($pattern);
        $this->message('success', $this->txt('map_pattern_now_school'), true);
        $this->redirect('mapping');
    }

    /** Message if another school-wide pattern has the same mapping, else null. */
    private function schoolDuplicate(MappingPattern $pattern): ?string
    {
        $duplicate = MappingPattern::findDuplicate($this->patterns()->getSchool(), $pattern->hash(), $pattern->id);
        return $duplicate === null ? null : $this->renderDuplicate($duplicate);
    }

    private function confirmDelete(): string
    {
        $pattern = $this->ownPattern();
        if ($pattern->school) {
            $this->message('failure', $this->txt('map_pattern_school_no_delete'), true);
            $this->redirect('mapping');
        }
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->dic->ctrl()->getFormAction($this->gui, 'deletePattern'));
        $confirm->setHeaderText($this->txt('map_pattern_confirm_delete'));
        $confirm->addItem(self::PARAM_PATTERN, (string) $pattern->id, $pattern->title);
        $confirm->setConfirm($this->dic->language()->txt('delete'), 'deletePattern');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'mapping');
        return $confirm->getHTML();
    }

    private function deletePattern(): string
    {
        $pattern = $this->ownPattern();
        if ($pattern->school) {
            $this->message('failure', $this->txt('map_pattern_school_no_delete'), true);
        } else {
            $this->patterns()->delete($pattern->id);
            $this->message('success', $this->txt('map_pattern_deleted'), true);
        }
        $this->redirect('mapping');
    }

    /** Pattern from a row action, the query or the confirmation form, if the user may see it. */
    private function visiblePattern(): MappingPattern
    {
        $id = ListTable::getRequestedId(self::NS);
        $query = $this->dic->http()->wrapper()->query();
        $post = $this->dic->http()->wrapper()->post();
        $toInt = $this->dic->refinery()->kindlyTo()->int();
        if ($id === 0 && $query->has(self::PARAM_PATTERN)) {
            $id = $query->retrieve(self::PARAM_PATTERN, $toInt);
        }
        if ($id === 0 && $post->has(self::PARAM_PATTERN)) {
            $id = (int) $post->retrieve(self::PARAM_PATTERN, $this->dic->refinery()->custom()->transformation(static fn($v) => is_array($v) ? reset($v) : $v));
        }
        $pattern = $this->patterns()->get($id);
        if ($pattern === null || (!$pattern->school && $pattern->owner !== $this->userId())) {
            $this->message('failure', $this->txt('map_pattern_not_found'), true);
            $this->redirect('mapping');
        }
        return $pattern;
    }

    /** A pattern of the current user. */
    private function ownPattern(): MappingPattern
    {
        $pattern = $this->visiblePattern();
        if ($pattern->owner !== $this->userId()) {
            $this->message('failure', $this->txt('map_pattern_not_own'), true);
            $this->redirect('mapping');
        }
        return $pattern;
    }

    private function patternLink(string $command, int $id): string
    {
        $ctrl = $this->dic->ctrl();
        $ctrl->setParameter($this->gui, self::PARAM_PATTERN, $id);
        $link = $ctrl->getLinkTarget($this->gui, $command);
        $ctrl->setParameter($this->gui, self::PARAM_PATTERN, null);
        return $link;
    }

    private function patterns(): MappingPatternRepository
    {
        return new MappingPatternRepository($this->dic->database());
    }

    private function userId(): int
    {
        return $this->dic->user()->getId();
    }

    private function message(string $type, string $text, bool $keep = false): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $text, $keep);
    }

    private function redirect(string $command): never
    {
        $this->dic->ctrl()->redirect($this->gui, $command);
        exit;
    }

    private function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }

    private function usesAccounts(): bool
    {
        return (new \SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository($this->dic->database()))
            ->get($this->entryId)->usesAccounts();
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
