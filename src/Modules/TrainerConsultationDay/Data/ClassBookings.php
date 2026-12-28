<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\CodeSync;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\TraineeFilter;

/**
 * The students of ONE class of a day with the appointments of their
 * trainers: what the page of an included class shows (user decision
 * 2026-12-26). Students of other classes are never in the result, also not
 * those of the same company.
 */
final class ClassBookings
{
    /**
     * @param iterable<Recipient> $recipients of the whole day
     * @param array<string, true> $rowKeys students of the class, see SchoolSource::rowKey()
     * @param array<string, list<string>> $appointments e-mail of the account, or "#<stored key>" of its invitation => texts
     * @return list<array{name: string, company: string, trainer: string, appointments: list<string>}> sorted by name
     */
    public static function rows(iterable $recipients, array $rowKeys, array $appointments): array
    {
        $rows = [];
        foreach ($recipients as $key => $recipient) {
            $booked = $appointments['#' . CodeSync::storedKey((string) $key)] ?? $appointments[TraineeFilter::key($recipient->getEmail())] ?? [];
            foreach ($recipient->getTrainees() as $t) {
                if (!isset($rowKeys[SchoolSource::rowKey($t->fields)])) {
                    continue;
                }
                $rows[] = [
                    'name' => trim($t->get(F::TRAINEE_LAST_NAME->value) . ', ' . $t->get(F::TRAINEE_FIRST_NAME->value), ', '),
                    'company' => $t->get(F::COMPANY->value),
                    'trainer' => $t->get(F::TRAINER_LAST_NAME->value),
                    'appointments' => $booked,
                ];
            }
        }
        usort($rows, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return $rows;
    }
}
