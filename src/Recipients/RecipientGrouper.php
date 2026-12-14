<?php

declare(strict_types=1);

namespace SchoolAdministration\Recipients;

use SchoolAdministration\Import\ColumnMatcher;
use SchoolAdministration\Import\StandardField as F;

/**
 * Groups trainee rows from one or more data sources by addressee.
 *
 * Key: the value of the grouping column ("one letter per", chosen in the
 * field mapping). Rows without a value there (or without a grouping
 * column) are grouped by the trainer's e-mail address if present,
 * otherwise by company + trainer last name + postal code (normalized).
 */
final class RecipientGrouper
{
    /**
     * @param iterable<Trainee> $trainees
     * @param string|null $groupColumn column name: one recipient per value
     * @return array<string, Recipient> key => recipient, sorted by display name
     */
    public function group(iterable $trainees, ?string $groupColumn = null): array
    {
        $recipients = [];
        foreach ($trainees as $trainee) {
            $value = $groupColumn !== null ? trim($trainee->get($groupColumn)) : '';
            $key = $value !== '' ? 'col:' . mb_strtolower((string) preg_replace('/\s+/u', ' ', $value)) : self::keyFor($trainee);
            $recipients[$key] ??= new Recipient($key, $value);
            $recipients[$key]->addTrainee($trainee);
        }
        uasort(
            $recipients,
            static fn(Recipient $a, Recipient $b) => strcasecmp($a->getDisplayName(), $b->getDisplayName())
        );
        return $recipients;
    }

    public static function keyFor(Trainee $trainee): string
    {
        $email = mb_strtolower(trim($trainee->get(F::TRAINER_EMAIL->value)));
        if ($email !== '') {
            return 'mail:' . $email;
        }
        return 'addr:' . implode('|', [
            self::normalizeCompany($trainee->get(F::COMPANY->value)),
            ColumnMatcher::normalize($trainee->get(F::TRAINER_LAST_NAME->value)),
            ColumnMatcher::normalize($trainee->get(F::POSTAL_CODE->value)),
        ]);
    }

    /**
     * Pairs of recipients that probably are the same person, for a manual
     * decision: same company (ignoring legal form and spelling) and postal
     * code, or same trainer name within the same company.
     *
     * @param array<string, Recipient> $recipients
     * @return list<array{0: Recipient, 1: Recipient}>
     */
    public function findPossibleDuplicates(array $recipients): array
    {
        $list = array_values($recipients);
        $pairs = [];
        $count = count($list);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if ($this->looksSimilar($list[$i], $list[$j])) {
                    $pairs[] = [$list[$i], $list[$j]];
                }
            }
        }
        return $pairs;
    }

    private function looksSimilar(Recipient $a, Recipient $b): bool
    {
        $companyA = self::normalizeCompany($a->get(F::COMPANY->value));
        $companyB = self::normalizeCompany($b->get(F::COMPANY->value));
        if ($companyA === '' || $companyB === '') {
            return false;
        }
        $sameCompany = $companyA === $companyB || levenshtein($companyA, $companyB) <= 2;
        if (!$sameCompany) {
            return false;
        }
        $nameA = ColumnMatcher::normalize($a->get(F::TRAINER_LAST_NAME->value));
        $nameB = ColumnMatcher::normalize($b->get(F::TRAINER_LAST_NAME->value));
        $samePostal = ColumnMatcher::normalize($a->get(F::POSTAL_CODE->value))
            === ColumnMatcher::normalize($b->get(F::POSTAL_CODE->value));

        return ($nameA !== '' && $nameA === $nameB) || ($samePostal && ($nameA === '' || $nameB === ''));
    }

    public static function normalizeCompany(string $company): string
    {
        $normalized = ColumnMatcher::normalize($company);
        // Strip common legal forms at the end
        return preg_replace('/(gmbhcokg|gmbh|ag|kg|ohg|ug|ek|ev|gbr|ltd|inc)$/', '', $normalized) ?? $normalized;
    }
}
