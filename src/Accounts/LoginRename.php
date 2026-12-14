<?php

declare(strict_types=1);

namespace SchoolAdministration\Accounts;

/**
 * New login names for pre-created accounts that were never used, so they
 * follow the current scheme (LoginName). Used accounts keep their name.
 * The printed letters show the old name: they must be printed again.
 */
final class LoginRename
{
    /**
     * @param list<array{usr_id: int, login: string, company: string, used: bool}> $accounts
     * @param callable(string): bool $exists true if a login is taken in ILIAS
     * @return list<array{usr_id: int, old: string, new: string}>
     */
    public static function plan(array $accounts, string $prefix, callable $exists): array
    {
        $planned = [];
        $taken = [];
        foreach ($accounts as $a) {
            if ($a['used'] || LoginName::fits($a['login'], $a['company'], $prefix)) {
                continue;
            }
            $new = LoginName::make(
                $a['company'],
                static fn(string $l) => isset($taken[$l]) || $exists($l),
                $prefix
            );
            $taken[$new] = true;
            $planned[] = ['usr_id' => $a['usr_id'], 'old' => $a['login'], 'new' => $new];
        }
        return $planned;
    }
}
