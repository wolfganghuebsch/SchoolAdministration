<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock;
use ILIAS\Filesystem\Stream\Streams;
use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Accounts\AccountScope;
use SchoolAdministration\Accounts\AccountService;
use SchoolAdministration\Config\LetterTemplateRepository;
use SchoolAdministration\Config\PublicLinks;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Import\StandardField;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\Trainee;
use SchoolAdministration\Letters\EmptyHint;
use SchoolAdministration\Letters\Letter;
use SchoolAdministration\Letters\LetterFile;
use SchoolAdministration\Letters\PdfConverter;
use SchoolAdministration\Letters\Placeholders;
use SchoolAdministration\Letters\TemplateMerger;
use SchoolAdministration\Letters\XmlTemplate;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\InvitationState;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\MappingDraft;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlaceholderMapping;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlaceholderMapRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\EntryTemplates;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\NeutralSalutation;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\TeamRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoCodes;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\CodeSync;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingPool;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\RegistrationCodes;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\ReminderMerge;
use SchoolAdministration\Recipients\RecipientGrouper;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Tab "Mail merge", sub tabs "Template" (one table of all templates:
 * school templates of the administration, own uploaded ones and ILIAS
 * files of the entry; exactly one is active; download, upload an edited
 * copy, link an ILIAS file, re-read, delete own ones and links) and "Preview & print"
 * (preview with the data of one recipient, "Print" for all recipients:
 * PDF via LibreOffice if the server has it, else DOCX/ODT).
 */
final class LettersGui
{
    /** Sub tab "Template": choose, download, upload, delete. */
    public const TEMPLATE_COMMANDS = [
        'template', 'selectTemplate', 'addTemplate', 'uploadTemplate', 'downloadTemplate',
        'pickTemplateFile', 'addTemplateFile', 'rereadTemplate', 'openTemplateFile',
        'confirmDeleteTemplate', 'deleteTemplate', 'fieldList',
    ];
    /** Post variable of the ILIAS file picker (its async requests are forwarded). */
    public const FILE_POSTVAR = 'tpl_file_ref';
    /** Sub tab "Preview & print". */
    public const PREVIEW_COMMANDS = [
        'letters', 'letterPreview', 'letterPreviewDoc', 'printLetters', 'printLettersDoc', 'reprintLetters',
        'confirmLockDay', 'lockDay', 'confirmUnlockDay', 'unlockDay', 'createMissingAccess',
    ];
    /** Namespace of the account table (Set up booking), its row ids are user ids. */
    public const NS_ACCOUNTS = 'xsa_acc';
    public const COMMANDS = [...self::TEMPLATE_COMMANDS, ...self::PREVIEW_COMMANDS];
    private const NS = 'xsa_tpl';
    private const PARAM_REC = 'rec';
    /** Plugin setting (administration › letter templates): name of the school, field «Schule». */
    public const SCHOOL_SETTING = 'school_name';

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private \ilCtrlInterface $ctrl;
    private EntryTemplates $templates;
    /** @var array<int, string> usr id => start password, set only after the letters were created */
    private array $pendingPasswords = [];
    /** @var list<array{key: string, usrId: int, recipient: Recipient}> per letter of the last letters() call */
    private array $letterMeta = [];

    private bool $recheck = false;
    /** Preview of the unsaved field mapping (MappingDraft): never creates access, never prints. */
    private bool $draft = false;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->ctrl = $DIC->ctrl();
        $this->templates = new EntryTemplates($gui->getEntry()->id, $DIC->database(), $DIC->resourceStorage());
    }

    public function execute(string $command): string
    {
        // a changed active template changes which columns the plausibility check looks at
        $this->recheck = in_array($command, ['selectTemplate', 'uploadTemplate', 'addTemplateFile', 'rereadTemplate', 'deleteTemplate'], true);
        $this->draft = in_array($command, ['letterPreview', 'letterPreviewDoc'], true) && MappingDraft::requested($this->gui->getEntry()->id);
        return match ($command) {
            'selectTemplate' => $this->select(),
            'addTemplate' => $this->uploadForm()->getHTML(),
            'uploadTemplate' => $this->upload(),
            'pickTemplateFile' => $this->fileForm()->getHTML(),
            'addTemplateFile' => $this->addFile(),
            'rereadTemplate' => $this->reread(),
            'openTemplateFile' => $this->openFile(),
            'downloadTemplate' => $this->download(),
            'confirmDeleteTemplate' => $this->confirmDelete(),
            'deleteTemplate' => $this->delete(),
            'fieldList' => $this->fieldList(),
            'confirmLockDay' => $this->confirmLock(),
            'createMissingAccess' => $this->createMissingAccess(),
            'lockDay' => $this->lock(),
            'confirmUnlockDay' => $this->confirmUnlock(),
            'unlockDay' => $this->unlock(),
            'letterPreview' => $this->output([$this->recipientIndex()], true, true),
            'letterPreviewDoc' => $this->output([$this->recipientIndex()], false, false),
            // printing sets start passwords: only as POST (form), never by a link
            'printLetters', 'printLettersDoc', 'reprintLetters' => $this->outdatedRedirect() ?? match ($command) {
            'printLetters' => $this->isPost() ? $this->output(null, true, false, true) : $this->redirect('letters'),
            'printLettersDoc' => $this->isPost() ? $this->output(null, false, false, true) : $this->redirect('letters'),
            'reprintLetters' => $this->output(null, PdfConverter::isAvailable(), false, true, $this->selectedAccountKeys()),
            },
            // the preview panel itself says what is missing (no template, empty fields)
            'letters' => $this->lockBox() . Intro::html($this->plugin, 'ltr_preview_info') . $this->renderPreview()
                . $this->lockButton() . (new StepStatus($this->gui, $this->plugin))->next(4),
            default => (new StepStatus($this->gui, $this->plugin))->box(4, 'template') . $this->show(),
        };
    }

    // ---------------------------------------------------------------------
    // Sub tab "Template": one list of all templates
    // ---------------------------------------------------------------------

    /**
     * One table of all templates; toolbar: upload a template, choose an
     * ILIAS file. Empty: one box with these two buttons.
     */
    private function show(): string
    {
        $upload = $this->ui->button()->primary($this->txt('ltr_upload'), $this->ctrl->getLinkTarget($this->gui, 'addTemplate'));
        $pick = $this->ui->button()->standard($this->txt('ltr_pick'), $this->ctrl->getLinkTarget($this->gui, 'pickTemplateFile'));
        $all = $this->templates->getAll();
        if ($all === []) {
            return $this->render($this->ui->messageBox()->info($this->txt('ltr_none'))->withButtons([$upload, $pick]))
                . (new StepStatus($this->gui, $this->plugin))->toPreview();
        }
        $locked = $this->locked();
        if (!$locked) {
            $toolbar = $this->dic->toolbar();
            $toolbar->addComponent($upload);
            $toolbar->addComponent($pick);
        }
        $html = Intro::html($this->plugin, 'ltr_info');
        $active = $this->templates->getSelected();
        $records = [];
        $defaultKey = $this->templates->defaultKey();
        foreach ($all as $t) {
            $isActive = $active !== null && $active['key'] === $t['key'];
            $disabled = [];
            if ($isActive || !$t['available']) {
                $disabled[] = 'activate';
            }
            if (!$t['available']) {
                $disabled[] = 'download';
            }
            if ($t['kind'] !== EntryTemplates::FILE) {
                array_push($disabled, 'open', 'reread');
            } elseif (!$t['available']) {
                $disabled[] = 'reread';
            }
            if ($t['kind'] === EntryTemplates::SCHOOL) {
                $disabled[] = 'delete';
            }
            if ($locked) {
                array_push($disabled, 'activate', 'reread', 'delete');
            }
            $records[] = [
                'id' => $t['key'],
                'data' => [
                    'title' => ListTable::text($t['title'] . ($t['key'] === $defaultKey ? ' ' . $this->txt('ltr_default_mark') : '')),
                    'kind' => ListTable::text($this->txt('ltr_kind_' . $t['kind'])),
                    'file' => ListTable::text($t['available'] ? $t['file_name'] : $this->txt('src_file_missing')),
                    'date' => (new \DateTimeImmutable())->setTimestamp((int) $t['date']),
                    'active' => ListTable::text($isActive ? $this->txt('ltr_active') : ''),
                ],
                'sort' => ['title' => $t['title'], 'kind' => $t['kind'], 'file' => $t['file_name'], 'active' => $isActive ? '0' : '1'],
                'disabled' => array_values(array_unique($disabled)),
            ];
        }
        $column = $this->ui->table()->column();
        $lng = $this->dic->language();
        return $html . (new ListTable('xsa_tcd_templates', $this->txt('ltr_list'), [
            'title' => $column->text($lng->txt('title')),
            'kind' => $column->text($this->txt('ltr_kind')),
            'file' => $column->text($this->txt('ltr_file')),
            'date' => $column->date($this->txt('ltr_date'), $this->dic->user()->getDateTimeFormat()),
            'active' => $column->text($this->txt('ltr_status')),
        ], $records))
            ->withRowAction('activate', $this->txt('ltr_activate'), $this->ctrl->getLinkTarget($this->gui, 'selectTemplate'), self::NS)
            ->withRowAction('download', $lng->txt('download'), $this->ctrl->getLinkTarget($this->gui, 'downloadTemplate'), self::NS)
            ->withRowAction('open', $this->txt('src_open_in_ilias'), $this->ctrl->getLinkTarget($this->gui, 'openTemplateFile'), self::NS)
            ->withRowAction('reread', $this->txt('ltr_reread'), $this->ctrl->getLinkTarget($this->gui, 'rereadTemplate'), self::NS)
            ->withRowAction('delete', $lng->txt('delete'), $this->ctrl->getLinkTarget($this->gui, 'confirmDeleteTemplate'), self::NS)
            ->render() . $this->renderFields($active) . (new StepStatus($this->gui, $this->plugin))->toPreview();
    }

    /**
     * Panel "Merge fields": how to get all fields into Word ("Field list
     * for Word") and the fields of the active template with their origin
     * (from the data, automatic, unknown).
     */
    private function renderFields(?array $active): string
    {
        $content = [
            $this->ui->legacy(Intro::html($this->plugin, 'ltr_fields_howto')),
            $this->ui->button()->standard($this->txt('ltr_field_list'), $this->ctrl->getLinkTarget($this->gui, 'fieldList')),
        ];
        if ($active !== null && $active['available']) {
            try {
                $names = (new TemplateMerger($this->templates->getContent($active), $active['file_name']))->getPlaceholders();
            } catch (\Throwable) {
                $names = [];
            }
            $markers = [XmlTemplate::key(XmlTemplate::BLOCK_START), XmlTemplate::key(XmlTemplate::BLOCK_END)];
            $names = array_values(array_filter($names, static fn(string $n) => !in_array(XmlTemplate::key($n), $markers, true)));
            if ($names !== []) {
                $mapping = (new SourceRepository($this->dic->database()))->getPlaceholderMapping($this->gui->getEntry()->id);
                $accounts = $this->usesAccounts();
                $items = [];
                foreach ($names as $name) {
                    $items[Html::e('«' . $name . '»')] = $this->origin($name, $mapping, $accounts);
                }
                $content[] = $this->ui->legacy('<p>' . $this->e(sprintf($this->txt('ltr_fields_of'), $active['title'])) . '</p>');
                $content[] = $this->ui->listing()->descriptive($items);
            }
        }
        return $this->render($this->ui->panel()->standard($this->txt('ltr_fields'), $content));
    }

    /** "from the data (column X)", "automatic", "automatic – stays empty in this mode", "unknown". */
    private function origin(string $name, PlaceholderMapping $mapping, bool $accounts): string
    {
        $r = $mapping->resolve($name);
        if (in_array($r['status'], [PlaceholderMapping::SAVED, PlaceholderMapping::EXACT], true) && $r['column'] !== null) {
            return sprintf($this->txt('ltr_origin_data'), Html::e($r['column']));
        }
        $field = Placeholders::canonical($name);
        if ($field !== null) {
            $mode = Placeholders::FIELDS[$field]['mode'] ?? null;
            if ($mode !== null && $mode !== ($accounts ? Placeholders::ACCOUNTS : Placeholders::CODES)) {
                return $this->txt($mode === Placeholders::ACCOUNTS ? 'ltr_origin_auto_accounts' : 'ltr_origin_auto_codes');
            }
            return $field === Placeholders::canonical(Placeholders::TRAINER_PAGE) && XmlTemplate::key($name) === XmlTemplate::key(Placeholders::TRAINER_PAGE)
                ? sprintf($this->txt('ltr_origin_auto_old'), Placeholders::LOGIN_URL)
                : $this->txt('ltr_origin_auto');
        }
        return $r['status'] === PlaceholderMapping::SUGGESTED && $r['column'] !== null
            ? sprintf($this->txt('ltr_origin_suggested'), Html::e($r['column']))
            : $this->txt('ltr_origin_unknown');
    }

    /**
     * "Field list for Word": an .xlsx with one header row (all data columns
     * and the automatic fields of the mode) and two rows of invented
     * values. Connected once in Word as data source, "Insert merge field"
     * offers every field.
     */
    private function fieldList(): string
    {
        $header = (new SourceRepository($this->dic->database()))->getReferenceHeader($this->gui->getEntry()->id) ?? [];
        $fields = Placeholders::fieldList($header, $this->usesAccounts());
        // the data columns come first, then the automatic fields
        $dataCount = count(array_filter(array_map('trim', $header), 'strlen'));
        $rows = [$fields];
        foreach ([1, 2] as $n) {
            $row = [];
            foreach ($fields as $i => $f) {
                $row[] = $i < $dataCount
                    ? $f . ' ' . $n
                    : str_replace(Placeholders::LINE_BREAK, "\n", Placeholders::FIELDS[$f]['example']);
            }
            $rows[] = $row;
        }
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Felder');
        foreach ($rows as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                $sheet->setCellValueExplicit([$c + 1, $r + 1], $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_fields');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        $http = $this->dic->http();
        $http->saveResponse($http->response()
            ->withHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $this->txt('ltr_field_list_file') . '.xlsx"')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody(Streams::ofString($bytes)));
        $http->sendResponse();
        $http->close();
        exit;
    }

    /** Template of a row action, or back to the list. */
    private function requested(): array
    {
        $template = $this->templates->get((string) (ListTable::getRequestedIds(self::NS)[0] ?? ''));
        if ($template === null) {
            $this->message('failure', $this->txt('tcd_template_not_found'), true);
            $this->redirect('template');
        }
        return $template;
    }

    private function select(): string
    {
        $template = $this->requested();
        if (!$template['available'] || !$this->templates->select($template['key'])) {
            $this->message('failure', $this->txt('tcd_template_not_found'), true);
        } else {
            $this->message('success', sprintf($this->txt('ltr_activated'), Html::e($template['title'])), true);
        }
        $this->redirect('template');
    }

    private function uploadForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('ltr_upload'));
        $form->setDescription($this->txt('ltr_upload_info'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'uploadTemplate'));
        $title = new \ilTextInputGUI($this->dic->language()->txt('title'), 'title');
        $title->setInfo($this->txt('ltr_title_info'));
        $title->setMaxLength(255);
        $form->addItem($title);
        $file = new \ilFileInputGUI($this->txt('tcd_template_file'), 'template');
        $file->setSuffixes(LetterTemplateRepository::SUFFIXES);
        $file->setInfo($this->txt('tcd_template_file_info'));
        $file->setRequired(true);
        $form->addItem($file);
        $form->addCommandButton('uploadTemplate', $this->txt('tcd_upload'));
        $form->addCommandButton('template', $this->dic->language()->txt('cancel'));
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
            if ($candidate->isOK() && LetterTemplateRepository::isAllowedFileName($candidate->getName())) {
                $result = $candidate;
                break;
            }
        }
        if ($result === null) {
            $this->message('failure', $this->txt('tcd_template_invalid'));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $this->templates->addOwn($result, trim((string) $form->getInput('title')));
        $this->message('success', $this->txt('ltr_uploaded'), true);
        $this->redirect('template');
    }

    /** Public: the entry GUI forwards the async requests of the file picker. */
    public function fileForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('ltr_pick'));
        $form->setDescription($this->txt('ltr_pick_info'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'addTemplateFile'));
        $input = new \ilRepositorySelector2InputGUI($this->txt('ltr_pick_file'), self::FILE_POSTVAR, false, $form);
        $input->setInfo($this->txt('ltr_pick_file_info'));
        $input->setRequired(true);
        $explorer = $input->getExplorerGUI();
        $explorer->setRootId(ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList(['root', 'cat', 'crs', 'grp', 'fold', 'file']);
        $explorer->setSelectableTypes(['file']);
        $form->addItem($input);
        $form->addCommandButton('addTemplateFile', $this->txt('ltr_pick_add'));
        $form->addCommandButton('template', $this->dic->language()->txt('cancel'));
        return $form;
    }

    private function addFile(): string
    {
        $form = $this->fileForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $refId = (int) $form->getInput(self::FILE_POSTVAR);
        $error = $this->checkFile($refId);
        if ($error !== null) {
            $this->message('failure', $this->e($error));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $this->templates->addFile($refId);
        $this->message('success', $this->txt('ltr_file_added'), true);
        $this->redirect('template');
    }

    /** Reads the current version of an ILIAS file template and checks it. */
    private function reread(): string
    {
        $template = $this->requested();
        if ($template['kind'] !== EntryTemplates::FILE) {
            $this->redirect('template');
        }
        $error = $this->checkFile((int) $template['ref_id']);
        if ($error !== null) {
            $this->message('failure', $this->e($template['title'] . ': ' . $error), true);
        } else {
            $this->templates->touch((int) $template['id']);
            $this->message('success', sprintf($this->txt('ltr_reread_done'), Html::e($template['title'])), true);
        }
        $this->redirect('template');
    }

    /** Error text if the ILIAS file is no usable DOCX/ODT template the user may read, else null. */
    private function checkFile(int $refId): ?string
    {
        if (!EntryTemplates::isFileObject($refId)) {
            return $this->txt('src_file_missing');
        }
        if (!$this->dic->access()->checkAccess('read', '', $refId)) {
            return $this->dic->language()->txt('permission_denied');
        }
        $file = new \ilObjFile($refId);
        $name = $file->getFileName() !== '' ? $file->getFileName() : $file->getTitle();
        if (!LetterTemplateRepository::isAllowedFileName($name)) {
            return $this->txt('tcd_template_invalid');
        }
        try {
            new TemplateMerger($this->templates->getContent(['kind' => EntryTemplates::FILE, 'ref_id' => $refId]), $name);
        } catch (\Throwable $e) {
            return $this->txt('ltr_invalid') . ' ' . $e->getMessage();
        }
        return null;
    }

    /** "Open in ILIAS": the goto link of the file object, where a new version can be uploaded. */
    private function openFile(): string
    {
        $template = $this->requested();
        if ($template['kind'] !== EntryTemplates::FILE || !$template['available']) {
            $this->message('failure', $this->txt('src_file_missing'), true);
            $this->redirect('template');
        }
        $this->ctrl->redirectToURL(\ilLink::_getStaticLink((int) $template['ref_id'], 'file'));
        exit;
    }

    private function download(): string
    {
        $template = $this->requested();
        try {
            $this->templates->deliver($template);
        } catch (\Throwable $e) {
            $this->message('failure', $this->e($this->fileError($e)), true);
            $this->redirect('template');
        }
        exit;
    }

    /** Readable text for errors of EntryTemplates with ILIAS files. */
    private function fileError(\Throwable $e): string
    {
        return match ($e->getMessage()) {
            'file_missing' => $this->txt('src_file_missing'),
            'permission_denied' => $this->dic->language()->txt('permission_denied'),
            default => $e->getMessage(),
        };
    }

    private function confirmDelete(): string
    {
        $template = $this->requested();
        if ($template['kind'] === EntryTemplates::SCHOOL) {
            $this->message('failure', $this->txt('ltr_school_no_delete'), true);
            $this->redirect('template');
        }
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'deleteTemplate'));
        $confirm->setHeaderText($this->txt($template['kind'] === EntryTemplates::FILE ? 'ltr_confirm_delete_file' : 'ltr_confirm_delete'));
        $confirm->addItem('template_id', (string) $template['id'], Html::e($template['title'] . ' (' . $template['file_name'] . ')'));
        $confirm->setConfirm($this->dic->language()->txt('delete'), 'deleteTemplate');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'template');
        return $confirm->getHTML();
    }

    private function delete(): string
    {
        $post = $this->dic->http()->wrapper()->post();
        $id = $post->has('template_id')
            ? (int) $post->retrieve('template_id', $this->dic->refinery()->custom()->transformation(static fn($v) => is_array($v) ? reset($v) : $v))
            : 0;
        $this->message(...($this->templates->deleteOwn($id)
            ? ['success', $this->txt('ltr_deleted'), true]
            : ['failure', $this->txt('tcd_template_not_found'), true]));
        $this->redirect('template');
    }

    // ---------------------------------------------------------------------
    // Preview and print
    // ---------------------------------------------------------------------

    private function renderPreview(): string
    {
        return $this->renderPreviewPanel('letters', !$this->locked());
    }

    // ---------------------------------------------------------------------
    // Lock "Als verschickt markieren", "Versand annullieren"
    // ---------------------------------------------------------------------

    /** Outdated accounts (new data): no printing until "Aktualisieren" in step 3. */
    private function outdatedRedirect(): ?string
    {
        if ($this->usesAccounts() && AutoAccess::isOutdated($this->gui->getEntry()->id)) {
            $this->message('failure', $this->txt('acc_print_outdated'), true);
            $this->redirect('letters');
        }
        return null;
    }

    private function locked(): bool
    {
        return DayLock::lockedQuietly($this->gui->getEntry()->id);
    }

    private function byMail(): bool
    {
        return (new DaySettingsRepository($this->dic->database()))->get($this->gui->getEntry()->id)->byMail();
    }

    /** The lock box of steps 1-4 (StepStatus) also on the preview page. */
    private function lockBox(): string
    {
        return $this->locked() ? (new StepStatus($this->gui, $this->plugin))->box(4, 'letters') : '';
    }

    /** "Als verschickt markieren …": sends nothing, records it and locks the day; with a short explanation (write permission). */
    public function lockButton(): string
    {
        if ($this->locked() || !$this->gui->mayWrite() || (!$this->byMail() && $this->templates->getSelected() === null)) {
            return '';
        }
        return '<h3>' . $this->e($this->txt($this->byMail() ? 'lock_title_mail' : 'lock_title')) . '</h3><p>' . $this->e($this->txt($this->byMail() ? 'lock_info_mail' : 'lock_info')) . '</p><p>'
            . $this->render($this->ui->button()->standard($this->txt('lock_button'), $this->ctrl->getLinkTarget($this->gui, 'confirmLockDay')))
            . '</p>';
    }

    private function confirmLock(): string
    {
        if (!$this->gui->mayWrite()) {
            $this->redirect($this->byMail() ? 'invite' : 'letters');
        }
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'lockDay'));
        $confirm->setHeaderText($this->e($this->txt('lock_confirm') . DayClassesGui::openHint($this->plugin, $this->gui->getEntry()->id)));
        $confirm->setConfirm($this->txt('lock_run'), 'lockDay');
        $confirm->setCancel($this->dic->language()->txt('cancel'), $this->byMail() ? 'invite' : 'letters');
        return $confirm->getHTML();
    }

    private function lock(): string
    {
        if ($this->gui->mayWrite() && $this->isPost()) {
            (new DayLock($this->dic->database()))->lock($this->gui->getEntry()->id, (int) $this->dic->user()->getId());
            $this->message('success', $this->txt('lock_done'), true);
        }
        $this->redirect($this->byMail() ? 'invite' : 'letters');
    }

    /** "Versand annullieren …": asks once more, with what it means for the invitations and bookings. */
    private function confirmUnlock(): string
    {
        $page = $this->byMail() ? 'invite' : 'letters';
        if (!$this->locked() || !$this->gui->mayWrite()) {
            $this->redirect($page);
        }
        $db = $this->dic->database();
        $entryId = $this->gui->getEntry()->id;
        [$sent, $total] = (new InvitationState($db))->invited($entryId);
        $setup = (new BookingSetupRepository($db))->get($entryId);
        $bookings = $setup->poolRefId > 0 ? count(BookingPool::get($setup->poolRefId)?->getReservations() ?? []) : 0;
        $items = [
            sprintf($this->txt('unlock_invitations'), $this->byMail() && $sent > 0 ? $sent : $total),
            sprintf($this->txt('unlock_bookings'), $bookings),
            $this->txt($this->byMail() ? 'unlock_sent_mail' : 'unlock_sent_letter'),
        ];
        if ($setup->usesAccounts()) {
            $items[] = $this->txt($this->byMail() ? 'unlock_password_mail' : 'unlock_password_letter');
        }
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'unlockDay'));
        $form->setShowTopButtons(false);
        $form->addCommandButton('unlockDay', $this->txt('unlock_run'));
        $form->addCommandButton($page, $this->dic->language()->txt('cancel'));
        return $this->render($this->ui->messageBox()->confirmation($this->e($this->txt('unlock_confirm'))))
            . $this->render($this->ui->panel()->standard($this->txt('unlock_title'), $this->ui->listing()->unordered(array_map([$this, 'e'], $items))))
            . $form->getHTML();
    }

    private function unlock(): string
    {
        if ($this->gui->mayWrite() && $this->isPost() && $this->locked()) {
            (new DayLock($this->dic->database()))->annul($this->gui->getEntry()->id);
            $this->message('success', $this->txt('unlock_done'), true);
        }
        $this->redirect($this->byMail() ? 'invite' : 'letters');
    }

    /** The active letter template prints the rooms (then a changed room is not in the letters sent). */
    public function printsRooms(): bool
    {
        try {
            $template = $this->templates->getSelected();
            if ($this->byMail() || $template === null || !$template['available']) {
                return false;
            }
            $names = (new TemplateMerger($this->templates->getContent($template), $template['file_name']))->getPlaceholders();
            return array_intersect([Placeholders::ROOMS, Placeholders::TEAMS], array_map([Placeholders::class, 'canonical'], $names)) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Preview of one letter with previous/next (also used below the field
     * mapping); $navCommand is the page the navigation stays on.
     */
    public function renderPreviewPanel(string $navCommand, bool $withPrint, bool $draft = false): string
    {
        $this->draft = $draft && !$withPrint && MappingDraft::get($this->gui->getEntry()->id) !== null;
        $title = $this->txt('ltr_preview');
        $template = $this->templates->getSelected();
        $letters = $this->letters();
        if ($template === null || $letters === []) {
            $box = $this->ui->messageBox()->info($this->txt($template === null ? 'ltr_none' : 'ltr_no_recipients'));
            $box = $template === null
                ? $box->withButtons([$this->ui->button()->standard($this->txt('step_to_template'), $this->ctrl->getLinkTarget($this->gui, 'template'))])
                : $box->withButtons([$this->ui->button()->standard($this->txt('step_to_upload'), $this->ctrl->getLinkTarget($this->gui, 'sources'))]);
            return $this->render($this->ui->panel()->standard($title, $box));
        }
        $count = count($letters);
        $index = min($this->recipientIndex(), $count - 1);
        $pdf = PdfConverter::isAvailable();
        $content = [];

        // placeholders of the template that have no value
        try {
            $names = (new TemplateMerger($this->templates->getContent($template), $template['file_name']))->getPlaceholders();
            $letter = $letters[$index];
            $unknown = array_filter($names, static fn(string $n) => XmlTemplate::isFieldName($n) && $letter->lookup($n) === null
                && !in_array(XmlTemplate::key($n), [XmlTemplate::key(XmlTemplate::BLOCK_START), XmlTemplate::key(XmlTemplate::BLOCK_END)], true));
            if ($unknown !== []) {
                $box = $this->ui->messageBox()->info($this->e(sprintf($this->txt($navCommand === 'mapping' ? 'ltr_unknown_mapping' : 'ltr_unknown'), implode(', ', $unknown))));
                // everyday use never needs the field mapping; only if a field stays empty
                $content[] = $navCommand === 'mapping' ? $box : $box->withButtons([
                    $this->ui->button()->standard($this->txt('ltr_change_mapping'), $this->ctrl->getLinkTarget($this->gui, 'mapping')),
                ]);
            }
            // before printing: what is missing in the data, and in whose letter
            $gaps = $withPrint && !$this->locked() ? $this->emptyHint($template, $letters, $unknown) : '';
            if ($gaps !== '') {
                $box = $this->ui->messageBox()->info($this->e(sprintf($this->txt('ltr_empty'), $gaps)));
                $content[] = !(new DayGapsGui($this->gui, $this->plugin))->isAvailable() ? $box : $box->withButtons([
                    $this->ui->button()->standard($this->txt('mng_sub_gaps'), $this->ctrl->getLinkTarget($this->gui, 'gaps_show')),
                ]);
            }
            // old placeholder: still filled, but the template should use the new name
            if (in_array(XmlTemplate::key(Placeholders::TRAINER_PAGE), array_map([XmlTemplate::class, 'key'], $names), true)) {
                $content[] = $this->ui->messageBox()->info($this->e(sprintf(
                    $this->txt('ltr_placeholder_renamed'),
                    '[' . Placeholders::TRAINER_PAGE . ']',
                    '[' . Placeholders::LOGIN_URL . ']'
                )));
            }
        } catch (\Throwable $e) {
            return $this->render($this->ui->panel()->standard($title, $this->ui->messageBox()->failure($this->e($this->txt('ltr_invalid') . ' ' . $this->fileError($e)))));
        }

        // navigation
        $nav = [];
        if ($index > 0) {
            $nav[] = $this->ui->button()->standard($this->txt('ltr_prev'), $this->recLink($navCommand, $index - 1));
        }
        if ($index < $count - 1) {
            $nav[] = $this->ui->button()->standard($this->txt('ltr_next'), $this->recLink($navCommand, $index + 1));
        }
        $content[] = $this->ui->legacy('<p>' . $this->e(sprintf($this->txt('ltr_recipient_of'), $index + 1, $count, $letters[$index]->label))
            . ' · ' . $this->e(sprintf($this->txt('ltr_using'), $template['title'])) . '</p>');
        if ($nav !== []) {
            $content = [...$content, ...$nav];
        }

        if ($pdf) {
            // always the current state (e.g. after saving the field mapping)
            $src = $this->recLink('letterPreview', $index) . '&xsa_v=' . time();
            $content[] = $this->ui->legacy('<p><iframe src="' . $this->e($src) . '" title="' . $this->e($title)
                . '" style="width:100%;height:75vh;border:1px solid #ddd;"></iframe></p>');
        } else {
            $content[] = $this->ui->messageBox()->info($this->txt('ltr_no_pdf'));
            $content[] = $this->ui->button()->standard($this->txt('ltr_preview_doc'), $this->recLink('letterPreviewDoc', $index));
        }

        // sent: nothing is printed any more (printing sets new start passwords)
        if (!$withPrint || $this->locked()) {
            return $this->render($this->ui->panel()->standard($title, $content));
        }

        // print: for all records, open problems never block; only a code for every letter is needed
        $noCode = $this->lettersWithoutAccess($letters);
        $outdated = $this->usesAccounts() && AutoAccess::isOutdated($this->gui->getEntry()->id);
        $printable = $noCode === 0 && !$outdated;
        $content[] = $this->ui->legacy('<p>' . $this->e(sprintf($this->txt($pdf ? 'ltr_print_info_pdf' : 'ltr_print_info_doc'), $count)) . '</p>');
        if ($this->usesAccounts()) {
            // printing sets new start passwords: older printouts stop working
            $content[] = $this->ui->messageBox()->info($this->txt('acc_print_warning'));
        }
        $hint = $this->noCompanyLine();
        if ($hint !== null) {
            $content[] = $hint;
        }
        if ($outdated) {
            $content[] = $this->ui->messageBox()->failure($this->e($this->txt('acc_print_outdated')))
                ->withButtons([$this->ui->button()->standard($this->txt('bks_tab'), $this->ctrl->getLinkTarget($this->gui, 'bookingSetup'))]);
        } elseif ($noCode > 0 && $this->groupReady()) {
            // group and roles are there: one click creates what is missing, the page stays
            $content[] = $this->ui->messageBox()->failure($this->e(sprintf($this->txt($this->usesAccounts() ? 'acc_print_missing' : 'bks_print_missing'), $noCode)))
                ->withButtons([$this->ui->button()->standard(
                    $this->txt($this->usesAccounts() ? 'acc_create_missing' : 'bks_create_missing'),
                    $this->ctrl->getLinkTarget($this->gui, 'createMissingAccess')
                )]);
        } elseif ($noCode > 0) {
            $content[] = $this->ui->messageBox()->failure($this->e(sprintf($this->txt($this->usesAccounts() ? 'acc_print_no_account' : 'bks_print_no_code'), $noCode)))
                ->withButtons([$this->ui->button()->standard($this->txt('bks_tab'), $this->ctrl->getLinkTarget($this->gui, 'bookingSetup'))]);
        }
        $commands = $pdf ? ['printLetters' => 'ltr_print', 'printLettersDoc' => 'ltr_print_doc'] : ['printLettersDoc' => 'ltr_print_doc'];
        if ($printable) {
            // a POST form with the command buttons (sets start passwords, like every change)
            $form = new \ilPropertyFormGUI();
            $form->setFormAction($this->ctrl->getFormAction($this->gui, array_key_first($commands)));
            $form->setShowTopButtons(false);
            // the answer is a download: the page stays, the buttons must stay usable
            $form->setPreventDoubleSubmission(false);
            foreach ($commands as $cmd => $label) {
                $form->addCommandButton($cmd, $this->txt($label));
            }
            $content[] = $this->ui->legacy($form->getHTML());
        } else {
            foreach ($commands as $cmd => $label) {
                $button = $cmd === array_key_first($commands) ? $this->ui->button()->primary($this->txt($label), '') : $this->ui->button()->standard($this->txt($label), '');
                $content[] = $button->withUnavailableAction();
            }
        }
        return $this->render($this->ui->panel()->standard($title, $content));
    }

    /**
     * Sends the letters of the given recipients (null = all) as PDF or as
     * document of the template's format.
     *
     * @param list<int>|null $indexes
     */
    /**
     * @param bool $print all letters for printing: only with clean data; sets the start passwords
     * @param list<string>|null $keys only these letters (reprint from the account table)
     */
    private function output(?array $indexes, bool $pdf, bool $inline, bool $print = false, ?array $keys = null): string
    {
        $template = $this->templates->getSelected();
        $letters = $this->letters(false, $keys);
        if ($print && $this->lettersWithoutAccess($letters) > 0) {
            $this->message('failure', sprintf($this->txt($this->usesAccounts() ? 'acc_print_no_account' : 'bks_print_no_code'), $this->lettersWithoutAccess($letters)), true);
            $this->redirect('letters');
        }
        if ($print && $letters !== []) {
            // new start passwords for the letters of accounts never used: only
            // planned here, set below once the file was created
            $letters = $this->letters(true, $keys);
        }
        if ($template === null || $letters === []) {
            $this->message('failure', $this->txt($template === null ? 'ltr_none' : 'ltr_no_recipients'), true);
            $this->redirect('letters');
        }
        if ($indexes !== null) {
            $letters = [$letters[min($indexes[0], count($letters) - 1)]];
        }
        try {
            $merger = new TemplateMerger($this->templates->getContent($template), $template['file_name']);
            $bytes = $merger->merge($letters);
            $ext = $merger->getFormat();
            $mime = $ext === 'odt'
                ? 'application/vnd.oasis.opendocument.text'
                : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
            if ($pdf && PdfConverter::isAvailable()) {
                $bytes = (new PdfConverter())->toPdf($bytes, $ext);
                $ext = 'pdf';
                $mime = 'application/pdf';
            }
        } catch (\Throwable $e) {
            // nothing was changed: the accounts keep their passwords
            $this->pendingPasswords = [];
            $this->message('failure', $this->e($this->txt('ltr_failed') . ' ' . $this->fileError($e)), true);
            $this->redirect('letters');
        }
        $service = new AccountService($this->dic->database());
        foreach ($this->pendingPasswords as $usrId => $password) {
            $service->setStartPassword($usrId, $password);
        }
        $this->pendingPasswords = [];
        LetterFile::send($this->dic, $bytes, $this->letterFileName($letters) . '.' . $ext, $mime, $inline);
    }

    /**
     * "Einladung Sprechtag 2027 BFS1 27.12.2026", for one letter also the recipient.
     *
     * @param list<Letter> $letters
     */
    private function letterFileName(array $letters): string
    {
        $classes = [];
        foreach ($this->letterMeta as $meta) {
            foreach ($meta['recipient']->getTrainees() as $trainee) {
                $classes[] = $trainee->get(StandardField::TRAINEE_CLASS->value);
            }
        }
        return LetterFile::name(
            $this->txt('ltr_file_name'),
            $this->gui->getEntry()->title,
            LetterFile::className($classes, \ilObjSchoolAdministration::lookupClassTitle($this->gui->getSchoolObjId())),
            count($letters) === 1 ? $letters[0]->label : '',
            date('d.m.Y')
        );
    }

    /**
     * One letter per recipient ("one letter per" column of the field mapping).
     *
     * @param bool $passwords set new start passwords (printing only)
     * @param list<string>|null $keys only these letters
     * @return list<Letter>
     */
    private function letters(bool $passwords = false, ?array $keys = null, ?array $fieldNames = null): array
    {
        $this->letterMeta = [];
        $db = $this->dic->database();
        $entry = $this->gui->getEntry();
        $s = (new DaySettingsRepository($db))->get($entry->id);
        // teams: line, room, teachers ("Firstname Lastname") and classes (the letter shows the teams of its trainees' classes)
        $teamText = new TeamText($this->plugin);
        $teams = [];
        foreach ((new TeamRepository($db))->getByEntry($entry->id) as $i => $team) {
            $names = TeamText::names($team);
            $teams[] = [
                'line' => Placeholders::teamLine($teamText->shortLabel($team, $i + 1), $this->txt('ph_room_word'), $team->room, $names),
                'room' => trim($team->room),
                'names' => $names,
                'classes' => $team->classes,
            ];
        }
        $lng = $this->dic->language();
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[$m] = $lng->txt('month_' . sprintf('%02d', $m) . '_long');
        }
        $system = [
            Placeholders::EVENT_DATE => $entry->eventDate !== null ? date('d.m.Y', (int) strtotime($entry->eventDate)) : '',
            Placeholders::TIME => $s->start . ' – ' . $s->end,
            Placeholders::TODAY => date('d.m.Y'),
            Placeholders::DATE => Placeholders::longDate(time(), $months),
            Placeholders::REPLY_TO => trim($s->replyTo),
            Placeholders::SCHOOL => trim((new Settings())->get(self::SCHOOL_SETTING)),
        ];
        // placeholders of the active template => columns (field mapping)
        $template = $this->templates->getSelected();
        try {
            $names = $fieldNames ?? ($template !== null
                ? (new TemplateMerger($this->templates->getContent($template), $template['file_name']))->getPlaceholders()
                : []);
        } catch (\Throwable) {
            $names = [];
        }
        $sources = new SourceRepository($db);
        $mapping = $sources->getPlaceholderMapping($entry->id);
        $draft = $this->draft ? MappingDraft::get($entry->id) : null;
        if ($draft !== null) {
            $merged = MappingDraft::merge((new PlaceholderMapRepository($db))->get($entry->id), $draft);
            $mapping = new PlaceholderMapping($sources->getReferenceHeader($entry->id) ?? [], $merged['map'], $merged['group']);
        }
        $columns = $mapping->effective($names);
        $recipients = (new RecipientGrouper())->group($sources->getTrainees($entry->id), $mapping->groupColumn());
        if ($keys !== null) {
            $wanted = array_flip(array_map([CodeSync::class, 'storedKey'], $keys));
            $recipients = array_filter($recipients, static fn($k) => isset($wanted[CodeSync::storedKey((string) $k)]), ARRAY_FILTER_USE_KEY);
        }
        // access per letter (account or code), created automatically once the group exists;
        // not for the preview of an unsaved field mapping
        if ($draft === null) {
            AutoAccess::runQuietly($entry, $recipients);
        }
        $accounts = $this->usesAccounts();
        $codes = $accounts ? [] : (new RegistrationCodes($db))->codes($entry->id);
        $users = $accounts ? (new AccountRepository($db))->accountsByKey($entry->id) : [];
        $service = new AccountService($db);
        // printed letters: the short address of the administration, never a long link
        $system[Placeholders::REG_LINK] = $accounts ? '' : PublicLinks::letterAddress();
        $system[Placeholders::LOGIN_URL] = PublicLinks::letterAddress();
        $neutral = NeutralSalutation::forDay($s, $this->plugin);
        // salutations of trainers chosen by hand in "Betriebe" (user decision 2026-12-27)
        $trainers = new \SchoolAdministration\School\TrainerSalutations($db);
        $choice = static fn(string $company, string $contact): string => $trainers->chosen($company, $contact);
        $letters = [];
        foreach ($recipients as $key => $r) {
            $stored = CodeSync::storedKey((string) $key);
            $usrId = $users[$stored] ?? 0;
            $access = [
                Placeholders::REG_CODE => $codes[$stored] ?? '',
                Placeholders::USERNAME => $usrId > 0 ? (string) \ilObjUser::_lookupLogin($usrId) : '',
                Placeholders::START_PASSWORD => '',
            ];
            if ($usrId > 0) {
                $planned = $passwords ? $service->planStartPassword($usrId) : null;
                if ($planned !== null) {
                    $this->pendingPasswords[$usrId] = $planned;
                }
                $access[Placeholders::START_PASSWORD] = $passwords
                    ? ($planned ?? $this->txt('acc_pw_used'))
                    : $this->txt(AccountService::lastLogin($usrId) === '' ? 'acc_pw_preview' : 'acc_pw_used');
            }
            $letters[] = Placeholders::letter($r, $system + $access + $this->teamValues($teams, $r), $columns, $neutral, $choice);
            $this->letterMeta[] = ['key' => $stored, 'usrId' => $usrId, 'recipient' => $r];
        }
        return $letters;
    }

    /**
     * The letters as data for an e-mail with the fields of $text (same
     * recipients, values, accounts and codes as the printed letters). With
     * $passwords a new start password is PLANNED for accounts never used;
     * the caller sets it only after the mail was sent.
     *
     * @return list<array{letter: Letter, key: string, usrId: int, recipient: Recipient, password: ?string}>
     */
    public function mailLetters(string $text, bool $passwords): array
    {
        $this->pendingPasswords = [];
        $letters = $this->letters($passwords, null, ReminderMerge::placeholders($text));
        $result = [];
        foreach ($letters as $i => $letter) {
            $meta = $this->letterMeta[$i];
            $result[] = $meta + ['letter' => $letter, 'password' => $this->pendingPasswords[$meta['usrId']] ?? null];
        }
        $this->pendingPasswords = [];
        return $result;
    }

    /**
     * Teams, teachers and rooms of one letter: the teams of the classes of
     * its trainees (teams without classes always).
     *
     * @param list<array{line: string, room: string, names: list<string>, classes: list<string>}> $teams
     * @return array<string, string>
     */
    private function teamValues(array $teams, Recipient $recipient): array
    {
        $classes = array_values(array_unique(array_filter(array_map(
            static fn(Trainee $t) => trim($t->get(StandardField::TRAINEE_CLASS->value)),
            $recipient->getTrainees()
        ), 'strlen')));
        $mine = array_map(static fn(int $i) => $teams[$i], Placeholders::teamsOfLetter(array_column($teams, 'classes'), $classes));
        return [
            Placeholders::TEAMS => implode(Placeholders::LINE_BREAK, array_column($mine, 'line')),
            Placeholders::TEACHERS => implode(', ', array_values(array_unique(array_merge([], ...array_column($mine, 'names'))))),
            Placeholders::ROOMS => implode(', ', array_values(array_unique(array_filter(array_column($mine, 'room'), 'strlen')))),
        ];
    }

    /** Group of the day and the roles exist: accounts or codes can be created without step 3. */
    private function groupReady(): bool
    {
        $codes = new AutoCodes($this->dic->database());
        return $codes->memberRole($this->gui->getEntry()->id) !== null && $codes->role($this->gui->getEntry()->id) !== null;
    }

    /** "Konten jetzt anlegen" in step 4: creates the accounts (or codes) of letters without one. */
    private function createMissingAccess(): string
    {
        if (!$this->groupReady()) {
            $this->redirect('bookingSetup');
        }
        $count = 0;
        try {
            $count = (new AutoAccess($this->dic->database(), $this->plugin))->run($this->gui->getEntry());
        } catch (\Throwable $e) {
            $this->dic->logger()->root()->warning('xsa create missing access: ' . $e->getMessage());
        }
        $this->message('success', sprintf($this->txt($this->usesAccounts() ? 'acc_created' : 'bks_codes_created'), $count), true);
        $this->redirect('letters');
    }

    public function usesAccounts(): bool
    {
        return (new BookingSetupRepository($this->dic->database()))->get($this->gui->getEntry()->id)->usesAccounts();
    }

    /**
     * Letters chosen in the account table (Set up booking): their recipient
     * keys; only pre-created accounts of this entry.
     *
     * @return list<string>
     */
    private function selectedAccountKeys(): array
    {
        $entryId = $this->gui->getEntry()->id;
        $repo = new AccountRepository($this->dic->database());
        $mapping = $repo->byEntry($entryId);
        $keys = [];
        foreach (AccountScope::filter(ListTable::getRequestedIds(self::NS_ACCOUNTS), $mapping, $entryId) as $usrId) {
            $key = $mapping[$usrId]['recipient_key'];
            if ($key !== null && $key !== '') {
                $keys[] = $key;
            }
        }
        if ($keys === []) {
            $this->message('failure', $this->txt('acc_none_selected'), true);
            $this->ctrl->redirect($this->gui, 'bookingSetup');
        }
        return $keys;
    }

    /**
     * Number of letters without access while the active template uses its
     * fields: [Benutzername]/[Startpasswort] (accounts) or
     * [Registrierungscode] (code). Then printing is locked.
     *
     * @param list<Letter> $letters
     */
    private function lettersWithoutAccess(array $letters): int
    {
        $template = $this->templates->getSelected();
        if ($template === null) {
            return 0;
        }
        try {
            $names = (new TemplateMerger($this->templates->getContent($template), $template['file_name']))->getPlaceholders();
        } catch (\Throwable) {
            return 0;
        }
        $fields = $this->usesAccounts() ? [Placeholders::USERNAME, Placeholders::START_PASSWORD] : [Placeholders::REG_CODE];
        if (array_intersect($fields, array_map([Placeholders::class, 'canonical'], $names)) === []) {
            return 0;
        }
        $check = $this->usesAccounts() ? Placeholders::USERNAME : Placeholders::REG_CODE;
        return count(array_filter($letters, static fn(Letter $l) => trim((string) $l->lookup($check)) === ''));
    }

    /**
     * Fields without a value and the letters concerned. Not the fields no
     * letter knows ($unknown, own message) and not the missing access:
     * that locks printing (lettersWithoutAccess).
     *
     * @param list<Letter> $letters
     * @param array<string> $unknown
     */
    private function emptyHint(array $template, array $letters, array $unknown): string
    {
        $skip = [...array_map([XmlTemplate::class, 'key'], $unknown)];
        $access = $this->usesAccounts() ? [Placeholders::USERNAME, Placeholders::START_PASSWORD] : [Placeholders::REG_CODE];
        $info = array_values(array_filter(
            (new TemplateMerger($this->templates->getContent($template), $template['file_name']))->getPlaceholderInfo(),
            static fn(array $f): bool => XmlTemplate::isFieldName($f['name']) && !in_array($f['key'], $skip, true)
                && !in_array(Placeholders::canonical($f['name']), $access, true)
        ));
        $empty = [];
        foreach ($letters as $letter) {
            foreach ($letter->emptyFields($info) as $name) {
                $empty[$name][] = $letter->label;
            }
        }
        return EmptyHint::text($empty, count($letters), $this->txt(...));
    }

    /**
     * One info line, never blocking: with accounts, how many get the name
     * as company because the company is empty (gaps are in "Lücken finden").
     */
    private function noCompanyLine(): ?\ILIAS\UI\Component\Legacy\Legacy
    {
        if (!$this->usesAccounts()) {
            return null;
        }
        $noCompany = count(array_filter(
            (new \SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoCodes($this->dic->database()))->recipients($this->gui->getEntry()->id),
            static fn($r) => trim($r->get(\SchoolAdministration\Import\StandardField::COMPANY->value)) === ''
        ));
        return $noCompany === 0 ? null : $this->ui->legacy('<p class="text-muted">' . $this->e(sprintf($this->txt('chk_open_hint_company'), $noCompany)) . '</p>');
    }

    private function recipientIndex(): int
    {
        $query = $this->dic->http()->wrapper()->query();
        return $query->has(self::PARAM_REC) ? max(0, $query->retrieve(self::PARAM_REC, $this->dic->refinery()->kindlyTo()->int())) : 0;
    }

    private function recLink(string $command, int $index): string
    {
        $this->ctrl->setParameter($this->gui, self::PARAM_REC, $index);
        $this->ctrl->setParameter($this->gui, MappingDraft::PARAM, $this->draft ? 1 : null);
        $link = $this->ctrl->getLinkTarget($this->gui, $command);
        $this->ctrl->setParameter($this->gui, self::PARAM_REC, null);
        $this->ctrl->setParameter($this->gui, MappingDraft::PARAM, null);
        return $link;
    }

    private function isPost(): bool
    {
        return strtoupper($this->dic->http()->request()->getMethod()) === 'POST';
    }

    private function redirect(string $command): never
    {
        if ($this->recheck) {
            // the fields of the new template get their suggested columns (everyday use needs no field mapping)
            (new MappingGui($this->gui, $this->plugin))->applySuggestionsQuietly();
        }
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
