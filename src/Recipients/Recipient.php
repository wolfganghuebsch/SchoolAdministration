<?php

declare(strict_types=1);

namespace SchoolAdministration\Recipients;

use SchoolAdministration\Import\StandardField as F;

/**
 * An addressee (here: a trainer) with all trainees assigned to them.
 */
final class Recipient
{
    /** @var list<Trainee> */
    private array $trainees = [];

    /** @param string $groupValue value of the grouping column ("one letter per"), '' if none */
    public function __construct(public readonly string $key, public readonly string $groupValue = '')
    {
    }

    public function addTrainee(Trainee $trainee): void
    {
        $this->trainees[] = $trainee;
    }

    /** @return list<Trainee> */
    public function getTrainees(): array
    {
        return $this->trainees;
    }

    /** Address fields are taken from the first row that has a value. */
    public function get(string $field): string
    {
        foreach ($this->trainees as $trainee) {
            $value = $trainee->get($field);
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    public function getDisplayName(): string
    {
        $name = trim($this->get(F::TRAINER_FIRST_NAME->value) . ' ' . $this->get(F::TRAINER_LAST_NAME->value));
        $company = $this->get(F::COMPANY->value);
        if ($name === '') {
            return $company !== '' ? $company : $this->groupValue;
        }
        return $company === '' ? $name : $name . ' (' . $company . ')';
    }

    /** E-mail of the trainer column, else the grouping value if it is an e-mail address. */
    public function getEmail(): string
    {
        $email = $this->get(F::TRAINER_EMAIL->value);
        if ($email === '' && filter_var(trim($this->groupValue), FILTER_VALIDATE_EMAIL)) {
            return trim($this->groupValue);
        }
        return $email;
    }
}
