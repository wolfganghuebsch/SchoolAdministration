<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Accounts\AccountScope;
use SchoolAdministration\Accounts\AccountService;
use SchoolAdministration\Accounts\LoginName;
use SchoolAdministration\Accounts\StartPassword;
use SchoolAdministration\Config\StartPasswordFormat;
use SchoolAdministration\Config\AccountAccess;
use SchoolAdministration\Config\AccountDefaults;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\AccountListRefresh;
use SchoolAdministration\UI\AccountRefresh;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\ListTable;

/**
 * "Accounts & access" > "Local accounts" (installation-wide, plugin
 * administrators only): settings of the pre-created accounts (login
 * prefix, access period) and ALL accounts the plugin created or took over
 * (mapping xsa_account), with filter and "Delete". Accounts the plugin did
 * not create never appear.
 */
final class AccountsTab extends ConfigTab
{
    private const NS = 'xsa_cfg_acc';
    private const PARAM_STATUS = 'xsa_acc_status';
    private const PARAM_ENTRY = 'xsa_acc_entry';
    private const STATUS = ['all', 'never', 'expired'];
    private const NS_FOUND = 'xsa_cfg_acc_found';

    /** @var list<array{usr_id: int, entry_id: int, key: string, company: string}> result of "Refresh from the database" */
    private array $found = [];

    public function getId(): string
    {
        return 'accounts';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'saveSettings' => $this->saveSettings(),
            'saveDefaults' => $this->saveDefaults(),
            'applyDefaults' => $this->applyDefaults(),
            'action' => $this->tableAction(),
            'delete' => $this->delete(),
            'refresh' => $this->refresh(),
            'takeFound' => $this->takeFound(),
            default => $this->show(),
        };
    }

    /** Login prefix and access period of the pre-created accounts. */
    private function settingsForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $service = new AccountAccess();
        $field = $this->ui->input()->field();
        $refinery = $this->dic->refinery();
        return $this->ui->input()->container()->form()->standard($this->formAction('saveSettings'), [
            'acc' => $field->section([
                'prefix' => $field->text($this->txt('tp_login_prefix'), $this->txt('tp_login_prefix_info'))
                    ->withMaxLength(LoginName::PREFIX_LENGTH)
                    ->withValue(AccountAccess::loginPrefix()),
                'prefix_el' => $field->text($this->txt('tp_login_prefix_el'), $this->txt('tp_login_prefix_el_info'))
                    ->withMaxLength(LoginName::PREFIX_LENGTH)
                    ->withValue(AccountAccess::loginPrefix(true)),
                'days' => $field->numeric($this->txt('tp_access_days'), $this->txt('tp_access_days_info'))
                    ->withRequired(true)
                    ->withValue($service->accessDays())
                    ->withAdditionalTransformation($refinery->int()->isGreaterThanOrEqual(1))
                    ->withAdditionalTransformation($refinery->int()->isLessThanOrEqual(365)),
                'pw_format' => $field->radio($this->txt('acc_pw_format'), $this->txt('acc_pw_format_info'))
                    ->withOption(StartPasswordFormat::DIGITS, $this->txt('acc_pw_format_digits'))
                    ->withOption(StartPasswordFormat::MIXED, $this->txt('acc_pw_format_mixed'))
                    ->withRequired(true)
                    ->withValue(StartPasswordFormat::format()),
                'pw_length' => $field->numeric($this->txt('acc_pw_length'), $this->pwLengthInfo())
                    ->withRequired(true)
                    ->withValue(StartPasswordFormat::length())
                    ->withAdditionalTransformation($refinery->int()->isGreaterThanOrEqual(StartPasswordFormat::MIN_LENGTH))
                    ->withAdditionalTransformation($refinery->int()->isLessThanOrEqual(StartPasswordFormat::MAX_LENGTH)),
            ], $this->txt('acc_settings_title')),
        ]);
    }

    private function saveSettings(): string
    {
        $form = $this->settingsForm()->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->render($form);
        }
        $service = new AccountAccess();
        $service->saveLoginPrefix((string) ($data['acc']['prefix'] ?? ''));
        $service->saveLoginPrefix((string) ($data['acc']['prefix_el'] ?? ''), true);
        $service->saveAccessDays((int) $data['acc']['days']);
        StartPasswordFormat::save((string) ($data['acc']['pw_format'] ?? ''), (int) ($data['acc']['pw_length'] ?? 0));
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    /**
     * Byline of the length: an example of the saved format and whether the
     * password rules of ILIAS accept it (else a password following them).
     */
    private function pwLengthInfo(): string
    {
        $example = StartPassword::ofFormat(StartPasswordFormat::format(), StartPasswordFormat::length());
        $ok = \ilSecuritySettingsChecker::isPassword($example);
        return sprintf($this->txt('acc_pw_length_info'), StartPasswordFormat::MIN_LENGTH, StartPasswordFormat::MAX_LENGTH)
            . ' ' . $this->txt($ok ? 'acc_pw_rules_ok' : 'acc_pw_rules_not_ok');
    }

    /** Defaults of new plugin accounts: questions after the login, profile, mail, language. */
    private function defaultsForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $d = new AccountDefaults();
        $field = $this->ui->input()->field();
        $languages = [];
        foreach (AccountDefaults::LANGUAGES as $lang) {
            $languages[$lang] = $this->txt('acc_def_lang_' . $lang);
        }
        return $this->ui->input()->container()->form()->standard($this->formAction('saveDefaults'), [
            'def' => $field->section([
                'skip_password' => $field->checkbox($this->txt('acc_def_skip_password'), $this->txt('acc_def_skip_password_info'))
                    ->withValue($d->skipPassword()),
                'skip_profile' => $field->checkbox($this->txt('acc_def_skip_profile'), $this->txt('acc_def_skip_profile_info'))
                    ->withValue($d->skipProfile()),
                'hide_profile' => $field->checkbox($this->txt('acc_def_hide_profile'), $this->txt('acc_def_hide_profile_info'))
                    ->withValue($d->hideProfile()),
                'mail' => $field->checkbox($this->txt('acc_def_mail'), $this->txt('acc_def_mail_info'))
                    ->withValue($d->mailToEmail()),
                'lang' => $field->select($this->txt('acc_def_lang'), $languages, $this->txt('acc_def_lang_info'))
                    ->withRequired(true)
                    ->withValue($d->language()),
                'delete_mail' => $field->checkbox($this->txt('acc_def_delete_mail'), $this->txt('acc_def_delete_mail_info'))
                    ->withValue($d->deleteMail()),
            ], $this->txt('acc_def_title'), $this->txt('acc_def_info')),
        ]);
    }

    private function saveDefaults(): string
    {
        $form = $this->defaultsForm()->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->render($form);
        }
        $d = $data['def'];
        (new AccountDefaults())->save((bool) $d['skip_password'], (bool) $d['skip_profile'], (bool) $d['hide_profile'], (bool) $d['mail'], (string) $d['lang'], (bool) $d['delete_mail']);
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    /** Applies the defaults to the existing pre-created accounts. */
    private function applyDefaults(): string
    {
        $count = (new AccountService($this->dic->database()))->applyDefaults();
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('acc_def_applied'), $count), true);
        $this->redirect('show');
    }

    private function show(): string
    {
        $status = $this->param(self::PARAM_STATUS, 'all');
        $status = in_array($status, self::STATUS, true) ? $status : 'all';
        $entryFilter = (int) $this->param(self::PARAM_ENTRY, '0');
        $repo = new AccountRepository($this->dic->database());
        $rows = $repo->all();

        // filter by object/entry: dropdown with the entries that have accounts
        $entries = [];
        foreach ($rows as $row) {
            $entries[$row['entry_id']] ??= $this->entryLabel($row['obj_id'], $row['entry_id']);
        }
        $html = $this->info($this->txt('acc_admin_info')) . $this->render($this->settingsForm())
            . $this->render($this->defaultsForm())
            . '<p>' . $this->render($this->ui->button()->standard($this->txt('acc_def_apply'), $this->link('applyDefaults'))) . ' '
            . $this->e($this->txt('acc_def_apply_info')) . '</p>'
            . '<h3>' . $this->e($this->txt('acc_list_title')) . '</h3>'
            . AccountRefresh::button($this->plugin, $this->formAction('refresh'), $this->cmd('refresh'))
            . $this->filters($status, $entryFilter, $entries);
        $found = AccountRefresh::foundTable(
            $this->plugin,
            $this->found,
            $this->ctrl->getLinkTarget($this->gui, $this->cmd('takeFound')),
            self::NS_FOUND,
            fn(int $entryId) => $this->entryLabel((new EntryRepository($this->dic->database()))->objIdOf($entryId), $entryId)
        );

        $pools = [];
        $bookings = [];
        $records = [];
        foreach ($rows as $usrId => $row) {
            if ($entryFilter > 0 && $row['entry_id'] !== $entryFilter) {
                continue;
            }
            $info = AccountService::info($usrId);
            if (!$info['exists']) {
                continue;
            }
            $expired = $info['until'] !== null && $info['until'] < time();
            if (($status === 'never' && $info['last_login'] !== '') || ($status === 'expired' && !$expired)) {
                continue;
            }
            if (!isset($pools[$row['entry_id']])) {
                $pools[$row['entry_id']] = (new BookingSetupRepository($this->dic->database()))->get($row['entry_id'])->poolRefId;
                $bookings[$row['entry_id']] = AccountService::bookingCounts($pools[$row['entry_id']]);
            }
            $objRef = $this->refOf($row['obj_id']);
            $label = $entries[$row['entry_id']];
            $records[] = [
                'id' => (string) $usrId,
                'data' => [
                    'login' => ListTable::text($info['login']),
                    'firstname' => ListTable::text($info['firstname']),
                    'lastname' => ListTable::text($info['lastname']),
                    'company' => ListTable::text($row['label'] . match ($row['origin']) {
                        AccountRepository::ORIGIN_CODE => ' (' . $this->txt('acc_origin_code') . ')',
                        AccountRepository::ORIGIN_FOUND => ' (' . $this->txt('acc_origin_found') . ')',
                        default => '',
                    }),
                    'entry' => $objRef > 0
                        ? $this->ui->link()->standard(ListTable::text($label), \ilLink::_getStaticLink($objRef))->withOpenInNewViewport(true)
                        : $this->ui->link()->standard(ListTable::text($label), '#')->withDisabled(true),
                    'created' => ListTable::text($row['created'] > 0 ? date('d.m.Y', $row['created']) : ''),
                    'until' => ListTable::text($info['until'] !== null ? date('d.m.Y', $info['until']) . ($expired ? ' (' . $this->txt('acc_expired') . ')' : '') : $this->txt('acc_unlimited')),
                    'last' => ListTable::text($info['last_login'] !== '' ? date('d.m.Y H:i', (int) strtotime($info['last_login'])) : $this->txt('acc_never')),
                    'profile' => $info['profile_complete'],
                    'bookings' => $bookings[$row['entry_id']][$usrId] ?? 0,
                ],
                'sort' => [
                    'entry' => $label,
                    'created' => $row['created'],
                    'until' => $info['until'] ?? PHP_INT_MAX,
                    'last' => $info['last_login'],
                ],
            ];
        }
        if ($records === []) {
            return $html . $this->info($this->txt('acc_admin_none')) . $found;
        }
        $column = $this->ui->table()->column();
        $table = (new ListTable('xsa_cfg_accounts', $this->txt('cfg_tab_accounts'), [
            'login' => $column->text($this->txt('acc_login')),
            'firstname' => $column->text($this->lng('firstname')),
            'lastname' => $column->text($this->lng('lastname')),
            'company' => $column->text($this->txt('acc_company')),
            'entry' => $column->link($this->txt('acc_entry')),
            'created' => $column->text($this->txt('acc_created_on')),
            'until' => $column->text($this->txt('acc_until')),
            'last' => $column->text($this->txt('acc_last_login')),
            'profile' => $column->boolean($this->txt('acc_profile_done'), $this->lng('yes'), $this->lng('no')),
            'bookings' => $column->number($this->txt('acc_bookings')),
        ], $records, 100))
            ->withStandardAction('delete', $this->txt('acc_delete'), $this->ctrl->getLinkTarget($this->gui, $this->cmd('action')), self::NS);
        return $html . $table->render() . $found;
    }

    /** "Refresh from the database" (POST): one message, found accounts as a second table. */
    private function refresh(): string
    {
        if ($this->dic->http()->request()->getMethod() !== 'POST') {
            $this->redirect('show');
        }
        $result = (new AccountListRefresh($this->dic->database()))->run(null);
        $this->found = $result['found'];
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', AccountRefresh::message($this->plugin, $result));
        return $this->show();
    }

    /** "Take over" in the table of found accounts. */
    private function takeFound(): string
    {
        $ids = array_map('intval', ListTable::getRequestedIds(self::NS_FOUND));
        $count = (new AccountListRefresh($this->dic->database()))->takeOver($ids, null);
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('acc_found_taken'), $count), true);
        $this->redirect('show');
    }

    /** View control (status) and dropdown (object/entry), core UI. */
    private function filters(string $status, int $entryFilter, array $entries): string
    {
        $modes = [];
        foreach (self::STATUS as $s) {
            $this->ctrl->setParameter($this->gui, self::PARAM_STATUS, $s);
            $this->ctrl->setParameter($this->gui, self::PARAM_ENTRY, $entryFilter);
            $modes[$this->txt('acc_filter_' . $s)] = $this->link('show');
        }
        $items = [];
        foreach ([0 => $this->txt('acc_filter_all_entries')] + $entries as $id => $label) {
            $this->ctrl->setParameter($this->gui, self::PARAM_STATUS, $status);
            $this->ctrl->setParameter($this->gui, self::PARAM_ENTRY, $id);
            $items[] = $this->ui->button()->shy(Html::e($label), $this->link('show'));
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_STATUS, null);
        $this->ctrl->setParameter($this->gui, self::PARAM_ENTRY, null);
        $current = $entryFilter > 0 && isset($entries[$entryFilter]) ? $entries[$entryFilter] : $this->txt('acc_filter_all_entries');
        return '<p>' . $this->render($this->ui->viewControl()->mode($modes, $this->txt('acc_filter'))->withActive($this->txt('acc_filter_' . $status)))
            . ' ' . $this->render($this->ui->dropdown()->standard($items)->withLabel(Html::e($current))) . '</p>';
    }

    private function tableAction(): string
    {
        $ids = AccountScope::filter(ListTable::getRequestedIds(self::NS), (new AccountRepository($this->dic->database()))->all());
        if ($ids === []) {
            $this->failure($this->txt('acc_none_selected'), true);
            $this->redirect('show');
        }
        // one row of buttons, with "notify by e-mail" (only for this delete)
        $items = [];
        foreach ($ids as $usrId) {
            $info = AccountService::info($usrId);
            $items[] = ['name' => 'usr_ids[]', 'value' => (string) $usrId, 'label' => $info['login'] . ' – ' . trim($info['firstname'] . ' ' . $info['lastname'])];
        }
        return \SchoolAdministration\UI\DeleteForm::build(
            $this->plugin,
            $this->formAction('delete'),
            $this->cmd('delete'),
            $this->cmd('show'),
            $this->txt('acc_delete_confirm'),
            $items,
            true
        )->getHTML();
    }

    private function delete(): string
    {
        $post = $this->dic->http()->wrapper()->post();
        $ids = $post->has('usr_ids')
            ? $post->retrieve('usr_ids', $this->dic->refinery()->kindlyTo()->listOf($this->dic->refinery()->kindlyTo()->int()))
            : [];
        // AccountService only deletes accounts in the plugin's mapping
        $notify = \SchoolAdministration\UI\DeleteForm::notifyRequested();
        $count = (new AccountService($this->dic->database()))->delete($ids, null, $notify);
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt($notify ? 'acc_deleted' : 'acc_deleted_no_mail'), $count), true);
        $this->redirect('show');
    }

    private function entryLabel(int $objId, int $entryId): string
    {
        $entry = (new EntryRepository($this->dic->database()))->get($entryId, $objId);
        return \ilObject::_lookupTitle($objId) . ' › ' . ($entry !== null ? $entry->title : '#' . $entryId);
    }

    private function refOf(int $objId): int
    {
        foreach (\ilObject::_getAllReferences($objId) as $refId) {
            if (!\ilObject::_isInTrash((int) $refId)) {
                return (int) $refId;
            }
        }
        return 0;
    }

    private function param(string $name, string $default): string
    {
        $query = $this->dic->http()->wrapper()->query();
        return $query->has($name) ? $query->retrieve($name, $this->dic->refinery()->kindlyTo()->string()) : $default;
    }
}
