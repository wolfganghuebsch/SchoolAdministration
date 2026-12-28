<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\TraineeFilter;

/**
 * Which invitation belongs to the ILIAS user who booked: the one the
 * account was made for, and those with the same e-mail address (codes,
 * accounts of the school). Parents invited by letter often have no e-mail
 * address in the data, so the address alone is not enough.
 */
final class BookedBy
{
    /**
     * @param array<string, Recipient> $recipients key of the invitation => recipient
     * @param array<int, string> $accounts user id => stored key of the invitation
     */
    public function __construct(private readonly array $recipients, private readonly array $accounts)
    {
    }

    /** @param array<string, Recipient> $recipients of the day */
    public static function ofEntry(\ilDBInterface $db, int $entryId, array $recipients): self
    {
        return new self($recipients, array_flip((new AccountRepository($db))->accountsByKey($entryId)));
    }

    /** @return list<string> keys of the invitations of this user, the one of the account first */
    public function keys(int $userId, string $email): array
    {
        $email = TraineeFilter::key($email);
        $own = $this->accounts[$userId] ?? null;
        $first = [];
        $others = [];
        foreach ($this->recipients as $key => $recipient) {
            if ($own !== null && CodeSync::storedKey((string) $key) === (string) $own) {
                $first[] = (string) $key;
            } elseif ($email !== '' && TraineeFilter::key($recipient->getEmail()) === $email) {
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
}
