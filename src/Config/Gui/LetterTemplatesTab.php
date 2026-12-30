<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\LetterTemplateRepository;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Module sub tab "Letter templates" (Modules › <module>): the school's
 * templates of one module and its default. Entries of the module offer
 * them; teachers may choose another one or upload their own.
 */
final class LetterTemplatesTab extends ConfigTab
{
    private const PARAM_ID = 'template_id';
    /** Namespace of the table's row action parameters. */
    private const NS = 'xsa_tpl';

    public function __construct(
        \ilSchoolAdministrationConfigGUI $gui,
        \ilSchoolAdministrationPlugin $plugin,
        private readonly string $module,
        /** false: every template belongs to one use (e.g. Absentismus steps), no default */
        private readonly bool $withDefault = true,
        /** @var (\Closure(): array<int, string>)|null template id => where it is used (column "Used in") */
        private readonly ?\Closure $usage = null
    ) {
        parent::__construct($gui, $plugin);
    }

    /** Unique per module (no "_": commands are "<tab id>_<action>"). */
    public function getId(): string
    {
        return 'templates' . str_replace('_', '', $this->module);
    }

    public function getLangKey(): string
    {
        return 'cfg_tab_templates';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'add' => $this->add(),
            'save' => $this->save(),
            'download' => $this->download(),
            'confirmDelete' => $this->confirmDelete(),
            'delete' => $this->delete(),
            'makeDefault' => $this->withDefault ? $this->makeDefault() : $this->show(),
            'pick' => $this->pickForm()->getHTML(),
            'savePick' => $this->savePick(),
            'refresh' => $this->refresh(),
            default => $this->show(),
        };
    }

    private function show(): string
    {
        $html = Intro::html($this->plugin, $this->moduleKey('cfg_templates_info'))
            . $this->render([
                $this->ui->button()->primary($this->txt('cfg_templates_upload'), $this->link('add')),
                $this->ui->button()->standard($this->txt('cfg_templates_pick'), $this->link('pick')),
            ]);

        $templates = $this->repo()->getAll();
        if ($templates === []) {
            return $html . $this->info($this->txt('cfg_templates_none'));
        }
        $column = $this->ui->table()->column();
        $default = $this->repo()->defaultId();
        $source = new \SchoolAdministration\Config\IliasTemplateSource($this->dic);
        $usage = $this->usage !== null ? ($this->usage)() : null;
        $records = [];
        foreach ($templates as $t) {
            $fromIlias = $t['src_ref_id'] > 0;
            $sourceText = $this->txt('cfg_templates_source_upload');
            if ($fromIlias) {
                $sourceText = sprintf($this->txt('cfg_templates_source_ilias'), \ilObject::_lookupTitle(\ilObject::_lookupObjId($t['src_ref_id'])));
                $version = $source->currentVersion($t['src_ref_id']);
                $sourceText .= ' – ' . $this->txt($version === null ? 'cfg_templates_source_gone'
                    : ($version > $t['src_version'] ? 'cfg_templates_source_newer' : 'cfg_templates_source_current'));
            }
            $created = (new \DateTimeImmutable())->setTimestamp(max(0, $t['created']));
            $records[] = [
                'id' => (string) $t['id'],
                'data' => [
                    'title' => ListTable::text($t['title']),
                    'file' => ListTable::text($t['file_name']),
                    'created' => $created,
                    'default' => ListTable::text($t['id'] === $default ? '✓' : ''),
                ],
                'sort' => ['title' => $t['title'], 'file' => $t['file_name'], 'default' => $t['id'] === $default ? '0' : '1'],
                'disabled' => array_merge($t['id'] === $default ? ['makeDefault'] : [], $fromIlias ? [] : ['refresh']),
            ];
            $records[array_key_last($records)]['data']['source'] = ListTable::text($sourceText);
            if ($usage !== null) {
                $records[array_key_last($records)]['data']['usage'] = ListTable::text($usage[$t['id']] ?? $this->txt('cfg_templates_unused'));
            }
            if (!$this->withDefault) {
                unset($records[array_key_last($records)]['data']['default']);
                $records[array_key_last($records)]['disabled'] = $fromIlias ? [] : ['refresh'];
            }
        }
        $columns = [
            'title' => $column->text($this->lng('title')),
            'file' => $column->text($this->txt('cfg_templates_file_name')),
            'created' => $column->date($this->txt('cfg_templates_created'), $this->dic->user()->getDateTimeFormat()),
            'source' => $column->text($this->txt('cfg_templates_source')),
        ];
        if ($usage !== null) {
            $columns['usage'] = $column->text($this->txt('cfg_templates_usage'));
        }
        if ($this->withDefault) {
            $columns['default'] = $column->text($this->txt('cfg_templates_default'));
        }
        $table = new ListTable('xsa_templates', $this->txt('cfg_tab_templates'), $columns, $records);
        if ($this->withDefault) {
            $table = $table->withRowAction('makeDefault', $this->txt('cfg_templates_make_default'), $this->link('makeDefault'), self::NS);
        }
        $table = $table
            ->withRowAction('refresh', $this->txt('cfg_templates_refresh'), $this->link('refresh'), self::NS)
            ->withRowAction('download', $this->lng('download'), $this->link('download'), self::NS)
            ->withRowAction('delete', $this->lng('delete'), $this->link('confirmDelete'), self::NS);
        return $html . $table->render();
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        return $this->form([
            'template' => $field->section([
                'title' => $field->text($this->lng('title'), $this->txt($this->moduleKey('cfg_templates_title_info')))
                    ->withRequired(true)
                    ->withMaxLength(255),
                'file' => $field->file(new \ilSchoolAdministrationUploadHandlerGUI(), $this->txt('cfg_templates_file'), $this->txt($this->moduleKey('cfg_templates_file_info')))
                    ->withAcceptedMimeTypes(LetterTemplateRepository::MIME_TYPES)
                    ->withMaxFiles(1)
                    ->withRequired(true),
            ], $this->txt('cfg_templates_upload')),
        ]);
    }

    private function add(): string
    {
        return $this->render($this->buildForm())
            . $this->render($this->ui->button()->standard($this->lng('cancel'), $this->link('show')));
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        $files = $this->files();
        $rid = (string) (array_values((array) ($data['template']['file'] ?? []))[0] ?? '');
        $fileName = $files->exists($rid) ? $files->getFileName($rid) : '';
        if ($fileName === '' || !LetterTemplateRepository::isAllowedFileName($fileName)) {
            $files->remove($rid);
            $this->failure($this->txt('cfg_templates_invalid'));
            return $this->render($this->buildForm());
        }
        $repo = $this->repo();
        $hadDefault = !$this->withDefault || $repo->defaultId() > 0;
        $id = $repo->add(trim((string) $data['template']['title']), $rid, $fileName, $this->dic->user()->getId());
        if (!$hadDefault) {
            // the first template becomes the default
            $repo->setDefault($id);
        }
        $this->success($hadDefault ? 'cfg_templates_saved' : 'cfg_templates_saved_default');
        $this->redirect('show');
    }

    // ---------------------------------------------------------------------
    // Template from an ILIAS file object
    // ---------------------------------------------------------------------

    private function pickForm(): \ilPropertyFormGUI
    {
        $form = IliasFilePicker::form($this->plugin, $this->formAction('savePick'), $this->txt('cfg_templates_pick'), $this->txt('cfg_templates_pick_info'));
        $title = new \ilTextInputGUI($this->lng('title'), 'title');
        $title->setInfo($this->txt($this->moduleKey('cfg_templates_title_info')));
        $title->setRequired(true);
        $title->setMaxLength(255);
        $form->addItem($title);
        $form->addCommandButton($this->cmd('savePick'), $this->txt('cfg_templates_pick_save'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    private function savePick(): string
    {
        $form = $this->pickForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        try {
            $copy = (new \SchoolAdministration\Config\IliasTemplateSource($this->dic))->copy(IliasFilePicker::selectedRefId($form));
        } catch (\Throwable $e) {
            $this->failure($this->txt('cfg_templates_pick_failed'));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $repo = $this->repo();
        $hadDefault = !$this->withDefault || $repo->defaultId() > 0;
        $id = $repo->add(trim((string) $form->getInput('title')), $copy['rid'], $copy['file_name'], $this->dic->user()->getId(), IliasFilePicker::selectedRefId($form), $copy['version']);
        if (!$hadDefault) {
            $repo->setDefault($id);
        }
        $this->success($hadDefault ? 'cfg_templates_saved' : 'cfg_templates_saved_default');
        $this->redirect('show');
    }

    /** Copies the current version of the ILIAS file; the old copy is removed. */
    private function refresh(): string
    {
        $template = $this->requireTemplate();
        $this->dic->ui()->mainTemplate()->setOnScreenMessage(
            ...self::refreshTemplate($this->dic, $this->plugin, $this->repo(), $template)
        );
        $this->redirect('show');
    }

    /**
     * Shared with other tabs (e.g. a procedure step): returns the arguments
     * of the on-screen message.
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    public static function refreshTemplate(\ILIAS\DI\Container $dic, \ilPlugin $plugin, LetterTemplateRepository $repo, array $template): array
    {
        if ($template['src_ref_id'] <= 0) {
            return ['info', $plugin->txt('cfg_templates_refresh_upload'), true];
        }
        try {
            $copy = (new \SchoolAdministration\Config\IliasTemplateSource($dic))->copy($template['src_ref_id']);
        } catch (\Throwable $e) {
            return ['failure', $plugin->txt('cfg_templates_pick_failed'), true];
        }
        $repo->replaceFile($template['id'], $copy['rid'], $copy['file_name'], $copy['version']);
        (new ResourceFiles($dic->resourceStorage()))->remove($template['rid']);
        return ['success', sprintf($plugin->txt('cfg_templates_refreshed'), Html::e($template['title'])), true];
    }

    private function download(): string
    {
        $template = $this->requireTemplate();
        if (strtolower(pathinfo((string) $template['file_name'], PATHINFO_EXTENSION)) === 'docx') {
            // a copy without old mail merge values (real names) and author data
            \ilUtil::deliverData(
                \SchoolAdministration\Letters\TemplateCleaner::clean($this->files()->getContent($template['rid'])),
                (string) $template['file_name'],
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            );
            exit;
        }
        $this->files()->deliver($template['rid']);
        $this->redirect('show');
    }

    private function confirmDelete(): string
    {
        $template = $this->requireTemplate();
        $this->ctrl->setParameter($this->gui, self::PARAM_ID, $template['id']);
        $form = $this->ui->input()->container()->form()
            ->standard($this->formAction('delete'), [])
            ->withSubmitLabel($this->lng('delete'));
        $this->ctrl->setParameter($this->gui, self::PARAM_ID, null);
        $text = sprintf($this->txt($this->moduleKey('cfg_templates_confirm_delete')), Html::e($template['title']));
        if ($this->withDefault && $template['id'] === $this->repo()->defaultId()) {
            $next = $this->nextDefault($template['id']);
            $text = $next !== null
                ? sprintf($this->txt('cfg_templates_delete_default'), Html::e($template['title']), Html::e($next['title']))
                : sprintf($this->txt('cfg_templates_delete_last_default'), Html::e($template['title']));
        }
        return $this->render($this->ui->messageBox()->confirmation($text))
            . $this->render($form)
            . $this->render($this->ui->button()->standard($this->lng('cancel'), $this->link('show')));
    }

    private function delete(): string
    {
        $template = $this->requireTemplate();
        $repo = $this->repo();
        $wasDefault = $this->withDefault && $template['id'] === $repo->defaultId();
        $next = $wasDefault ? $this->nextDefault($template['id']) : null;
        // Objects keep their own copies, so the file can be removed.
        $this->files()->remove($template['rid']);
        $repo->delete($template['id']);
        if ($next !== null) {
            $repo->setDefault($next['id']);
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('cfg_templates_deleted_new_default'), Html::e($next['title'])), true);
        } else {
            $this->success('cfg_templates_deleted');
        }
        $this->redirect('show');
    }

    private function makeDefault(): string
    {
        $template = $this->requireTemplate();
        $this->repo()->setDefault($template['id']);
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('cfg_templates_default_set'), Html::e($template['title'])), true);
        $this->redirect('show');
    }

    /**
     * Template that becomes the default when the default is deleted: the first uploaded of the others.
     *
     * @return array{id: int, title: string, rid: string, file_name: string, created: int}|null
     */
    private function nextDefault(int $deletedId): ?array
    {
        $others = array_values(array_filter($this->repo()->getAll(), static fn(array $t) => $t['id'] !== $deletedId));
        $id = LetterTemplateRepository::chooseDefault(0, array_column($others, 'id'));
        foreach ($others as $t) {
            if ($t['id'] === $id) {
                return $t;
            }
        }
        return null;
    }

    /** @return array{id: int, title: string, rid: string, file_name: string, created: int} */
    private function requireTemplate(): array
    {
        // from a row action of the table, or from the confirmation form
        $id = ListTable::getRequestedId(self::NS);
        $query = $this->dic->http()->wrapper()->query();
        if ($id === 0 && $query->has(self::PARAM_ID)) {
            $id = $query->retrieve(self::PARAM_ID, $this->dic->refinery()->kindlyTo()->int());
        }
        $template = $this->repo()->get($id);
        if ($template === null) {
            $this->failure($this->txt('cfg_templates_not_found'), true);
            $this->redirect('show');
        }
        return $template;
    }

    private function repo(): LetterTemplateRepository
    {
        return new LetterTemplateRepository($this->dic->database(), $this->module);
    }

    private function files(): ResourceFiles
    {
        return new ResourceFiles($this->dic->resourceStorage());
    }

    /** "<key>_<module>" if the language file has a module-specific text, else "<key>". */
    private function moduleKey(string $key): string
    {
        $specific = $key . '_' . $this->module;
        $text = $this->txt($specific);
        // ILIAS returns "-<module>_<key>-" for a missing variable
        return str_starts_with($text, '-') && str_ends_with($text, $specific . '-') ? $key : $specific;
    }
}
