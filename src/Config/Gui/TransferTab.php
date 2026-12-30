<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use ILIAS\Filesystem\Stream\Streams;
use SchoolAdministration\Config\Transfer\SettingsPackage;
use SchoolAdministration\Config\Transfer\TransferSpec;
use SchoolAdministration\UI\Intro;

/**
 * System › "Einstellungen sichern" (user decision 2026-12-17): download
 * all settings of the administration as one file, upload such a file
 * (preview first: what is new, changed, the same; nothing changes before
 * "Übernehmen").
 */
final class TransferTab extends ConfigTab
{
    private const SESSION = 'xsa_transfer_zip';

    public function getId(): string
    {
        return 'transfer';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function readActions(): array
    {
        return ['show'];
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'export' => $this->export(),
            'check' => $this->check(),
            'preview' => $this->preview(),
            'apply' => $this->apply(),
            'cancel' => $this->cancel(),
            default => $this->show(),
        };
    }

    private function package(): SettingsPackage
    {
        return new SettingsPackage($this->dic->database(), $this->dic->resourceStorage(), $this->plugin, (int) $this->dic->user()->getId());
    }

    private function show(?\ilPropertyFormGUI $import = null): string
    {
        // an upload left without "Übernehmen" or "Abbrechen" is not kept longer than an hour
        $path = $this->stored();
        if ($path !== null && (int) filemtime($path) < time() - 3600) {
            $this->forget();
        }
        $export = new \ilPropertyFormGUI();
        $export->setFormAction($this->formAction('export'));
        // the answer is a download: the page stays, and ILIAS would lock every form on it ("Prüfen" did nothing)
        $export->setPreventDoubleSubmission(false);
        $export->setTitle($this->txt('tr_export'));
        $export->setDescription($this->txt('tr_export_info'));
        $contacts = new \ilCheckboxInputGUI($this->txt('tr_contacts'), 'contacts');
        $contacts->setInfo($this->txt('tr_contacts_info'));
        $export->addItem($contacts);
        $export->addCommandButton($this->cmd('export'), $this->txt('tr_download'));

        return Intro::html($this->plugin, 'tr_info') . $export->getHTML() . ($import ?? $this->importForm())->getHTML();
    }

    private function importForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('check'));
        $form->setMultipart(true);
        $form->setTitle($this->txt('tr_import'));
        $form->setDescription($this->txt('tr_import_info'));
        $file = new \ilFileInputGUI($this->txt('tr_file'), 'package');
        $file->setSuffixes(['zip']);
        $file->setRequired(true);
        $form->addItem($file);
        $form->addCommandButton($this->cmd('check'), $this->txt('tr_check'));
        return $form;
    }

    private function export(): never
    {
        $body = $this->dic->http()->request()->getParsedBody();
        $bytes = $this->package()->export(!empty($body['contacts']));
        $http = $this->dic->http();
        $http->saveResponse($http->response()
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', 'attachment; filename="SchoolAdministration_' . $this->txt('tr_filename') . '_' . date('Y-m-d') . '.zip"')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody(Streams::ofString($bytes)));
        $http->sendResponse();
        $http->close();
        exit;
    }

    /** Keeps the upload until "Übernehmen" or "Abbrechen" and shows the preview. */
    private function check(): string
    {
        $form = $this->importForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->show($form);
        }
        $upload = $this->dic->upload();
        if (!$upload->hasBeenProcessed()) {
            $upload->process();
        }
        $path = '';
        foreach ($upload->getResults() as $result) {
            if ($result->isOK() && str_ends_with(mb_strtolower($result->getName()), '.zip')) {
                $path = $result->getPath();
                break;
            }
        }
        try {
            if ($path === '') {
                throw new \InvalidArgumentException('missing');
            }
            SettingsPackage::read($path);
            $this->forget();
            $keep = \ilFileUtils::ilTempnam();
            if (!copy($path, $keep)) {
                throw new \RuntimeException('copy');
            }
            \ilSession::set(self::SESSION, $keep);
        } catch (\Throwable) {
            $this->failure($this->txt('tr_invalid'));
            return $this->show();
        }
        $this->redirect('preview');
    }

    private function stored(): ?string
    {
        $path = (string) \ilSession::get(self::SESSION);
        return $path !== '' && is_file($path) ? $path : null;
    }

    private function forget(): void
    {
        $path = $this->stored();
        if ($path !== null) {
            @unlink($path);
        }
        \ilSession::clear(self::SESSION);
    }

    /** @return array<string, mixed>|null the package, null (message given, upload forgotten) if it cannot be read */
    private function readStored(string $path): ?array
    {
        try {
            return SettingsPackage::read($path);
        } catch (\Throwable) {
            $this->forget();
            $this->failure($this->txt('tr_invalid'), true);
            return null;
        }
    }

    private function preview(): string
    {
        $path = $this->stored();
        $data = $path !== null ? $this->readStored($path) : null;
        if ($path === null || $data === null) {
            $this->redirect('show');
        }
        try {
            $plan = $this->package()->run($data, $path, TransferSpec::SECTIONS, false);
        } catch (\Throwable) {
            $this->forget();
            $this->failure($this->txt('tr_invalid'), true);
            $this->redirect('show');
        }
        $html = '<p>' . $this->e(sprintf(
            $this->txt('tr_preview_from'),
            (string) ($data['plugin'] ?? '?'),
            date('d.m.Y H:i', (int) strtotime((string) ($data['created'] ?? 'now')))
        )) . '</p>';
        $html .= $this->render($this->ui->messageBox()->info($this->txt('tr_backup_first'))
            ->withButtons([$this->ui->button()->standard($this->txt('tr_backup_link'), $this->link('show'))]));
        if ($plan['warnings'] !== []) {
            $html .= $this->render($this->ui->messageBox()->info(
                $this->e($this->txt('tr_warnings')) . '<ul><li>' . implode('</li><li>', array_map([$this, 'e'], $plan['warnings'])) . '</li></ul>'
            ));
        }
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('apply'));
        $form->setTitle($this->txt('tr_preview'));
        $form->setDescription($this->txt('tr_nothing_deleted'));
        foreach ($plan['sections'] as $section => $c) {
            if ($c['new'] + $c['changed'] + $c['same'] === 0) {
                continue;
            }
            $box = new \ilCheckboxInputGUI($this->txt('tr_sec_' . $section), 'sec_' . $section);
            $box->setChecked($section !== 'contacts' && $c['new'] + $c['changed'] > 0);
            $box->setInfo(sprintf($this->txt('tr_counts'), $c['new'], $c['changed'], $c['same']) . ' ' . $this->txt('tr_sec_' . $section . '_info'));
            $form->addItem($box);
        }
        $form->addCommandButton($this->cmd('apply'), $this->txt('tr_apply'));
        $form->addCommandButton($this->cmd('cancel'), $this->lng('cancel'));
        return $html . $form->getHTML();
    }

    private function apply(): never
    {
        $path = $this->stored();
        $data = $path !== null ? $this->readStored($path) : null;
        if ($path === null || $data === null) {
            $this->redirect('show');
        }
        $body = $this->dic->http()->request()->getParsedBody();
        $sections = array_values(array_filter(TransferSpec::SECTIONS, static fn(string $s): bool => is_array($body) && !empty($body['sec_' . $s])));
        try {
            // all or nothing: a failure changes nothing
            $result = $this->package()->run($data, $path, $sections, true);
        } catch (\Throwable $e) {
            $this->dic->logger()->root()->warning('xsa settings import: ' . $e->getMessage());
            $this->forget();
            $this->failure($this->txt('tr_failed'), true);
            $this->redirect('show');
        }
        $this->forget();
        $changed = 0;
        foreach ($sections as $section) {
            $changed += $result['sections'][$section]['new'] + $result['sections'][$section]['changed'];
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('tr_applied'), $changed), true);
        $this->redirect('show');
    }

    private function cancel(): never
    {
        $this->forget();
        $this->redirect('show');
    }
}
