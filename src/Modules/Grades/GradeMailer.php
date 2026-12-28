<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades;

use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\Modules\Grades\Data\GradeQuery;
use SchoolAdministration\Modules\Grades\Data\GradeTexts;

/**
 * Invitation and reminder of a grade query: one ILIAS mail from the
 * account of the sender (it shows in her "Gesendet"), the teachers in "To".
 * Text blocks of Modules › Notenabfrage › Mail texts; never a student.
 * Only persons with "write" on the object get it.
 */
final class GradeMailer
{
    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
    }

    /**
     * @param 'invite'|'remind' $kind
     * @param list<int>             $userIds
     * @param array<string, string> $extra more placeholders
     * @return list<int> the persons the mail went to (empty: nothing sent)
     */
    public function send(string $kind, int $senderId, Entry $entry, GradeQuery $query, int $refId, array $userIds, array $extra = []): array
    {
        global $DIC;
        $logins = [];
        $to = [];
        foreach (array_unique($userIds) as $usrId) {
            $login = (string) \ilObjUser::_lookupLogin($usrId);
            if ($login === '' || $usrId === $senderId || !$DIC->access()->checkAccessOfUser($usrId, 'write', '', $refId)) {
                continue;
            }
            $logins[] = $login;
            $to[] = $usrId;
        }
        if ($logins === [] || \SchoolAdministration\Demo\Demo::isDemo($entry->objId)) {
            return [];
        }
        $texts = new GradeTexts($this->db, $this->plugin);
        $values = $extra + self::values($entry, $query, $refId, $senderId);
        $errors = (new \ilMail($senderId))->enqueue(
            implode(',', $logins),
            '',
            '',
            TextBlocks::fill($texts->get('mail_' . $kind . '_subject'), $values),
            TextBlocks::fill($texts->get('mail_' . $kind . '_body'), $values),
            []
        );
        return $errors === [] ? $to : [];
    }

    /**
     * Reminder: one mail per teacher with what she still misses ({Fehlt}:
     * subject or column and number, never a student) and the link.
     *
     * @param array<int, array<int, int>> $missing usr id => column id => empty cells
     * @return list<int> the persons a mail went to
     */
    public function remind(int $senderId, Entry $entry, GradeQuery $query, int $refId, array $missing): array
    {
        $sent = [];
        foreach ($missing as $usrId => $columns) {
            $extra = ['Fehlt' => self::missingText($this->plugin, $query, $columns)];
            if ($this->send('remind', $senderId, $entry, $query, $refId, [$usrId], $extra) !== []) {
                $sent[] = $usrId;
            }
        }
        return $sent;
    }

    /** @param array<int, int> $columns column id => empty cells */
    public static function missingText(\ilPlugin $plugin, GradeQuery $query, array $columns): string
    {
        if ($query->isAssess()) {
            // her own column, named after her
            return sprintf($plugin->txt('grd_q_missing_count'), array_sum($columns));
        }
        $lines = [];
        foreach ($query->columns as $c) {
            if (($columns[$c['id']] ?? 0) > 0) {
                $lines[] = sprintf($plugin->txt('grd_q_missing_line'), $c['title'], $columns[$c['id']]);
            }
        }
        return implode("\n", $lines);
    }

    /**
     * "Alle Noten sind eingetragen": once to the creator, from the system
     * (switch "Mich benachrichtigen…" of the query).
     */
    public function complete(Entry $entry, GradeQuery $query, int $refId): bool
    {
        $login = (string) \ilObjUser::_lookupLogin($query->createdBy);
        if ($login === '' || \SchoolAdministration\Demo\Demo::isDemo($entry->objId)) {
            return false;
        }
        $texts = new GradeTexts($this->db, $this->plugin);
        $values = self::values($entry, $query, $refId, $query->createdBy);
        $errors = (new \ilMail(ANONYMOUS_USER_ID))->enqueue(
            $login,
            '',
            '',
            TextBlocks::fill($texts->get('mail_complete_subject'), $values),
            TextBlocks::fill($texts->get('mail_complete_body'), $values),
            []
        );
        return $errors === [];
    }

    /** @return array<string, string> placeholders of the mail texts */
    public static function values(Entry $entry, GradeQuery $query, int $refId, int $senderId): array
    {
        \SchoolAdministration\Config\PublicLinks::ensureHttpPath();
        $name = \ilObjUser::_lookupName($senderId);
        return [
            'Titel' => $entry->title,
            'Klasse' => $query->classTitle,
            'Datum' => $date = ($query->deadline !== null ? date('d.m.Y', (int) strtotime($query->deadline)) : '–'),
            // the former name, for texts changed before it was renamed
            'Frist' => $date,
            'Link' => \ilLink::_getStaticLink($refId, 'xsa'),
            'Absender' => trim(($name['firstname'] ?? '') . ' ' . ($name['lastname'] ?? '')),
        ];
    }
}
