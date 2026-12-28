<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

/**
 * Which Word template an education programme uses for minors and for
 * adults (table xsa_pr_template; the file itself is a letter template of
 * the module in xsa_letter_template) and the assignment of its merge
 * fields (xsa_pr_field).
 */
final class PrTemplateRepository
{
    public const TABLE = 'xsa_pr_template';
    public const FIELDS = 'xsa_pr_field';
    public const MINOR = 'minor';
    public const ADULT = 'adult';
    public const GROUPS = [self::MINOR, self::ADULT];

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** Letter template id, 0 if none. */
    public function templateId(int $trackId, string $group): int
    {
        $set = $this->db->queryF(
            'SELECT template_id FROM ' . self::TABLE . ' WHERE track_id = %s AND grp = %s',
            ['integer', 'text'],
            [$trackId, $group]
        );
        $row = $this->db->fetchAssoc($set);
        return (int) ($row['template_id'] ?? 0);
    }

    /** Another file: the field assignment starts again with the suggestion. */
    public function setTemplate(int $trackId, string $group, int $templateId): void
    {
        $this->db->replace(
            self::TABLE,
            ['track_id' => ['integer', $trackId], 'grp' => ['text', $group]],
            ['template_id' => ['integer', $templateId]]
        );
        $this->saveFields($trackId, $group, []);
    }

    /** @return array<string, PrField> field name => assignment (only saved ones) */
    public function fields(int $trackId, string $group): array
    {
        $set = $this->db->queryF(
            'SELECT field_name, assignment FROM ' . self::FIELDS . ' WHERE track_id = %s AND grp = %s',
            ['integer', 'text'],
            [$trackId, $group]
        );
        $fields = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $fields[(string) $row['field_name']] = PrField::decode((string) $row['assignment']);
        }
        return $fields;
    }

    /** @param array<string, PrField> $fields */
    public function saveFields(int $trackId, string $group, array $fields): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::FIELDS . ' WHERE track_id = %s AND grp = %s', ['integer', 'text'], [$trackId, $group]);
        foreach ($fields as $name => $assignment) {
            $this->db->insert(self::FIELDS, [
                'track_id' => ['integer', $trackId],
                'grp' => ['text', $group],
                'field_name' => ['text', mb_substr((string) $name, 0, 100)],
                'assignment' => ['text', mb_substr($assignment->encode(), 0, 255)],
            ]);
        }
    }

    /** @return list<int> letter template ids of a programme (to delete them with it) */
    public function templateIds(int $trackId): array
    {
        return array_values(array_filter(array_map(fn(string $g): int => $this->templateId($trackId, $g), self::GROUPS)));
    }

    public function delete(int $trackId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE track_id = %s', ['integer'], [$trackId]);
        $this->db->manipulateF('DELETE FROM ' . self::FIELDS . ' WHERE track_id = %s', ['integer'], [$trackId]);
    }
}
