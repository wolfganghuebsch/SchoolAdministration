<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\Trainee;
use SchoolAdministration\Recipients\TraineeFilter;

/**
 * Which invitation belongs to an ILIAS user: the one the account was made
 * for (or registered for with a code), and those with the same e-mail
 * address IN THE DATA of the day.
 *
 * The e-mail address of the account itself never counts for an account of
 * a day: everybody can change it in the own profile, often without any
 * check, and would see the trainees of another company. It only counts
 * for accounts the plugin does not know (accounts of the school).
 */
final class BookedBy
{
    /** Seconds between using a registration code and the new account (same request of ILIAS). */
    private const REGISTRATION_SECONDS = 20;

    /**
     * @param array<string, Recipient> $recipients key of the invitation => recipient
     * @param array<int, string> $accounts user id => stored key of the invitation, '' if not known
     * @param array<int, string> $companies user id => company the account was made for
     */
    public function __construct(
        private readonly array $recipients,
        private readonly array $accounts,
        private readonly array $companies = []
    ) {
    }

    /** @param array<string, Recipient> $recipients of the day */
    public static function ofEntry(\ilDBInterface $db, int $entryId, array $recipients): self
    {
        $accounts = [];
        $companies = [];
        foreach ((new AccountRepository($db))->all() as $usrId => $row) {
            $accounts[$usrId] = (string) $row['recipient_key'];
            if ($row['origin'] !== AccountRepository::ORIGIN_CODE) {
                // the label of a code account is the name the person typed
                $companies[$usrId] = $row['label'];
            }
        }
        foreach (self::registered($db, $entryId, $accounts) as $usrId => $key) {
            $accounts[$usrId] = $key;
        }
        return new self($recipients, $accounts, $companies);
    }

    /**
     * Accounts registered with a code of the day: ILIAS does not store who
     * used a code, only when, in the same request as the new account.
     *
     * @param array<int, string> $accounts user id => stored key, '' if not known
     * @return array<int, string> user id => stored key
     */
    private static function registered(\ilDBInterface $db, int $entryId, array $accounts): array
    {
        $used = (new RegistrationCodes($db))->usedAt($entryId);
        $role = $used !== [] ? (new AutoCodes($db))->role($entryId) : null;
        if ($role === null) {
            return [];
        }
        $created = [];
        $set = $db->queryF(
            'SELECT u.usr_id, u.create_date FROM usr_data u JOIN rbac_ua a ON a.usr_id = u.usr_id WHERE a.rol_id = %s AND u.create_date >= %s',
            ['integer', 'timestamp'],
            [$role, date('Y-m-d H:i:s', min($used) - 1)]
        );
        while ($row = $db->fetchAssoc($set)) {
            if (($accounts[(int) $row['usr_id']] ?? '') === '') {
                $created[(int) $row['usr_id']] = (int) strtotime((string) $row['create_date']);
            }
        }
        return self::match($used, $created);
    }

    /**
     * Only what fits exactly once is taken: never a guess between two.
     *
     * @param array<string, int> $used stored key => time the code was used
     * @param array<int, int> $created user id => time the account was made
     * @return array<int, string> user id => stored key
     */
    public static function match(array $used, array $created): array
    {
        $users = [];
        $keys = [];
        foreach ($used as $key => $at) {
            foreach ($created as $usrId => $time) {
                if ($time >= $at - 1 && $time <= $at + self::REGISTRATION_SECONDS) {
                    $users[$key][] = $usrId;
                    $keys[$usrId][] = (string) $key;
                }
            }
        }
        $result = [];
        foreach ($keys as $usrId => $of) {
            // two registrations at nearly the same time belong to nobody
            $result[$usrId] = count($of) === 1 && count($users[$of[0]]) === 1 ? $of[0] : '';
        }
        return $result;
    }

    /** @return list<string> keys of the invitations of this user, the one of the account first */
    public function keys(int $userId, string $email): array
    {
        $own = $this->own($userId);
        $first = $own !== null ? [$own] : [];
        $email = $this->email($userId, $email);
        $others = [];
        foreach ($this->recipients as $key => $recipient) {
            if ((string) $key !== $own && $email !== '' && TraineeFilter::key($recipient->getEmail()) === $email
                && ($own !== null || $this->mayMatch($userId, $recipient))) {
                $others[] = (string) $key;
            }
        }
        return [...$first, ...$others];
    }

    public function recipient(int $userId, string $email): ?Recipient
    {
        $key = $this->keys($userId, $email)[0] ?? null;
        return $key !== null ? $this->recipients[$key] : null;
    }

    /**
     * Under which names an appointment of this user is found again, see ClassBookings.
     *
     * @return list<string> "#<stored key>" and e-mail addresses of the data
     */
    public function index(int $userId, string $email): array
    {
        $own = $this->own($userId);
        if ($own === null && isset($this->accounts[$userId])) {
            return array_map(static fn(string $key): string => '#' . CodeSync::storedKey($key), $this->keys($userId, $email));
        }
        return array_values(array_filter([$own !== null ? '#' . CodeSync::storedKey($own) : '', $this->email($userId, $email)], 'strlen'));
    }

    /**
     * The trainees this user may see: of the own invitation and of the classes she teaches.
     *
     * @param iterable<Trainee> $trainees all of the day, the same objects as in the recipients
     * @param list<string> $classes
     * @return list<Trainee>
     */
    public function trainees(iterable $trainees, int $userId, string $email, array $classes, ?string $groupColumn): array
    {
        $trainees = is_array($trainees) ? $trainees : iterator_to_array($trainees, false);
        $own = $this->own($userId);
        $mine = $own !== null || !isset($this->accounts[$userId])
            ? TraineeFilter::forUser($trainees, $this->email($userId, $email), [], $groupColumn)
            : [];
        if ($mine === []) {
            // no e-mail address in the data (parents, by letter): the account knows
            foreach ($this->keys($userId, $email) as $key) {
                array_push($mine, ...$this->recipients[$key]->getTrainees());
            }
        }
        array_push($mine, ...TraineeFilter::forUser($trainees, '', $classes));
        return array_values(array_filter($trainees, static fn(Trainee $t): bool => in_array($t, $mine, true)));
    }

    /**
     * Invitations nobody of $booked belongs to.
     *
     * @param array<int, string> $booked user id => e-mail
     * @return list<Recipient>
     */
    public function without(array $booked): array
    {
        $done = [];
        foreach ($booked as $userId => $email) {
            $done += array_flip($this->keys($userId, $email));
        }
        return array_values(array_diff_key($this->recipients, $done));
    }

    /** Key of the invitation the account was made for, null if it is not one of this day. */
    private function own(int $userId): ?string
    {
        $stored = $this->accounts[$userId] ?? '';
        if ($stored !== '') {
            foreach (array_keys($this->recipients) as $key) {
                if (CodeSync::storedKey((string) $key) === $stored) {
                    return (string) $key;
                }
            }
        }
        return null;
    }

    /** The e-mail address to go by: the one in the data of the own invitation, else the one of the account. */
    private function email(int $userId, string $email): string
    {
        $own = $this->own($userId);
        return TraineeFilter::key($own !== null ? $this->recipients[$own]->getEmail() : $email);
    }

    /**
     * An account in use stays when its invitation changes (e.g. the trainer
     * was renamed): then the address counts, but only within the company the
     * account was made for.
     */
    private function mayMatch(int $userId, Recipient $recipient): bool
    {
        $company = trim($this->companies[$userId] ?? '');
        return !isset($this->accounts[$userId]) || ($company !== '' && trim($recipient->get(F::COMPANY->value)) === $company);
    }
}
