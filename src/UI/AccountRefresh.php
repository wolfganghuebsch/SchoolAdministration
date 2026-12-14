<?php

declare(strict_types=1);

namespace SchoolAdministration\UI;

/**
 * Button "Refresh from the database" above an account list (POST, core
 * toolbar form) and the small table "Found accounts without assignment"
 * with the bulk action "Take over". Used in the administration and in
 * the account list of an entry.
 */
final class AccountRefresh
{
    /** Intro (byline, details in "Mehr erfahren") and the button. */
    public static function button(\ilPlugin $plugin, string $formAction, string $cmd): string
    {
        $toolbar = new \ilToolbarGUI();
        $toolbar->setFormAction($formAction);
        $toolbar->addFormButton($plugin->txt('acc_refresh'), $cmd);
        return Intro::html($plugin, 'acc_refresh_info') . $toolbar->getHTML();
    }

    /** One message: names updated, rows removed, accounts found. */
    public static function message(\ilPlugin $plugin, array $result): string
    {
        return sprintf($plugin->txt('acc_refresh_done'), $result['labels'], $result['removed'], count($result['found']));
    }

    /**
     * @param list<array{usr_id: int, entry_id: int, key: string, company: string}> $found
     * @param callable(int): string|null $entryLabel column "Entry" (administration only)
     */
    public static function foundTable(\ilPlugin $plugin, array $found, string $actionLink, string $namespace, ?callable $entryLabel = null): string
    {
        if ($found === []) {
            return '';
        }
        global $DIC;
        $records = [];
        foreach ($found as $f) {
            $login = (string) \ilObjUser::_lookupLogin($f['usr_id']);
            $data = ['login' => ListTable::text($login), 'company' => ListTable::text($f['company'])];
            if ($entryLabel !== null) {
                $data['entry'] = ListTable::text($entryLabel($f['entry_id']));
            }
            $records[] = ['id' => (string) $f['usr_id'], 'data' => $data, 'sort' => ['login' => $login, 'company' => $f['company']]];
        }
        $column = $DIC->ui()->factory()->table()->column();
        $columns = ['login' => $column->text($plugin->txt('acc_login')), 'company' => $column->text($plugin->txt('acc_company'))];
        if ($entryLabel !== null) {
            $columns['entry'] = $column->text($plugin->txt('acc_entry'));
        }
        return Intro::html($plugin, 'acc_found_info')
            . (new ListTable($namespace, $plugin->txt('acc_found'), $columns, $records, 100))
                ->withStandardAction('take', $plugin->txt('acc_found_take'), $actionLink, $namespace)
                ->render();
    }
}
