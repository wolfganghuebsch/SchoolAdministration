<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\RetentionService;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\UI\ListTable;

/**
 * Modules › trainer consultation day › "Aufbewahrung": automatic deletion
 * of the uploaded files of the consultation days and the entries that are
 * due. Module-specific, so it lives in the module (user decision
 * 2026-12-16); the cron status is in the general "Datenschutz".
 */
final class PrivacyTab extends ConfigTab
{
    public function getId(): string
    {
        return 'privacy';
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'save' => $this->save(),
            default => $this->show(),
        };
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $service = $this->service();
        $accounts = $this->accounts();
        $field = $this->ui->input()->field();
        return $this->form([
            'privacy' => $field->section([
                'enabled' => $field->checkbox($this->txt('cfg_privacy_enabled'), $this->txt('cfg_privacy_enabled_info'))
                    ->withValue($service->isEnabled()),
                'days' => $field->numeric($this->txt('cfg_privacy_days'), $this->txt('cfg_privacy_days_info'))
                    ->withRequired(true)
                    ->withValue($service->getDays())
                    ->withAdditionalTransformation($this->dic->refinery()->int()->isGreaterThanOrEqual(0)),
            ], $this->txt('cfg_privacy_files')),
            'accounts' => $field->section([
                'enabled' => $field->checkbox($this->txt('cfg_privacy_accounts_enabled'), $this->txt('cfg_privacy_accounts_enabled_info'))
                    ->withValue($accounts->isEnabled()),
                'days' => $field->numeric($this->txt('cfg_privacy_accounts_days'), $this->txt('cfg_privacy_accounts_days_info'))
                    ->withRequired(true)
                    ->withValue($accounts->getDays())
                    ->withAdditionalTransformation($this->dic->refinery()->int()->isGreaterThanOrEqual(0)),
            ], $this->txt('cfg_privacy_accounts')),
        ]);
    }

    private function show(): string
    {
        return $this->render($this->buildForm()) . $this->renderStatus();
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form) . $this->renderStatus();
        }
        $this->service()->save((bool) ($data['privacy']['enabled'] ?? false), (int) $data['privacy']['days']);
        $this->accounts()->save((bool) ($data['accounts']['enabled'] ?? false), (int) $data['accounts']['days']);
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    private function renderStatus(): string
    {
        $service = $this->service();
        $accounts = $this->accounts();
        $html = $accounts->isEnabled()
            ? $this->info($this->e(sprintf($this->txt('cfg_privacy_accounts_due'), count($accounts->dueAccounts()))))
            : '';
        $due = $service->getDueEntries();
        if ($due === []) {
            return $html . '<h3>' . $this->e($this->txt('cfg_privacy_due')) . '</h3>'
                . $this->info($this->txt('cfg_privacy_due_none'));
        }
        $rows = array_map(static fn(array $o) => [
            'id' => (string) $o['entry_id'],
            'data' => [
                'object' => ListTable::text($o['title']),
                'date' => new \DateTimeImmutable($o['event_date']),
                'sources' => $o['sources'],
            ],
            'sort' => ['object' => $o['title']],
        ], $due);
        $column = $this->ui->table()->column();
        $table = new ListTable('xsa_privacy_due', $this->txt('cfg_privacy_due'), [
            'object' => $column->text($this->txt('cfg_privacy_object')),
            'date' => $column->date($this->txt('event_date'), $this->dic->user()->getDateFormat()),
            'sources' => $column->number($this->txt('cfg_privacy_sources')),
        ], $rows);
        return $html . '<p>' . $this->e($this->txt('cfg_privacy_due_info')) . '</p>' . $table->render();
    }

    private function accounts(): \SchoolAdministration\Accounts\AccountRetention
    {
        return new \SchoolAdministration\Accounts\AccountRetention($this->dic->database());
    }

    private function service(): RetentionService
    {
        return new RetentionService(new Settings(), $this->dic->database());
    }
}
