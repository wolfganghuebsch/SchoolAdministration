<?php

declare(strict_types=1);

namespace SchoolAdministration\Recipients;

use SchoolAdministration\Hub\ClassGroups\ClassNames;
use SchoolAdministration\Import\StandardField as F;

/**
 * Finds the trainees of one ILIAS user in the imported data: as trainer
 * (same e-mail as the trainer e-mail column or as the grouping column)
 * or as teacher of a class group (class name of the group = class of the
 * trainee).
 */
final class TraineeFilter
{
    /**
     * @param iterable<Trainee> $trainees
     * @param list<string> $classNames classes the user teaches (class groups)
     * @param string|null $groupColumn grouping column ("one letter per")
     * @return list<Trainee>
     */
    public static function forUser(iterable $trainees, string $email, array $classNames, ?string $groupColumn = null): array
    {
        $email = self::key($email);
        $classes = array_flip(array_filter(array_map([ClassNames::class, 'normalize'], $classNames), 'strlen'));
        $result = [];
        foreach ($trainees as $trainee) {
            $byEmail = $email !== '' && (self::key($trainee->get(F::TRAINER_EMAIL->value)) === $email
                || ($groupColumn !== null && self::key($trainee->get($groupColumn)) === $email));
            $byClass = isset($classes[ClassNames::normalize($trainee->get(F::TRAINEE_CLASS->value))]);
            if ($byEmail || $byClass) {
                $result[] = $trainee;
            }
        }
        return $result;
    }

    /**
     * Recipients by e-mail (lower case), to find the trainer of an ILIAS user.
     *
     * @param iterable<Recipient> $recipients
     * @return array<string, Recipient>
     */
    public static function byEmail(iterable $recipients): array
    {
        $map = [];
        foreach ($recipients as $recipient) {
            $key = self::key($recipient->getEmail());
            if ($key !== '' && !isset($map[$key])) {
                $map[$key] = $recipient;
            }
        }
        return $map;
    }

    public static function key(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
