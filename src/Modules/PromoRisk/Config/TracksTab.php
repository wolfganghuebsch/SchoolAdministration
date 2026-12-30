<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\Gui\IliasFilePicker;
use SchoolAdministration\Config\IliasTemplateSource;
use SchoolAdministration\Config\LetterTemplateRepository;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Letters\DateSwitch;
use SchoolAdministration\Letters\Letter;
use SchoolAdministration\Letters\LetterPreview;
use SchoolAdministration\Letters\TemplateCleaner;
use SchoolAdministration\Letters\TemplateFieldScanner;
use SchoolAdministration\Letters\TemplateMerger;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\Modules\PromoRisk\Data\LevelRepository;
use SchoolAdministration\Modules\PromoRisk\Data\PrField;
use SchoolAdministration\Modules\PromoRisk\Data\PrTemplateRepository;
use SchoolAdministration\Modules\PromoRisk\Data\PrTexts;
use SchoolAdministration\Modules\PromoRisk\Data\RiskLevel;
use SchoolAdministration\Modules\PromoRisk\Data\TrackTexts;
use SchoolAdministration\Modules\PromoRisk\PromoRiskModule;
use SchoolAdministration\School\FullTime;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;

/**
 * Modules › Gefährdung der Versetzung › Vorlagen: per education programme
 * (created in General › Bildungsgänge) the two Word templates (minors,
 * adults) with upload, view, replace and remove right in the list, and the
 * texts "Bildungsgang (im Brief)" and "Kombination". A template is an
 * upload, for several programmes at once, or an ILIAS file; its merge
 * fields are assigned like in Absentismus. The
 * templates are only read, never changed; downloads are cleaned.
 */
final class TracksTab extends ConfigTab
{
    private const PARAM_TRACK = 'pr_track';
    private const PARAM_GROUP = 'pr_grp';

    public function getId(): string
    {
        return 'prtracks';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'edit' => $this->edit(),
            'save' => $this->save(),
            'template' => $this->template(),
            'upload' => $this->uploadPage(),
            'saveUpload' => $this->saveUpload(),
            'pick' => $this->pickPage(),
            'savePick' => $this->savePick(),
            'confirmRemove' => $this->confirmRemove(),
            'remove' => $this->remove(),
            'refresh' => $this->refresh(),
            'download' => $this->download(),
            'saveFields' => $this->saveFields(),
            default => $this->show(),
        };
    }

    private function tracks(): SchoolFormRepository
    {
        return new SchoolFormRepository($this->dic->database());
    }

    private function levels(): LevelRepository
    {
        return new LevelRepository($this->dic->database(), $this->plugin);
    }

    private function templates(): PrTemplateRepository
    {
        return new PrTemplateRepository($this->dic->database());
    }

    private function letters(): LetterTemplateRepository
    {
        return new LetterTemplateRepository($this->dic->database(), PromoRiskModule::ID);
    }

    private function files(): ResourceFiles
    {
        return new ResourceFiles($this->dic->resourceStorage());
    }

    // ------------------------------------------------------------------
    // list of the education programmes

    private function show(): string
    {
        $html = Intro::html($this->plugin, 'pr_cfg_tracks_info');
        $tracks = $this->tracks()->all();
        if ($tracks === []) {
            $to = $this->ui->button()->standard($this->txt('pr_to_tracks'), $this->ctrl->getLinkTarget($this->gui, 'tracks_show'));
            return $html . $this->render($this->ui->messageBox()->info($this->txt('pr_no_tracks'))->withButtons([$to]));
        }
        foreach ($tracks as $id => $title) {
            $html .= $this->trackPanel($id, $title);
        }
        return $html;
    }

    /**
     * One programme with its two templates. Every button stands right here:
     * a menu behind an arrow was not found (user question 2026-12-27,
     * "wieso kann ich diese nicht in den modulseinstellungen hinterlegen?").
     */
    private function trackPanel(int $trackId, string $title): string
    {
        if ($this->tracks()->kind($trackId) === FullTime::VOCATIONAL) {
            return $this->render($this->ui->panel()->standard(Html::e($title), $this->ui->legacy('<p>' . $this->e($this->txt('pr_track_vocational')) . '</p>')));
        }
        $rows = '';
        foreach (PrTemplateRepository::GROUPS as $group) {
            $rows .= $this->templateRow($trackId, $group);
        }
        if ($this->usedTexts($trackId) !== []) {
            $this->params($trackId);
            $edit = $this->ui->button()->standard($this->txt('pr_track_texts'), $this->link('edit'));
            $this->params(null);
            $rows .= '<p>' . $this->render($edit) . '</p>';
        }
        return $this->render($this->ui->panel()->standard(Html::e($title), $this->ui->legacy($rows)));
    }

    /**
     * The texts of the programme that a stored template really prints, e.g.
     * only those of the Berufliches Gymnasium (user question 2026-12-27,
     * "wird ein bildungsgang im brief erwartet?").
     *
     * @return list<string> "track_name", "combination"
     */
    private function usedTexts(int $trackId): array
    {
        $used = [];
        foreach (PrTemplateRepository::GROUPS as $group) {
            $file = $this->templateFile($trackId, $group);
            if ($file === null) {
                continue;
            }
            $fields = TemplateFieldScanner::scan($file[1]);
            $assignment = $this->templates()->fields($trackId, $group) + PrField::suggest($fields, []);
            foreach ($fields as $field) {
                $a = $assignment[$field['name']];
                if ($a->kind === PrField::SPECIAL) {
                    $used[] = $a->param;
                }
            }
        }
        return array_values(array_intersect(['track_name', 'combination'], $used));
    }

    /** "Minderjährige: file [Ansehen] [Ersetzen] [Entfernen]" or "[Vorlage hochladen]". */
    private function templateRow(int $trackId, string $group): string
    {
        $template = $this->letters()->get($this->templates()->templateId($trackId, $group));
        $this->params($trackId, $group);
        if ($template === null) {
            $text = $this->txt('pr_template_none');
            $buttons = [$this->ui->button()->standard($this->txt('pr_template_upload'), $this->link('upload'))];
        } else {
            $text = (string) $template['file_name'];
            $buttons = [$this->ui->button()->standard($this->txt('pr_template_view'), $this->link('template'))];
            if ($template['src_ref_id'] > 0) {
                $version = (new IliasTemplateSource($this->dic))->currentVersion((int) $template['src_ref_id']);
                $text .= ' (' . $this->txt($version === null ? 'cfg_templates_source_gone'
                    : ($version > $template['src_version'] ? 'cfg_templates_source_newer' : 'cfg_templates_source_current')) . ')';
                if ($version !== null && $version > $template['src_version']) {
                    $buttons[] = $this->ui->button()->standard($this->txt('cfg_templates_refresh'), $this->link('refresh'));
                }
            }
            $buttons[] = $this->ui->button()->standard($this->txt('pr_template_replace'), $this->link('upload'));
            $buttons[] = $this->ui->button()->standard($this->txt('pr_template_remove'), $this->link('confirmRemove'));
        }
        $this->params(null);
        return '<p><strong>' . $this->e($this->txt('pr_for_' . $group)) . ':</strong> ' . $this->e($text) . '<br>' . $this->render($buttons) . '</p>';
    }

    private function requestedTrack(): int
    {
        $id = $this->queryInt(self::PARAM_TRACK);
        if ($this->tracks()->title($id) === null) {
            $this->redirect('show');
        }
        return $id;
    }

    private function requestedGroup(): string
    {
        $group = $this->queryString(self::PARAM_GROUP);
        return in_array($group, PrTemplateRepository::GROUPS, true) ? $group : PrTemplateRepository::MINOR;
    }

    private function params(?int $trackId, ?string $group = null): void
    {
        $this->ctrl->setParameter($this->gui, self::PARAM_TRACK, $trackId);
        $this->ctrl->setParameter($this->gui, self::PARAM_GROUP, $group);
    }

    private function back(string $action, string $langKey, int $trackId): void
    {
        $this->params($action === 'show' ? null : $trackId);
        $this->dic->toolbar()->addComponent($this->ui->button()->standard('‹ ' . $this->txt($langKey), $this->link($action)));
        $this->params(null);
    }

    // ------------------------------------------------------------------
    // levels and texts of a programme, with its two templates

    private function trackForm(int $trackId): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $texts = (new TrackTexts($this->dic->database()))->forTrack($trackId);
        $this->params($trackId);
        $action = $this->formAction('save');
        $this->params(null);
        return $this->ui->input()->container()->form()->standard($action, [
            'texts' => $field->section(array_intersect_key([
                'track_name' => $field->text($this->txt('pr_track_name'), $this->txt('pr_track_name_info'))
                    ->withMaxLength(255)->withValue($texts['track_name']),
                'combination' => $field->text($this->txt('pr_combination'), $this->txt('pr_combination_info'))
                    ->withMaxLength(255)->withValue($texts['combination']),
            ], array_flip($this->usedTexts($trackId))), $this->txt('pr_track_texts')),
        ]);
    }

    /** The levels are set in Allgemein › Bildungsgänge (user decision 2026-12-16); here only shown. */
    private function levelsInfo(int $trackId): string
    {
        $levels = $this->levels()->forTrack($trackId);
        $text = sprintf(
            $this->txt('pr_levels_where'),
            $levels !== [] ? Html::e(implode(', ', array_map(static fn(RiskLevel $l): string => $l->code . ' = ' . $l->name, $levels))) : '–'
        );
        $this->ctrl->setParameter($this->gui, 'xsa_track_id', $trackId);
        $to = $this->ui->button()->standard($this->txt('pr_levels_change'), $this->ctrl->getLinkTarget($this->gui, 'tracks_edit'));
        $this->ctrl->setParameter($this->gui, 'xsa_track_id', null);
        return $this->render($this->ui->messageBox()->info($text)->withButtons([$to]));
    }

    private function edit(?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        $trackId = $this->requestedTrack();
        if ($this->usedTexts($trackId) === []) {
            $this->redirect('show');
        }
        $this->back('show', 'pr_back_tracks', $trackId);
        $html = '<h2>' . $this->e((string) $this->tracks()->title($trackId)) . '</h2>'
            . Intro::html($this->plugin, 'pr_cfg_track_info')
            . $this->levelsInfo($trackId)
            . $this->render($form ?? $this->trackForm($trackId));
        return $html;
    }

    private function save(): string
    {
        $trackId = $this->requestedTrack();
        $form = $this->trackForm($trackId);
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->edit($form);
        }
        // a text that is not shown keeps its value
        $texts = new TrackTexts($this->dic->database());
        $texts->save($trackId, array_map('strval', $data['texts']) + $texts->forTrack($trackId));
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    // ------------------------------------------------------------------
    // the Word template of a programme and group

    /** @return array<string, string> programmes that send letters, id => title */
    private function letterTracks(): array
    {
        $tracks = [];
        foreach ($this->tracks()->all() as $id => $title) {
            if ($this->tracks()->kind($id) !== FullTime::VOCATIONAL) {
                $tracks[(string) $id] = $title;
            }
        }
        return $tracks;
    }

    /** One file for one programme or, with several programmes, for any number of them at once. */
    private function uploadForm(int $trackId, string $group): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $this->params($trackId, $group);
        $action = $this->formAction('saveUpload');
        $this->params(null);
        $inputs = [
            'file' => $field->file(new \ilSchoolAdministrationUploadHandlerGUI(), $this->txt('pr_template_file'), $this->txt('pr_template_file_info'))
                ->withAcceptedMimeTypes(LetterTemplateRepository::MIME_TYPES)
                ->withMaxFiles(1)
                ->withRequired(true),
        ];
        $tracks = $this->letterTracks();
        if (count($tracks) > 1) {
            $inputs['tracks'] = $field->multiSelect($this->txt('pr_template_tracks'), Html::options($tracks), $this->txt('pr_template_tracks_info'))
                ->withRequired(true)
                ->withValue(array_values(array_intersect([(string) $trackId], array_map('strval', array_keys($tracks)))));
        }
        return $this->ui->input()->container()->form()->standard($action, [
            'template' => $field->section(
                $inputs,
                sprintf($this->txt('pr_template_upload_title'), Html::e((string) $this->tracks()->title($trackId)), $this->txt('pr_for_' . $group))
            ),
        ]);
    }

    private function uploadPage(?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        $trackId = $this->requestedTrack();
        $group = $this->requestedGroup();
        $this->back('show', 'pr_back_tracks', $trackId);
        $this->params($trackId, $group);
        $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('pr_template_pick'), $this->link('pick')));
        $this->params(null);
        return $this->render($form ?? $this->uploadForm($trackId, $group));
    }

    private function saveUpload(): string
    {
        $trackId = $this->requestedTrack();
        $group = $this->requestedGroup();
        $form = $this->uploadForm($trackId, $group);
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->uploadPage($form);
        }
        $files = $this->files();
        $rid = (string) (array_values((array) ($data['template']['file'] ?? []))[0] ?? '');
        $fileName = $files->exists($rid) ? $files->getFileName($rid) : '';
        if ($fileName === '' || strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'docx') {
            $files->remove($rid);
            $this->failure($this->txt('pr_template_invalid'));
            return $this->uploadPage($this->uploadForm($trackId, $group));
        }
        $allowed = $this->letterTracks();
        $chosen = array_values(array_filter(
            array_map('intval', (array) ($data['template']['tracks'] ?? [$trackId])),
            static fn(int $id): bool => isset($allowed[(string) $id])
        ));
        foreach ($chosen !== [] ? $chosen : [$trackId] as $i => $id) {
            // every programme has a file of its own, so one can be replaced without the others
            $own = $i === 0 ? $rid : $files->copy($rid);
            $this->useTemplate($id, $group, $this->letters()->add($this->templateName($id, $group), $own, $fileName, $this->dic->user()->getId()));
        }
        $this->templateSaved($files->getContent($rid), $trackId);
    }

    /** Back to the list; names the merge fields the plugin does not know. */
    private function templateSaved(string $docx, int $trackId): never
    {
        $unknown = array_keys(array_filter(
            PrField::suggest(TemplateFieldScanner::scan($docx), $this->levels()->forTrack($trackId)),
            static fn(PrField $f): bool => $f->kind === PrField::COLUMN
        ));
        $this->success('pr_template_saved');
        if ($unknown !== []) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage(
                'info',
                $this->e(sprintf($this->txt('pr_template_unknown'), implode(', ', $unknown))),
                true
            );
        }
        $this->redirect('show');
    }

    private function confirmRemove(): string
    {
        $trackId = $this->requestedTrack();
        $group = $this->requestedGroup();
        $template = $this->letters()->get($this->templates()->templateId($trackId, $group));
        if ($template === null) {
            $this->redirect('show');
        }
        $confirm = new \ilConfirmationGUI();
        $this->params($trackId, $group);
        $confirm->setFormAction($this->formAction('remove'));
        $this->params(null);
        $confirm->setHeaderText($this->txt('pr_template_confirm_remove'));
        $confirm->addItem('group', $group, $this->e($this->tracks()->title($trackId) . ' · ' . $this->txt('pr_for_' . $group) . ': ' . $template['file_name']));
        $confirm->setConfirm($this->txt('pr_template_remove'), $this->cmd('remove'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        return $confirm->getHTML();
    }

    private function remove(): string
    {
        $trackId = $this->requestedTrack();
        $this->useTemplate($trackId, $this->requestedGroup(), 0);
        $this->success('pr_template_removed');
        $this->redirect('show');
    }

    private function pickForm(int $trackId, string $group): \ilPropertyFormGUI
    {
        $this->params($trackId, $group);
        $form = IliasFilePicker::form($this->plugin, $this->formAction('savePick'), $this->txt('pr_template_pick'), $this->txt('pr_template_pick_info'));
        $this->params(null);
        $form->addCommandButton($this->cmd('savePick'), $this->txt('cfg_templates_pick_save'));
        return $form;
    }

    private function pickPage(): string
    {
        $trackId = $this->requestedTrack();
        $this->back('show', 'pr_back_tracks', $trackId);
        return $this->pickForm($trackId, $this->requestedGroup())->getHTML();
    }

    private function savePick(): string
    {
        $trackId = $this->requestedTrack();
        $group = $this->requestedGroup();
        $form = $this->pickForm($trackId, $group);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $refId = IliasFilePicker::selectedRefId($form);
        try {
            $copy = (new IliasTemplateSource($this->dic))->copy($refId);
            if (strtolower(pathinfo($copy['file_name'], PATHINFO_EXTENSION)) !== 'docx') {
                $this->files()->remove($copy['rid']);
                throw new \InvalidArgumentException('docx only');
            }
        } catch (\Throwable) {
            $this->failure($this->txt('pr_template_invalid'));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $this->useTemplate($trackId, $group, $this->letters()->add(
            $this->templateName($trackId, $group),
            $copy['rid'],
            $copy['file_name'],
            $this->dic->user()->getId(),
            $refId,
            $copy['version']
        ));
        $this->templateSaved($this->files()->getContent($copy['rid']), $trackId);
    }

    private function templateName(int $trackId, string $group): string
    {
        return sprintf($this->txt('pr_template_name'), (string) $this->tracks()->title($trackId), $this->txt('pr_for_' . $group));
    }

    /** The new file replaces the old one (its copy is removed); the field assignment starts again. */
    private function useTemplate(int $trackId, string $group, int $templateId): void
    {
        $old = $this->letters()->get($this->templates()->templateId($trackId, $group));
        if ($old !== null) {
            $this->files()->remove((string) $old['rid']);
            $this->letters()->delete((int) $old['id']);
        }
        $this->templates()->setTemplate($trackId, $group, $templateId);
    }

    /** Copies the current version of the ILIAS file; the assignment stays for all fields still there. */
    private function refresh(): string
    {
        $trackId = $this->requestedTrack();
        $group = $this->requestedGroup();
        $template = $this->letters()->get($this->templates()->templateId($trackId, $group));
        if ($template !== null) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage(
                ...\SchoolAdministration\Config\Gui\LetterTemplatesTab::refreshTemplate($this->dic, $this->plugin, $this->letters(), $template)
            );
        }
        $this->redirect('show');
    }

    /** Only a cleaned copy leaves the plugin (no old mail merge values, no author names). */
    private function download(): string
    {
        $file = $this->templateFile($this->requestedTrack(), $this->requestedGroup());
        if ($file === null) {
            $this->redirect('show');
        }
        \ilUtil::deliverData(
            TemplateCleaner::clean($file[1]),
            $file[0],
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        );
        exit;
    }

    /** @return array{0: string, 1: string}|null file name and bytes */
    private function templateFile(int $trackId, string $group): ?array
    {
        $template = $this->letters()->get($this->templates()->templateId($trackId, $group));
        if ($template === null || strtolower(pathinfo((string) $template['file_name'], PATHINFO_EXTENSION)) !== 'docx') {
            return null;
        }
        return $this->files()->exists($template['rid']) ? [(string) $template['file_name'], $this->files()->getContent($template['rid'])] : null;
    }

    // ------------------------------------------------------------------
    // assignment of the merge fields

    /**
     * What may fill a field: a computed value, the cross of a level, a
     * text block, a column of the class master data of the same name, or nothing.
     *
     * @param list<RiskLevel> $levels
     * @return array<string, string>
     */
    private function options(string $fieldName, array $levels): array
    {
        $options = [];
        foreach (PrField::SPECIALS as $special) {
            $options[(new PrField(PrField::SPECIAL, $special))->encode()] = $this->txt('pr_fi_' . $special);
        }
        foreach ($levels as $level) {
            $options[(new PrField(PrField::CROSS, $level->code))->encode()] = sprintf($this->txt('pr_fi_cross'), $level->name);
        }
        $subject = PrField::subjectOfField($fieldName);
        if ($subject !== null) {
            $options[(new PrField(PrField::SUBJECT_CROSS, $subject))->encode()] = sprintf($this->txt('pr_fi_subject_cross'), str_replace('_', ' ', $subject));
        }
        foreach (PrTexts::KEYS as $key) {
            $options[(new PrField(PrField::TEXT_BLOCK, $key))->encode()] = sprintf($this->txt('pr_fi_text'), $this->txt('pr_tb_title_' . $key));
        }
        $options[(new PrField(PrField::COLUMN, $fieldName))->encode()] = sprintf($this->txt('pr_fi_column'), $fieldName);
        $options[(new PrField(PrField::NONE))->encode()] = $this->txt('pr_fi_none');
        return $options;
    }

    /**
     * @param list<array{name: string, instruction: string, hasResult: bool}> $fields
     * @return array{0: \ILIAS\UI\Component\Input\Container\Form\Standard, 1: array<string, string>, 2: list<string>} form, input key => field name, values of the options
     */
    private function fieldsForm(int $trackId, string $group, array $fields): array
    {
        $levels = $this->levels()->forTrack($trackId);
        $current = $this->templates()->fields($trackId, $group) + PrField::suggest($fields, $levels);
        $field = $this->ui->input()->field();
        $inputs = [];
        $names = [];
        $values = [];
        $instructions = [];
        foreach ($fields as $f) {
            $instructions[$f['name']] ??= $f['instruction'];
        }
        $i = 0;
        foreach ($instructions as $name => $instruction) {
            $options = $this->options($name, $levels);
            array_push($values, ...array_map('strval', array_keys($options)));
            $value = ($current[$name] ?? new PrField(PrField::NONE))->encode();
            if (!isset($options[$value])) {
                // e.g. the cross of a level that was removed since
                $value = (new PrField(PrField::NONE))->encode();
            }
            $byline = DateSwitch::hasSwitch($instruction) ? sprintf($this->txt('abs_field_date_format'), Html::e(DateSwitch::picture($instruction))) : null;
            $key = 'f' . $i++;
            $names[$key] = $name;
            $inputs[$key] = $field->select(sprintf($this->txt('pr_fi_word_field'), Html::e($name)), array_combine(array_map(Html::key(...), array_map('strval', array_keys($options))), Html::options(array_values($options))), $byline)
                ->withRequired(true)
                ->withValue(Html::key($value));
        }
        $this->params($trackId, $group);
        $action = $this->formAction('saveFields');
        $this->params(null);
        return [
            $this->ui->input()->container()->form()->standard($action, [
                'fields' => $field->section($inputs, sprintf($this->txt('pr_fields_title'), $this->txt('pr_grp_' . $group))),
            ]),
            $names,
            array_values(array_unique($values)),
        ];
    }

    private function template(?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        $trackId = $this->requestedTrack();
        $group = $this->requestedGroup();
        $this->back('show', 'pr_back_tracks', $trackId);
        $html = '<h2>' . $this->e((string) $this->tracks()->title($trackId) . ' · ' . $this->txt('pr_grp_' . $group)) . '</h2>';
        $file = $this->templateFile($trackId, $group);
        if ($file === null) {
            return $html . $this->info($this->txt('pr_template_missing'));
        }
        $this->params($trackId, $group);
        $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('pr_template_download'), $this->link('download')));
        $this->params(null);
        $fields = TemplateFieldScanner::scan($file[1]);
        $preview = $this->preview($file, $fields);
        if ($fields === []) {
            return $html . $this->info($this->txt('pr_fields_none')) . $preview;
        }
        $notes = $this->templates()->fields($trackId, $group) === [] ? $this->info($this->txt('pr_fields_suggested')) : '';
        return $html . Intro::html($this->plugin, 'pr_fields_info') . $notes
            . $this->render($form ?? $this->fieldsForm($trackId, $group, $fields)[0]) . $preview;
    }

    /**
     * The text of the template with its merge fields marked.
     *
     * @param array{0: string, 1: string} $file
     * @param list<array{name: string, instruction: string, hasResult: bool}> $fields
     */
    private function preview(array $file, array $fields): string
    {
        $values = [];
        foreach (array_values(array_unique(array_column($fields, 'name'))) as $i => $name) {
            $values[$name] = LetterPreview::mark($i, '«' . $name . '»');
        }
        try {
            $html = LetterPreview::html(
                (new TemplateMerger($file[1], $file[0]))->merge([new Letter($values)]),
                static fn(int $i, string $value): string => '<mark>' . $value . '</mark>'
            );
        } catch (\Throwable) {
            return '';
        }
        return $this->render($this->ui->panel()->standard($this->txt('pr_template_preview'), $this->ui->legacy($html)));
    }

    private function saveFields(): string
    {
        $trackId = $this->requestedTrack();
        $group = $this->requestedGroup();
        $file = $this->templateFile($trackId, $group);
        if ($file === null) {
            $this->redirect('show');
        }
        [$form, $names, $values] = $this->fieldsForm($trackId, $group, TemplateFieldScanner::scan($file[1]));
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->template($form);
        }
        $assignment = [];
        foreach ($names as $key => $name) {
            $assignment[$name] = PrField::decode(Html::unkey((string) ($data['fields'][$key] ?? ''), $values));
        }
        $this->templates()->saveFields($trackId, $group, $assignment);
        $this->success('cfg_saved');
        $this->params($trackId, $group);
        $this->redirect('template');
    }
}
