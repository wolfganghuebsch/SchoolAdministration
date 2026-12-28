<?php

declare(strict_types=1);

namespace SchoolAdministration\Events;

use SchoolAdministration\Hub\GroupLink;

/**
 * Appointments of tab "Termine" (xsa_event), where each was written
 * (xsa_event_cal), the ILIAS groups/courses linked with the object
 * (xsa_event_grp) and the preset of the reminder (xsa_data.event_remind).
 * Deleted by hand or with the object.
 */
final class EventRepository
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return list<Event> earliest first */
    public function byObject(int $objId): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_event WHERE obj_id = %s ORDER BY start_ts, id', ['integer'], [$objId]);
        $events = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $events[] = self::toEvent($row);
        }
        return $events;
    }

    public function get(int $id, int $objId): ?Event
    {
        $set = $this->db->queryF('SELECT * FROM xsa_event WHERE id = %s AND obj_id = %s', ['integer', 'integer'], [$id, $objId]);
        $row = $this->db->fetchAssoc($set);
        return $row ? self::toEvent($row) : null;
    }

    /** @return list<Event> with a reminder not sent yet (cron job) */
    public function withReminder(): array
    {
        $set = $this->db->query('SELECT * FROM xsa_event WHERE remind_days > 0 AND reminded = 0');
        $events = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $events[] = self::toEvent($row);
        }
        return $events;
    }

    /**
     * @param array{title: string, location: string, description: string, fullday: bool, start: int, end: int, remind_days: int} $data
     * @return int id
     */
    public function save(?Event $old, int $objId, array $data, int $userId): int
    {
        $values = [
            'title' => ['text', mb_substr($data['title'], 0, 255)],
            'location' => ['text', mb_substr($data['location'], 0, 255)],
            'description' => ['clob', $data['description']],
            'fullday' => ['integer', $data['fullday'] ? 1 : 0],
            'start_ts' => ['integer', $data['start']],
            'end_ts' => ['integer', max($data['start'], $data['end'])],
            'remind_days' => ['integer', max(0, $data['remind_days'])],
        ];
        if ($old === null) {
            $id = (int) $this->db->nextId('xsa_event');
            $this->db->insert('xsa_event', $values + [
                'id' => ['integer', $id],
                'obj_id' => ['integer', $objId],
                'reminded' => ['integer', 0],
                'created_by' => ['integer', $userId],
                'created_at' => ['integer', time()],
            ]);
            return $id;
        }
        // the reminder goes again only if the DAY changed (not the time; user decision 2026-12-18)
        if (date('Y-m-d', $old->start) !== date('Y-m-d', $data['start'])) {
            $values['reminded'] = ['integer', 0];
        }
        $this->db->update('xsa_event', $values, ['id' => ['integer', $old->id]]);
        return $old->id;
    }

    public function setReminded(int $id): void
    {
        $this->db->update('xsa_event', ['reminded' => ['integer', 1]], ['id' => ['integer', $id]]);
    }

    public function delete(int $id): void
    {
        $this->db->manipulateF('DELETE FROM xsa_event_cal WHERE event_id = %s', ['integer'], [$id]);
        $this->db->manipulateF('DELETE FROM xsa_event WHERE id = %s', ['integer'], [$id]);
    }

    /** @return array<string, int> target ("school" or "ref:<id>") => cal_id (0 = not written) */
    public function targets(int $eventId): array
    {
        $set = $this->db->queryF('SELECT target, cal_id FROM xsa_event_cal WHERE event_id = %s', ['integer'], [$eventId]);
        $targets = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $targets[(string) $row['target']] = (int) $row['cal_id'];
        }
        return $targets;
    }

    public function setTarget(int $eventId, string $target, int $calId): void
    {
        $this->db->replace('xsa_event_cal', ['event_id' => ['integer', $eventId], 'target' => ['text', $target]], ['cal_id' => ['integer', $calId]]);
    }

    public function removeTarget(int $eventId, string $target): void
    {
        $this->db->manipulateF('DELETE FROM xsa_event_cal WHERE event_id = %s AND target = %s', ['integer', 'text'], [$eventId, $target]);
    }

    /** Ref id of the group or course the object belongs to (tab "Schulias"), 0: none, deleted or in the trash. */
    public function ownGroup(int $objId): int
    {
        $refId = (new GroupLink($this->db))->groupOf($objId);
        return $refId > 0 && \ilObject::_exists($refId, true) && !\ilObject::_isInTrash($refId) ? $refId : 0;
    }

    /** @return list<int> ref ids of the groups/courses: the own one always first, then those linked in the settings */
    public function groups(int $objId): array
    {
        $own = $this->ownGroup($objId);
        return array_values(array_unique($own > 0 ? [$own, ...$this->linkedGroups($objId)] : $this->linkedGroups($objId)));
    }

    /** @return list<int> only those linked in the settings */
    private function linkedGroups(int $objId): array
    {
        $set = $this->db->queryF('SELECT ref_id FROM xsa_event_grp WHERE obj_id = %s', ['integer'], [$objId]);
        $ids = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $ids[] = (int) $row['ref_id'];
        }
        return $ids;
    }

    /** @param list<int> $refIds the own group is never stored: it follows the assignment of the object */
    public function setGroups(int $objId, array $refIds): void
    {
        $refIds = array_diff($refIds, [$this->ownGroup($objId)]);
        $this->db->manipulateF('DELETE FROM xsa_event_grp WHERE obj_id = %s', ['integer'], [$objId]);
        foreach (array_unique(array_map('intval', $refIds)) as $refId) {
            if ($refId > 0) {
                $this->db->insert('xsa_event_grp', ['obj_id' => ['integer', $objId], 'ref_id' => ['integer', $refId]]);
            }
        }
    }

    /** Preset of "Erinnerung … Tage vorher" for new appointments (0 = off). */
    public function remindPreset(int $objId): int
    {
        $set = $this->db->queryF('SELECT event_remind FROM xsa_data WHERE id = %s', ['integer'], [$objId]);
        $row = $this->db->fetchAssoc($set);
        return $row ? (int) $row['event_remind'] : 0;
    }

    public function setRemindPreset(int $objId, int $days): void
    {
        $this->db->update('xsa_data', ['event_remind' => ['integer', max(0, $days)]], ['id' => ['integer', $objId]]);
    }

    /**
     * Rows only; the calendar entries are removed by EventCalendar::deleteObject().
     *
     * @param bool $keepSettings keep the linked groups (trash, "Demodaten löschen")
     */
    public function deleteByObject(int $objId, bool $keepSettings = false): void
    {
        foreach ($this->byObject($objId) as $event) {
            $this->delete($event->id);
        }
        if ($keepSettings) {
            return;
        }
        $this->db->manipulateF('DELETE FROM xsa_event_grp WHERE obj_id = %s', ['integer'], [$objId]);
    }

    /** @param array<string, mixed> $row */
    private static function toEvent(array $row): Event
    {
        return new Event(
            (int) $row['id'],
            (int) $row['obj_id'],
            (string) ($row['title'] ?? ''),
            (string) ($row['location'] ?? ''),
            (string) ($row['description'] ?? ''),
            (int) $row['fullday'] === 1,
            (int) $row['start_ts'],
            (int) $row['end_ts'],
            (int) $row['remind_days'],
            (int) $row['reminded'] === 1,
            (int) $row['created_by']
        );
    }
}
