<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Import\StandardField;
use SchoolAdministration\Import\Table;
use SchoolAdministration\Import\TableReader;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\CheckRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\EntryMappingRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlausibilityService;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\HeaderCheck;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\Source;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Management tab "Data sources", the one place to add data: upload from
 * the computer or pick ILIAS file objects (only the ref id is stored; "Read
 * data again" reads the current version). All files must have the same
 * columns; they are merged into one data set.
 */
final class SourcesGui
{
    public const COMMANDS = [
        'sources', 'addSource', 'uploadSource', 'pickFiles', 'addFiles',
        'rereadSource', 'rereadAll', 'confirmDeleteSource', 'deleteSource', 'checkSource', 'checkAll',
    ];
    /** Post variable of the file picker (its async requests are forwarded by the entry GUI). */
    public const FILE_POSTVAR = 'file_refs';

    public const NS = 'xsa_src';
    private const SUFFIXES = ['csv', 'txt', 'xlsx', 'xls', 'ods'];

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private \ilCtrlInterface $ctrl;
    private SourceRepository $repo;
    private int $entryId;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->ctrl = $DIC->ctrl();
        $this->repo = new SourceRepository($DIC->database());
        $this->entryId = $gui->getEntry()->id;
    }

    public function execute(string $command): string
    {
        return match ($command) {
            'addSource' => $this->uploadForm()->getHTML(),
            'uploadSource' => $this->upload(),
            'pickFiles' => $this->fileForm()->getHTML(),
            'addFiles' => $this->addFiles(),
            'rereadSource' => $this->reread([$this->requireSource()]),
            'rereadAll' => $this->reread($this->repo->getByEntry($this->entryId)),
            'checkSource' => $this->check([$this->requireSource()->id]),
            'checkAll' => $this->check(null),
            'confirmDeleteSource' => $this->confirmDelete(),
            'deleteSource' => $this->delete(),
            default => $this->show(),
        };
    }

    // ---------------------------------------------------------------------
    // List
    // ---------------------------------------------------------------------

    /**
     * Step "2. Data". Empty: one box with the two ways to add a file.
     * Otherwise: toolbar, one status line, short explanation, the files,
     * "Go to 3. Access".
     */
    private function show(): string
    {
        $upload = $this->ui->button()->primary($this->txt('src_upload'), $this->link('addSource'));
        $pick = $this->ui->button()->standard($this->txt('src_pick'), $this->link('pickFiles'));
        $sources = $this->repo->getByEntry($this->entryId);
        if ($sources === []) {
            return $this->render($this->ui->messageBox()->info($this->txt('tcd_no_sources'))->withButtons([$upload, $pick]))
                . (new StepStatus($this->gui, $this->plugin))->next(2);
        }
        $toolbar = $this->dic->toolbar();
        $toolbar->addComponent($upload);
        $toolbar->addComponent($pick);
        if (array_filter($sources, static fn(Source $s) => $s->isRepositoryFile()) !== []) {
            $toolbar->addComponent($this->ui->button()->standard($this->txt('src_reread_all'), $this->link('rereadAll')));
        }

        $html = $this->renderDataState(count($sources)) . Intro::html($this->plugin, 'src_info');
        // ILIAS files changed after reading: ask, never read again automatically
        $html .= MappingGui::changedFilesHint($this->gui, $this->plugin, $this->repo->changedFiles($this->entryId));

        $reference = $sources[0]->header;
        $map = $this->repo->ensureMapping($this->entryId) ?? [];
        $warnings = [];
        $records = [];
        foreach ($sources as $source) {
            $merged = $this->repo->isMerged($source, $reference);
            if (!$merged) {
                $diff = HeaderCheck::compare($reference, $source->header);
                $warnings[] = sprintf(
                    $this->txt('src_mismatch_file'),
                    $source->title,
                    $diff['missing'] === [] ? '–' : implode(', ', $diff['missing']),
                    $diff['extra'] === [] ? '–' : implode(', ', $diff['extra'])
                );
            }
            $origin = $this->txt($source->isRepositoryFile() ? 'src_origin_repo' : 'src_origin_upload');
            if ($source->isRepositoryFile()) {
                $version = $this->fileVersion($source->fileRefId);
                $origin = ListTable::text($origin . ($version > 0 ? ' · ' . sprintf($this->txt('src_version'), $version) : ''))
                    . '<br>' . $this->render($this->ui->link()->standard(
                    $this->txt('src_open_in_ilias'),
                    \ilLink::_getStaticLink($source->fileRefId, 'file')
                ));
            } else {
                $origin = ListTable::text($origin);
            }
            $records[] = [
                'id' => (string) $source->id,
                'data' => [
                    'title' => ListTable::text($source->title),
                    'origin' => $origin,
                    'classes' => ListTable::text(implode(', ', $this->classesOf($source, $map))),
                    'rows' => $source->rowCount,
                    'read' => (new \DateTimeImmutable())->setTimestamp($source->lastRead ?: $source->created),
                    'status' => ListTable::text($this->txt($merged ? 'src_status_merged' : 'src_status_mismatch')),
                    'check' => $this->checkStatus($source),
                ],
                'sort' => ['title' => $source->title, 'origin' => $source->origin],
                'disabled' => $source->isRepositoryFile() ? [] : ['reread'],
            ];
        }
        if ($warnings !== []) {
            $html .= $this->render($this->ui->messageBox()->failure(
                $this->e($this->txt('src_mismatch')) . '<br>' . implode('<br>', array_map(fn($w) => $this->e($w), $warnings))
            ));
        }
        $column = $this->ui->table()->column();
        $table = (new ListTable('xsa_tcd_sources', $this->txt('tcd_tab_sources'), [
            'title' => $column->text($this->txt('src_file_name')),
            'origin' => $column->text($this->txt('src_origin')),
            'classes' => $column->text($this->txt('src_classes'))->withIsSortable(false),
            'rows' => $column->number($this->txt('tcd_rows')),
            'read' => $column->date($this->txt('src_last_read'), $this->dic->user()->getDateTimeFormat()),
            'status' => $column->text($this->txt('src_status'))->withIsSortable(false),
            'check' => $column->text($this->txt('chk_column'))->withIsSortable(false),
        ], $records))
            ->withRowAction('review', $this->txt('chk_review'), $this->reviewLink('review'), self::NS)
            ->withRowAction('check', $this->txt('chk_check'), $this->link('checkSource'), self::NS)
            ->withRowAction('reread', $this->txt('src_reread'), $this->link('rereadSource'), self::NS)
            ->withRowAction('delete', $this->dic->language()->txt('delete'), $this->link('confirmDeleteSource'), self::NS);
        return $html . $table->render() . (new StepStatus($this->gui, $this->plugin))->next(2);
    }

    /**
     * The one status line of step 2: "✓ 2 files, no errors" or
     * "3 errors to check ›" (to the first file with errors). Files that
     * were never checked are checked here once.
     */
    private function renderDataState(int $files): string
    {
        $service = $this->checker();
        $service->ensureChecked($this->entryId);
        $state = $service->state($this->entryId);
        if ($state['clean']) {
            return $this->render($this->ui->messageBox()->success($this->e(sprintf($this->txt($files === 1 ? 'src_state_clean_one' : 'src_state_clean'), $files))));
        }
        if ($state['errors'] === 0) {
            return $this->render($this->ui->messageBox()->info($this->render(
                $this->ui->link()->standard(sprintf($this->txt('src_state_unchecked'), $state['unchecked']), $this->link('checkAll'))
            )));
        }
        $this->ctrl->setParameter($this->gui, ReviewGui::PARAM_SOURCE, $state['first']);
        $link = $this->ctrl->getLinkTarget($this->gui, 'findings');
        $this->ctrl->setParameter($this->gui, ReviewGui::PARAM_SOURCE, null);
        // open problems never block: one info line with the link to the check
        return $this->render($this->ui->messageBox()->info($this->render(
            $this->ui->link()->standard(sprintf($this->txt($state['records'] === 1 ? 'chk_open_hint_one' : 'chk_open_hint'), $state['records']), $link)
        )));
    }

    /** Plausibility status with a link to the list of findings. */
    private function checkStatus(Source $source): string
    {
        $status = (new CheckRepository($this->dic->database()))->getStatus($source->id);
        $html = ReviewGui::statusHtml($this->plugin, $status);
        $autoFixes = count((new CheckRepository($this->dic->database()))->getAutoFixes($source->id));
        if ($autoFixes > 0) {
            $this->ctrl->setParameter($this->gui, ReviewGui::PARAM_SOURCE, $source->id);
            $html .= '<br><small>' . $this->render($this->ui->link()->standard(
                sprintf($this->txt('chk_auto_count'), $autoFixes),
                $this->ctrl->getLinkTarget($this->gui, 'autoFixes')
            )) . '</small>';
            $this->ctrl->setParameter($this->gui, ReviewGui::PARAM_SOURCE, null);
        }
        $skipped = $this->repo->countSkipped($source->id);
        foreach (['empty' => 'chk_rows_empty', 'ignored' => 'chk_rows_ignored'] as $kind => $key) {
            if ($skipped[$kind] > 0) {
                $html .= '<br><small>' . $this->e(sprintf($this->txt($key), $skipped[$kind])) . '</small>';
            }
        }
        if ($status['checked_at'] > 0) {
            $this->ctrl->setParameter($this->gui, ReviewGui::PARAM_SOURCE, $source->id);
            $html .= '<br>' . $this->render($this->ui->link()->standard($this->txt('chk_show_list'), $this->ctrl->getLinkTarget($this->gui, 'findings')));
            $this->ctrl->setParameter($this->gui, ReviewGui::PARAM_SOURCE, null);
        }
        return $html;
    }

    private function reviewLink(string $command): string
    {
        return $this->ctrl->getLinkTarget($this->gui, $command);
    }

    /** Current version number of an ILIAS file object, 0 if unknown. */
    private function fileVersion(int $refId): int
    {
        try {
            return \ilObject::_lookupType($refId, true) === 'file' ? (new \ilObjFile($refId))->getVersion() : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @param list<int>|null $sourceIds null = all */
    private function check(?array $sourceIds): string
    {
        $count = $this->checker()->check($this->entryId, $sourceIds);
        $this->message('success', sprintf($this->txt('chk_done'), $count), true);
        $this->redirect('sources');
    }

    private function checker(): PlausibilityService
    {
        return new PlausibilityService($this->dic->database(), $this->dic->resourceStorage());
    }

    /**
     * Distinct classes of a file (column mapped to "class").
     *
     * @param array<string, StandardField|null> $map
     * @return list<string>
     */
    private function classesOf(Source $source, array $map): array
    {
        $index = array_search(
            StandardField::TRAINEE_CLASS,
            EntryMappingRepository::forHeader($map, $source->header)->getColumns(),
            true
        );
        if ($index === false) {
            return [];
        }
        $classes = [];
        foreach ($this->repo->getTable($source)->rows as $row) {
            $value = trim((string) ($row[$index] ?? ''));
            if ($value !== '') {
                $classes[$value] = true;
            }
        }
        $classes = array_keys($classes);
        natcasesort($classes);
        return array_values(array_map('strval', $classes));
    }

    // ---------------------------------------------------------------------
    // Upload from the computer
    // ---------------------------------------------------------------------

    private function uploadForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('src_upload'));
        $form->setDescription($this->txt('src_upload_info'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'uploadSource'));
        $file = new \ilFileInputGUI($this->txt('tcd_file'), 'file');
        $file->setSuffixes(self::SUFFIXES);
        $file->setInfo($this->txt('tcd_file_info'));
        $file->setRequired(true);
        $form->addItem($file);
        $this->addReadOptions($form);
        $form->addCommandButton('uploadSource', $this->txt('tcd_upload'));
        $form->addCommandButton('sources', $this->dic->language()->txt('cancel'));
        return $form;
    }

    private function upload(): string
    {
        $form = $this->uploadForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $upload = $this->dic->upload();
        if (!$upload->hasBeenProcessed()) {
            $upload->process();
        }
        $result = null;
        foreach ($upload->getResults() as $candidate) {
            if ($candidate->isOK()) {
                $result = $candidate;
                break;
            }
        }
        if ($result === null) {
            $this->message('failure', $this->txt('tcd_upload_failed'));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $options = $this->readOptions($form);
        try {
            $table = $this->readFile($result->getPath(), $result->getName(), $options);
        } catch (\Throwable $e) {
            $this->message('failure', $this->txt('tcd_read_failed') . ' ' . $this->e($e->getMessage()));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $id = $this->repo->create($this->entryId, $result->getName(), $table, Source::UPLOAD, 0, $options);
        (new MappingGui($this->gui, $this->plugin))->applySuggestionsQuietly();
        $this->checker()->check($this->entryId, [$id]);
        // new data: the unused accounts are outdated, step 3 "Aktualisieren" creates them again
        $created = \SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess::markOutdatedQuietly($this->gui->getEntry());
        $this->message('success', sprintf($this->txt('tcd_upload_success'), count($table->rows)) . ' ' . $this->mergeHint($table) . $this->recreatedText($created), true);
        $this->redirect('sources');
    }

    // ---------------------------------------------------------------------
    // ILIAS file objects
    // ---------------------------------------------------------------------

    /** Public: the entry GUI forwards the async requests of the file picker. */
    public function fileForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('src_pick'));
        $form->setDescription($this->txt('src_pick_info'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'addFiles'));
        $input = new \ilRepositorySelector2InputGUI($this->txt('src_files'), self::FILE_POSTVAR, true, $form);
        $input->setInfo($this->txt('src_files_info'));
        $input->setRequired(true);
        $explorer = $input->getExplorerGUI();
        $explorer->setRootId(ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList(['root', 'cat', 'crs', 'grp', 'fold', 'file']);
        $explorer->setSelectableTypes(['file']);
        $form->addItem($input);
        $this->addReadOptions($form);
        $form->addCommandButton('addFiles', $this->txt('src_add_files'));
        $form->addCommandButton('sources', $this->dic->language()->txt('cancel'));
        return $form;
    }

    private function addFiles(): string
    {
        $form = $this->fileForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $options = $this->readOptions($form);
        $added = 0;
        $errors = [];
        $checked = [];
        foreach (array_unique(array_map('intval', (array) $form->getInput(self::FILE_POSTVAR))) as $refId) {
            try {
                [$name, $table] = $this->readFileObject($refId, $options);
                $checked[] = $this->repo->create($this->entryId, $name, $table, Source::REPOSITORY, $refId, $options);
                $added++;
            } catch (\Throwable $e) {
                $errors[] = \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId)) . ': ' . $e->getMessage();
            }
        }
        if ($checked !== []) {
            (new MappingGui($this->gui, $this->plugin))->applySuggestionsQuietly();
            $this->checker()->check($this->entryId, $checked);
            $created = \SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess::markOutdatedQuietly($this->gui->getEntry());
        }
        if ($errors !== []) {
            $this->message('failure', $this->e($this->txt('tcd_read_failed')) . '<br>' . implode('<br>', array_map(fn($x) => $this->e($x), $errors)), true);
        }
        if ($added > 0) {
            $this->message('success', sprintf($this->txt('src_files_added'), $added) . $this->recreatedText($created ?? 0), true);
        }
        $this->redirect('sources');
    }

    /** @param list<Source> $sources */
    private function reread(array $sources): string
    {
        $done = 0;
        $errors = [];
        $checked = [];
        foreach ($sources as $source) {
            if (!$source->isRepositoryFile()) {
                continue;
            }
            try {
                [, $table] = $this->readFileObject($source->fileRefId, $source->options);
                $this->repo->replaceTable($source, $table);
                $checked[] = $source->id;
                $done++;
            } catch (\Throwable $e) {
                $errors[] = $source->title . ': ' . $e->getMessage();
            }
        }
        if ($errors !== []) {
            $this->message('failure', $this->e($this->txt('tcd_read_failed')) . '<br>' . implode('<br>', array_map(fn($x) => $this->e($x), $errors)), true);
        } elseif ($done === 0) {
            $this->message('info', $this->txt('src_reread_none'), true);
        }
        if ($checked !== []) {
            // corrections stay as long as their cell still has the original value
            (new MappingGui($this->gui, $this->plugin))->applySuggestionsQuietly();
            $this->checker()->check($this->entryId, $checked);
            $created = \SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess::markOutdatedQuietly($this->gui->getEntry());
        }
        if ($done > 0) {
            $this->message('success', sprintf($this->txt('src_reread_done'), $done) . $this->recreatedText($created ?? 0), true);
        }
        $this->redirect('sources');
    }

    /**
     * Reads the current version of an ILIAS file object (read permission
     * needed); public for the plausibility check (re-read after a new version).
     *
     * @param array{sheet?: string, delimiter?: string} $options
     * @return array{0: string, 1: Table} file name and table
     */
    public function readFileObject(int $refId, array $options): array
    {
        [$name, $bytes] = $this->readFileBytes($refId);
        $tmp = tempnam(sys_get_temp_dir(), 'xsa_src');
        try {
            file_put_contents($tmp, $bytes);
            return [$name, $this->readFile($tmp, $name, $options)];
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * File name and content of the current version of an ILIAS file object.
     *
     * @return array{0: string, 1: string}
     */
    public function readFileBytes(int $refId): array
    {
        if (\ilObject::_lookupType($refId, true) !== 'file' || \ilObject::_isInTrash($refId)) {
            throw new \RuntimeException($this->txt('src_file_missing'));
        }
        if (!$this->dic->access()->checkAccess('read', '', $refId)) {
            throw new \RuntimeException($this->dic->language()->txt('permission_denied'));
        }
        $file = new \ilObjFile($refId);
        $irss = $this->dic->resourceStorage();
        $id = $irss->manage()->find($file->getResourceId());
        if ($id === null) {
            throw new \RuntimeException($this->txt('src_file_missing'));
        }
        $name = $file->getFileName() !== '' ? $file->getFileName() : $file->getTitle();
        return [$name, (string) $irss->consume()->stream($id)->getStream()->getContents()];
    }

    /** @param array{sheet?: string, delimiter?: string} $options */
    private function readFile(string $path, string $name, array $options): Table
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($extension, self::SUFFIXES, true)) {
            throw new \RuntimeException(sprintf($this->txt('src_wrong_type'), implode(', ', self::SUFFIXES)));
        }
        $sheet = trim((string) ($options['sheet'] ?? ''));
        $delimiter = (string) ($options['delimiter'] ?? '');
        $table = (new TableReader())->read(
            $path,
            $extension,
            $sheet === '' ? null : $sheet,
            $delimiter === 'tab' ? "\t" : ($delimiter === '' ? null : $delimiter)
        );
        if ($table->header === [] || $table->rows === []) {
            throw new \RuntimeException($this->txt('tcd_file_empty'));
        }
        return $table;
    }

    /** Hint after adding a file whose columns differ from the others. */
    private function mergeHint(Table $table): string
    {
        $reference = $this->repo->getReferenceHeader($this->entryId) ?? $table->header;
        return HeaderCheck::matches($reference, $table->header) ? '' : $this->txt('src_mismatch_short');
    }

    private function addReadOptions(\ilPropertyFormGUI $form): void
    {
        $sheet = new \ilTextInputGUI($this->txt('tcd_sheet'), 'sheet');
        $sheet->setInfo($this->txt('tcd_sheet_info'));
        $form->addItem($sheet);
        $delimiter = new \ilSelectInputGUI($this->txt('tcd_delimiter'), 'delimiter');
        $delimiter->setOptions(['' => $this->txt('tcd_delimiter_auto'), ';' => ';', ',' => ',', 'tab' => 'Tab', '|' => '|']);
        $delimiter->setInfo($this->txt('src_delimiter_info'));
        $form->addItem($delimiter);
    }

    /** @return array{sheet: string, delimiter: string} */
    private function readOptions(\ilPropertyFormGUI $form): array
    {
        return [
            'sheet' => trim((string) $form->getInput('sheet')),
            'delimiter' => (string) $form->getInput('delimiter'),
        ];
    }

    // ---------------------------------------------------------------------
    // Delete
    // ---------------------------------------------------------------------

    private function confirmDelete(): string
    {
        $source = $this->requireSource();
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'deleteSource'));
        $confirm->setHeaderText($this->txt('tcd_confirm_delete_source'));
        $confirm->addItem('source_id', (string) $source->id, $source->title);
        $confirm->setConfirm($this->dic->language()->txt('delete'), 'deleteSource');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'sources');
        return $confirm->getHTML();
    }

    private function delete(): string
    {
        $source = $this->requireSource();
        $this->repo->delete($source->id);
        $this->repo->ensureMapping($this->entryId);
        $this->message('success', $this->txt('tcd_source_deleted'), true);
        $this->redirect('sources');
    }

    private function requireSource(): Source
    {
        $wrapper = $this->dic->http()->wrapper();
        $id = ListTable::getRequestedId(self::NS);
        if ($id === 0 && $wrapper->post()->has('source_id')) {
            $id = $wrapper->post()->retrieve('source_id', $this->dic->refinery()->byTrying([
                $this->dic->refinery()->kindlyTo()->int(),
                $this->dic->refinery()->custom()->transformation(static fn($v) => (int) (is_array($v) ? reset($v) : $v)),
            ]));
        }
        $source = $this->repo->get($id, $this->entryId);
        if ($source === null) {
            $this->message('failure', $this->txt('tcd_source_not_found'), true);
            $this->redirect('sources');
        }
        return $source;
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function link(string $command): string
    {
        return $this->ctrl->getLinkTarget($this->gui, $command);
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

    /** Part of the one success message: accounts outdated, create them again in step 3. */
    private function recreatedText(int $deleted): string
    {
        return $deleted > 0 ? ' ' . sprintf($this->txt('src_accounts_recreated'), $deleted) : '';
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
