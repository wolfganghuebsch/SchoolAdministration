<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/** Stages of the school forms and the field assignment of their templates. */
final class StageRepository
{
    private const TABLE = 'xsa_abs_stage';
    private const FIELDS = 'xsa_abs_stage_field';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return list<Stage> in order */
    public function forForm(int $formId, string $group): array
    {
        $set = $this->db->queryF(
            'SELECT * FROM ' . self::TABLE . ' WHERE form_id = %s AND age_group = %s ORDER BY position, id',
            ['integer', 'text'],
            [$formId, $group]
        );
        $stages = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $stages[] = $this->toStage($row);
        }
        return $stages;
    }

    public function get(int $id): ?Stage
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
        $row = $this->db->fetchAssoc($set);
        return $row ? $this->toStage($row) : null;
    }

    /** Creates (id 0, appended at the end of its list) or updates a stage; returns its id. */
    public function save(Stage $stage): int
    {
        $values = [
            'title' => ['text', mb_substr(trim($stage->title), 0, 255)],
            'template_id' => ['integer', $stage->templateId],
            'next_days' => ['integer', max(0, $stage->nextDays)],
            'salutation' => ['text', in_array($stage->salutation, Stage::SALUTATIONS, true) ? $stage->salutation : Stage::SAL_CHOOSE],
            'kind' => ['text', in_array($stage->kind, Stage::KINDS, true) ? $stage->kind : Stage::KIND_LETTER],
            'contact_function' => ['text', mb_substr(trim($stage->contactFunction), 0, 100)],
        ];
        if ($stage->id > 0) {
            $this->db->update(self::TABLE, $values, ['id' => ['integer', $stage->id]]);
            return $stage->id;
        }
        $id = $this->db->nextId(self::TABLE);
        $this->db->insert(self::TABLE, $values + [
            'id' => ['integer', $id],
            'form_id' => ['integer', $stage->formId],
            'age_group' => ['text', in_array($stage->group, Stage::GROUPS, true) ? $stage->group : Stage::MINOR],
            'position' => ['integer', count($this->forForm($stage->formId, $stage->group)) + 1],
        ]);
        return $id;
    }

    /** Moves a stage one place up (-1) or down (+1) in its list; positions are renumbered 1…n. */
    public function move(int $id, int $direction): void
    {
        $stage = $this->get($id);
        if ($stage === null) {
            return;
        }
        $ids = array_map(static fn(Stage $s): int => $s->id, $this->forForm($stage->formId, $stage->group));
        $index = array_search($id, $ids, true);
        $target = $index + ($direction < 0 ? -1 : 1);
        if ($index === false || $target < 0 || $target >= count($ids)) {
            return;
        }
        [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];
        foreach ($ids as $i => $stageId) {
            $this->db->update(self::TABLE, ['position' => ['integer', $i + 1]], ['id' => ['integer', $stageId]]);
        }
    }

    public function delete(int $id): void
    {
        $stage = $this->get($id);
        $this->db->manipulateF('DELETE FROM ' . self::FIELDS . ' WHERE stage_id = %s', ['integer'], [$id]);
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
        if ($stage !== null) {
            foreach ($this->forForm($stage->formId, $stage->group) as $i => $s) {
                $this->db->update(self::TABLE, ['position' => ['integer', $i + 1]], ['id' => ['integer', $s->id]]);
            }
        }
    }

    /** @return array<string, FieldAssignment> saved assignment per merge field name */
    public function fields(int $stageId): array
    {
        $set = $this->db->queryF('SELECT field_name, kind, param FROM ' . self::FIELDS . ' WHERE stage_id = %s', ['integer'], [$stageId]);
        $fields = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $fields[(string) $row['field_name']] = new FieldAssignment((string) $row['kind'], (string) ($row['param'] ?? ''));
        }
        return $fields;
    }

    /** @param array<string, FieldAssignment> $fields replaces the whole assignment of the stage */
    public function saveFields(int $stageId, array $fields): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::FIELDS . ' WHERE stage_id = %s', ['integer'], [$stageId]);
        foreach ($fields as $name => $assignment) {
            $this->db->insert(self::FIELDS, [
                'stage_id' => ['integer', $stageId],
                'field_name' => ['text', mb_substr((string) $name, 0, 80)],
                'kind' => ['text', $assignment->kind],
                'param' => ['text', mb_substr($assignment->param, 0, 255)],
            ]);
        }
    }

    /** @param array<string, mixed> $row */
    private function toStage(array $row): Stage
    {
        return new Stage(
            (int) $row['id'],
            (int) $row['form_id'],
            (string) $row['age_group'],
            (int) $row['position'],
            (string) $row['title'],
            (int) $row['template_id'],
            (int) $row['next_days'],
            (string) ($row['salutation'] ?? Stage::SAL_CHOOSE),
            in_array($row['kind'] ?? '', Stage::KINDS, true) ? (string) $row['kind'] : Stage::KIND_LETTER,
            (string) ($row['contact_function'] ?? '')
        );
    }
}
