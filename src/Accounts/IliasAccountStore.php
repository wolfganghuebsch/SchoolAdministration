<?php

declare(strict_types=1);

namespace SchoolAdministration\Accounts;

/**
 * Creates the pre-created trainer accounts with the core user API, in the
 * order the core registration uses (ilAccountRegistrationGUI): local
 * account, active, time limit, company role, member of the group. The
 * first password is random and never shown; the printable start password
 * is set when the letter is printed (AccountService::planStartPassword / setStartPassword).
 *
 * First and last name stay empty (usr_data allows NULL): ILIAS marks the
 * profile incomplete and the trainer fills them in at the first login
 * (first and last name are always required in the profile), unless the
 * administration skips these questions (Config\AccountDefaults). The
 * company goes to "Institution", so the user administration shows it.
 */
final class IliasAccountStore implements AccountStore
{
    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly int $objId,
        private readonly int $groupRefId,
        private readonly string $loginPrefix = LoginName::DEFAULT_PREFIX,
        /** Accounts of parents: login from the last name, first name "Eltern". */
        private readonly bool $parents = false
    ) {
    }

    /**
     * Profile of a new account: names empty, company as institution
     * (core column: 80 characters).
     *
     * @return array{firstname: string, lastname: string, institution: string}
     */
    public static function profile(string $company): array
    {
        return ['firstname' => '', 'lastname' => '', 'institution' => mb_substr(trim($company), 0, 80)];
    }

    /**
     * Access from now (a minute earlier, so the first login works at once)
     * until the end of the last day; unlimited without a date.
     *
     * @return array{from: int, until: int, unlimited: bool}
     */
    public static function accessWindow(?string $accessUntil, int $now): array
    {
        $until = $accessUntil !== null ? strtotime($accessUntil . ' 23:59:59') : false;
        return $until === false
            ? ['from' => $now - 60, 'until' => 0, 'unlimited' => true]
            : ['from' => $now - 60, 'until' => (int) $until, 'unlimited' => false];
    }

    /** First name of an account whose profile question is skipped ("Betrieb", "Eltern"). */
    public static function firstWord(bool $parents = false): string
    {
        global $DIC;
        return $DIC['component.factory']->getPlugin('xsa')->txt($parents ? 'acc_default_firstname_parents' : 'acc_default_firstname');
    }

    public static function loginTaken(string $login): bool
    {
        return \ilObjUser::_loginExists($login) !== null || \ilObjUser::_doesLoginnameExistInHistory($login);
    }

    public function existingKeys(int $entryId): array
    {
        // accounts deleted in the user administration do not count (a new one is created)
        $keys = [];
        foreach ((new AccountRepository($this->db))->accountsByKey($entryId) as $key => $usrId) {
            if (\ilObject::_exists((int) $usrId, false, 'usr')) {
                $keys[] = (string) $key;
            }
        }
        return $keys;
    }

    public function create(int $entryId, string $key, string $company, string $email, int $companyRole, int $memberRole, ?string $accessUntil): void
    {
        global $DIC;
        $company = trim($company) !== '' ? trim($company) : self::firstWord($this->parents);
        $login = LoginName::make($this->parents ? LoginName::family($company) : $company, [self::class, 'loginTaken'], $this->loginPrefix);
        $profile = self::profile($company);

        $user = new \ilObjUser();
        $user->setLogin($login);
        $user->setFirstname($profile['firstname']);
        $user->setLastname($profile['lastname']);
        $user->setInstitution($profile['institution']);
        $user->setFullName();
        if (filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false) {
            $user->setEmail(trim($email));
        }
        $user->setTitle($company);
        $user->setDescription($user->getEmail());
        $user->setAuthMode('local');
        // unknown random password; the start password is set when printing
        $user->setPasswd(StartPassword::generate(16, static fn(string $p) => \ilSecuritySettingsChecker::isPassword($p)));
        $user->setTimeLimitOwner(USER_FOLDER_ID);
        $window = self::accessWindow($accessUntil, time());
        $user->setTimeLimitFrom($window['from']);
        $user->setTimeLimitUnlimited($window['unlimited']);
        $user->setTimeLimitUntil($window['until']);
        $user->create();
        $user->setActive(true, 0);
        $user->saveAsNew();
        $user->updateOwner();
        // questions after the login, profile, mail forwarding, language: administration defaults
        (new \SchoolAdministration\Config\AccountDefaults())->apply($user, $company, true, self::firstWord($this->parents));

        $DIC->rbac()->admin()->assignUser($companyRole, $user->getId());
        if ($this->groupRefId > 0) {
            \ilGroupParticipants::_getInstanceByObjId(\ilObject::_lookupObjId($this->groupRefId))
                ->add($user->getId(), \ilParticipants::IL_GRP_MEMBER);
        } else {
            $DIC->rbac()->admin()->assignUser($memberRole, $user->getId());
        }
        (new AccountRepository($this->db))->add($user->getId(), $this->objId, $entryId, $key, $company, AccountRepository::ORIGIN_ACCOUNT);
    }
}
