<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\UI\Html;

/**
 * Opens the ILIAS mail editor with the recipients filled in, like "Mail an
 * Mitglieder" of a course (ilMailFormCall). Teachers are addressed by
 * their login, students, parents and companies by e-mail address and
 * always in Bcc, so nobody sees the others. Who has no address is named
 * once above the editor.
 */
final class MailLink
{
    /**
     * @param list<string> $to   logins (visible)
     * @param list<string> $bcc  e-mail addresses (hidden)
     * @param list<string> $missing names without a usable address
     */
    public static function open(object $gui, string $backCommand, array $to, array $bcc, array $missing, \ilSchoolAdministrationPlugin $plugin): never
    {
        global $DIC;
        $tpl = $DIC->ui()->mainTemplate();
        if ($to === [] && $bcc === []) {
            $tpl->setOnScreenMessage('failure', $plugin->txt('mail_none'), true);
            $DIC->ctrl()->redirect($gui, $backCommand);
        }
        if ($missing !== []) {
            $tpl->setOnScreenMessage('info', sprintf($plugin->txt('mail_missing'), count($missing), Html::e(implode(', ', $missing))), true);
        }
        \ilMailFormCall::setRecipients($to, 'to');
        \ilMailFormCall::setRecipients($bcc, 'bcc');
        \ilUtil::redirect(\ilMailFormCall::getRedirectTarget($gui, $backCommand, [], ['type' => \ilMailFormGUI::MAIL_FORM_TYPE_NEW]));
    }

    /**
     * Ids chosen in a table (all rows for "select all" of the core table).
     *
     * @param list<string> $all
     * @return list<string>
     */
    public static function chosen(string $namespace, array $all): array
    {
        global $DIC;
        $ids = \SchoolAdministration\UI\ListTable::getRequestedIds($namespace);
        // a posted grid with nothing ticked: nobody (never everybody by accident)
        if ($ids === [] && strtoupper($DIC->http()->request()->getMethod()) === 'POST') {
            return [];
        }
        return $ids === [] || in_array('ALL_OBJECTS', $ids, true) ? $all : array_values(array_intersect($all, $ids));
    }
}
