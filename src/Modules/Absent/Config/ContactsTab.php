<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\Absent\Data\ContactRepository;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Modules › Absentismus › Ansprechpersonen: social workers and other
 * contact persons a procedure step can name (documented only: no mail and
 * no access to the procedure).
 */
final class ContactsTab extends ConfigTab
{
    private const NS_CONTACT = 'xsa_abscon';
    private const PARAM_CONTACT = 'abs_contact';

    public function getId(): string
    {
        return 'abscontacts';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'editContact' => $this->render($this->contactForm($this->requestedContact())),
            'saveContact' => $this->saveContact(),
            'confirmDeleteContact' => $this->confirmDelete(),
            'deleteContact' => $this->delete(),
            default => $this->show(),
        };
    }

    private function repo(): ContactRepository
    {
        return new ContactRepository($this->dic->database());
    }

    private function show(): string
    {
        $column = $this->ui->table()->column();
        $forms = (new SchoolFormRepository($this->dic->database()))->all();
        $html = Intro::html($this->plugin, 'abs_cfg_contacts_info');

        $addContact = $this->ui->button()->standard($this->txt('abs_contact_add'), $this->link('editContact'));
        $contacts = $this->repo()->contacts();
        if ($contacts === []) {
            $html .= '<h3>' . $this->e($this->txt('abs_contacts')) . '</h3>'
                . $this->render($this->ui->messageBox()->info($this->txt('abs_contacts_none'))->withButtons([$addContact]));
        } else {
            $records = [];
            foreach ($contacts as $c) {
                $formNames = array_values(array_intersect_key($forms, array_flip($c['forms'])));
                $records[] = [
                    'id' => (string) $c['id'],
                    'data' => [
                        'name' => ListTable::text($c['full_name']),
                        'active' => ListTable::text($this->lng($c['active'] ? 'yes' : 'no')),
                        'role' => ListTable::text($c['role']),
                        'account' => ListTable::text($c['usr_id'] > 0 ? (string) \ilObjUser::_lookupLogin($c['usr_id']) : '–'),
                        'reach' => ListTable::text(trim($c['email'] . ' ' . $c['phone'])),
                        'forms' => ListTable::text($formNames === [] ? $this->txt('abs_all_forms') : implode(', ', $formNames)),
                    ],
                    'sort' => ['name' => $c['full_name']],
                ];
            }
            $html .= $this->render($addContact) . (new ListTable('xsa_abs_contacts', $this->txt('abs_contacts'), [
                'name' => $column->text($this->txt('abs_contact_name')),
                'active' => $column->text($this->txt('abs_contact_active')),
                'role' => $column->text($this->txt('abs_contact_role')),
                'account' => $column->text($this->txt('abs_contact_account')),
                'reach' => $column->text($this->txt('abs_contact_reach')),
                'forms' => $column->text($this->txt('abs_school_forms')),
            ], $records))
                ->withRowAction('edit', $this->lng('edit'), $this->link('editContact'), self::NS_CONTACT)
                ->withRowAction('delete', $this->lng('delete'), $this->link('confirmDeleteContact'), self::NS_CONTACT)
                ->render();
        }

        return $html;
    }

    private function requestedId(string $ns, string $param): int
    {
        $id = ListTable::getRequestedId($ns);
        return $id > 0 ? $id : $this->queryInt($param);
    }

    /** @return array{id: int, full_name: string, role: string, usr_id: int, email: string, phone: string, forms: list<int>, active: bool}|null */
    private function requestedContact(): ?array
    {
        return $this->repo()->contact($this->requestedId(self::NS_CONTACT, self::PARAM_CONTACT));
    }

    private function contactForm(?array $contact): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $refinery = $this->dic->refinery();
        $forms = [];
        foreach ((new SchoolFormRepository($this->dic->database()))->all() as $id => $title) {
            $forms[(string) $id] = Html::e($title);
        }
        $login = ($contact['usr_id'] ?? 0) > 0 ? (string) \ilObjUser::_lookupLogin($contact['usr_id']) : '';
        $inputs = [
            'name' => $field->text($this->txt('abs_contact_name'), $this->txt('abs_contact_name_info'))->withRequired(true)
                ->withMaxLength(255)->withValue($contact['full_name'] ?? ''),
            'active' => $field->checkbox($this->txt('abs_contact_active'), $this->txt('abs_contact_active_info'))
                ->withValue($contact['active'] ?? true),
            'role' => $field->text($this->txt('abs_contact_role'), $this->txt('abs_contact_role_info'))->withMaxLength(255)
                ->withValue($contact['role'] ?? ''),
            'login' => $field->text($this->txt('abs_contact_account'), $this->txt('abs_contact_account_info'))->withMaxLength(80)
                ->withValue($login)
                ->withAdditionalTransformation($refinery->custom()->constraint(
                    static fn($v): bool => trim((string) $v) === '' || \ilObjUser::_lookupId(trim((string) $v)) !== null,
                    $this->txt('abs_contact_account_unknown')
                )),
            'email' => $field->text($this->txt('abs_contact_email'), $this->txt('abs_contact_email_info'))->withMaxLength(255)
                ->withValue($contact['email'] ?? '')
                ->withAdditionalTransformation($refinery->custom()->constraint(
                    static fn($v): bool => trim((string) $v) === '' || filter_var(trim((string) $v), FILTER_VALIDATE_EMAIL) !== false,
                    $this->txt('abs_contact_email_invalid')
                )),
            'phone' => $field->text($this->txt('abs_contact_phone'), $this->txt('abs_contact_phone_info'))->withMaxLength(64)
                ->withValue($contact['phone'] ?? ''),
        ];
        if ($forms !== []) {
            $inputs['forms'] = $field->multiSelect($this->txt('abs_school_forms'), $forms, $this->txt('abs_contact_forms_info'))
                ->withValue(array_values(array_intersect(array_map('strval', $contact['forms'] ?? []), array_keys($forms))));
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_CONTACT, $contact['id'] ?? 0);
        $action = $this->formAction('saveContact');
        $this->ctrl->setParameter($this->gui, self::PARAM_CONTACT, null);
        return $this->ui->input()->container()->form()->standard($action, [
            'contact' => $field->section($inputs, $this->txt($contact === null ? 'abs_contact_add' : 'abs_contact_edit')),
        ]);
    }

    private function saveContact(): string
    {
        $contact = $this->requestedContact();
        $form = $this->contactForm($contact);
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        $d = $data['contact'];
        $login = trim((string) ($d['login'] ?? ''));
        $this->repo()->saveContact(
            (int) ($contact['id'] ?? 0),
            (string) $d['name'],
            (string) ($d['role'] ?? ''),
            $login !== '' ? (int) \ilObjUser::_lookupId($login) : 0,
            (string) ($d['email'] ?? ''),
            (string) ($d['phone'] ?? ''),
            array_map('intval', is_array($d['forms'] ?? null) ? $d['forms'] : []),
            (bool) ($d['active'] ?? false)
        );
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    private function confirmDelete(): string
    {
        $contact = $this->requestedContact();
        if ($contact === null) {
            $this->redirect('show');
        }
        $confirm = new \ilConfirmationGUI();
        $this->ctrl->setParameter($this->gui, self::PARAM_CONTACT, $contact['id']);
        $confirm->setFormAction($this->formAction('deleteContact'));
        $confirm->setHeaderText($this->txt('abs_contact_confirm_delete'));
        $confirm->addItem('id', (string) $contact['id'], Html::e($contact['full_name']));
        $confirm->setConfirm($this->lng('delete'), $this->cmd('deleteContact'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        return $confirm->getHTML();
    }

    private function delete(): string
    {
        $contact = $this->requestedContact();
        if ($contact !== null) {
            $this->repo()->deleteContact($contact['id']);
        }
        $this->success('abs_deleted');
        $this->redirect('show');
    }
}
