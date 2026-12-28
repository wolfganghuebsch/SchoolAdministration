<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * Salutation of the trainers (user decision 2026-12-27): a salutation
 * column of the list first, then "Herr"/"Frau" in the field, then the
 * choice made by hand in tab "Betriebe" (kept per company and trainer,
 * also after a new list; stored only as a hash). "neutral" is a choice too:
 * the trainer is not asked again.
 */
final class TrainerSalutations
{
    public const NEUTRAL = 'neutral';
    private const TABLE = 'xsa_trainer_gender';

    /** @var array<string, string>|null */
    private ?array $choices = null;

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array<string, string> hash => male/female/neutral */
    private function choices(): array
    {
        if ($this->choices === null) {
            $this->choices = [];
            if ($this->db->tableExists(self::TABLE)) {
                $set = $this->db->query('SELECT name_hash, gender FROM ' . self::TABLE);
                while ($row = $this->db->fetchAssoc($set)) {
                    $this->choices[(string) $row['name_hash']] = (string) $row['gender'];
                }
            }
        }
        return $this->choices;
    }

    public function chosen(string $company, string $contact): string
    {
        return $this->choices()[TrainerName::key($company, $contact)] ?? '';
    }

    /** The trainer of a student's company, read with all three sources. */
    public function of(Student $s): TrainerName
    {
        return $this->name($s->get('c_name'), $s->get('c_contact'), $s->get('c_contact_salutation'));
    }

    public function name(string $company, string $contact, string $explicit = ''): TrainerName
    {
        return TrainerName::parse($contact, $explicit, $this->chosen($company, $contact));
    }

    /** Still to be decided: open and not chosen neutral. */
    public function isOpen(string $company, string $contact, string $explicit = ''): bool
    {
        return $this->name($company, $contact, $explicit)->isOpen() && $this->chosen($company, $contact) !== self::NEUTRAL;
    }

    /** @param string $gender Student::MALE, FEMALE, self::NEUTRAL or '' (forget) */
    public function choose(string $company, string $contact, string $gender, int $usrId): void
    {
        $hash = TrainerName::key($company, $contact);
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE name_hash = %s', ['text'], [$hash]);
        if (in_array($gender, [Student::MALE, Student::FEMALE, self::NEUTRAL], true)) {
            $this->db->insert(self::TABLE, [
                'name_hash' => ['text', $hash],
                'gender' => ['text', $gender],
                'usr_id' => ['integer', $usrId],
                'changed' => ['integer', time()],
            ]);
        }
        $this->choices = null;
    }
}
