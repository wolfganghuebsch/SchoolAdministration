<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook;

use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;
use SchoolAdministration\Modules\ClassBook\Data\Marks;
use SchoolAdministration\Modules\ClassBook\Data\Plan;
use SchoolAdministration\School\AccountLinks;
use SchoolAdministration\School\Contacts;
use SchoolAdministration\School\FullTime;
use SchoolAdministration\School\Record;
use SchoolAdministration\School\RecordEditor;
use SchoolAdministration\School\Staff;

/**
 * The deadline for excuses (user messages 2026-12-27): an absence still open
 * ("F") becomes "U" a number of days later. Whoever is switched on is told
 * once by a system mail: the student (confirmed ILIAS account), the parents
 * (only of minors, never in the vocational school) and the training company
 * (e-mail addresses of the student list). The mail says nothing about the
 * student: no name, class, day or absence (data protection, user messages
 * 2026-12-27). It can still be excused afterwards. Runs in the daily cron job.
 */
final class ClassBookDeadline
{
    public function __construct(private readonly \ilPlugin $plugin, private readonly \ilDBInterface $db)
    {
    }

    /**
     * The days count from the day missed, but never from before the last
     * change of the entry (somebody opened it again) or before the deadline
     * was switched on: nobody is surprised by days long past.
     */
    public static function isOver(string $day, string $changed, string $since, int $days, string $today): bool
    {
        return Plan::add(max($day, $changed, $since), $days) < $today;
    }

    /** @return array{days: int, mails: int} days that became unexcused, mails sent */
    public function run(?string $today = null): array
    {
        $settings = new ClassBookSettings();
        $days = $settings->dueDays();
        $result = ['days' => 0, 'mails' => 0];
        if ($days === 0) {
            return $result;
        }
        $today ??= date('Y-m-d');
        $repo = new BookRepository($this->db);
        $over = [];
        foreach ($repo->openMarks() as $m) {
            if (self::isOver($m['day'], date('Y-m-d', $m['changed']), $settings->dueSince(), $days, $today)) {
                $over[$m['entry']][$m['student']][$m['day']][$m['block']] = $m['note'];
            }
        }
        $entries = new EntryRepository($this->db);
        foreach ($over as $entryId => $students) {
            $objId = $entries->objIdOf($entryId);
            if ($objId === 0 || !$this->isThere($objId)) {
                continue;
            }
            foreach ($students as $studentId => $missed) {
                foreach ($missed as $day => $blocks) {
                    foreach ($blocks as $block => $note) {
                        $repo->saveMark($entryId, (string) $day, (string) $block, $studentId, Marks::UNEXCUSED, 0, $note, 0);
                        $repo->log($entryId, (string) $day, (string) $block, $studentId, 'mark', Marks::OPEN, Marks::UNEXCUSED, 0);
                    }
                    $result['days']++;
                }
            }
            if ($settings->dueMails() && !Demo::isDemo($objId)) {
                $result['mails'] += $this->tell($objId, array_keys($students), $settings);
            }
        }
        return $result;
    }

    /** @param list<int> $studentIds */
    private function tell(int $objId, array $studentIds, ClassBookSettings $settings): int
    {
        $links = (new AccountLinks($this->db, $objId))->confirmed();
        $editor = new RecordEditor($this->db, $objId, 0);
        $map = $editor->map();
        // vocational school: the company replaces the parents completely
        $parents = $settings->dueMailTo('parents') && FullTime::isFullTime($this->db, $objId);
        $today = new \DateTimeImmutable('today');
        $logins = [];
        $addresses = [];
        foreach ($editor->students() as $s) {
            if (!in_array($s->id, $studentIds, true)) {
                continue;
            }
            if ($settings->dueMailTo('students') && isset($links[$s->id])) {
                $logins[] = (string) \ilObjUser::_lookupLogin($links[$s->id]);
            }
            if ($parents && $s->isMinorOn($today) === true) {
                $addresses[] = Record::value($s->row, $map, 'p1_email');
                $addresses[] = Record::value($s->row, $map, 'p2_email');
            }
            if ($settings->dueMailTo('companies')) {
                $addresses[] = Record::value($s->row, $map, 'c_email');
            }
        }
        $sent = 0;
        foreach (array_unique(array_filter($logins)) as $login) {
            $sent += $this->send($login, 'student', $objId, $settings) ? 1 : 0;
        }
        foreach (Contacts::emails($addresses) as $address) {
            $sent += $this->send($address, 'other', $objId, $settings) ? 1 : 0;
        }
        return $sent;
    }

    /**
     * System mail, no person sends it. Always one mail each: nobody sees who else got one.
     *
     * @param 'student'|'other' $kind
     */
    private function send(string $to, string $kind, int $objId, ClassBookSettings $settings): bool
    {
        $teachers = array_filter(array_map(static function (int $id): string {
            $n = \ilObjUser::_lookupName($id);
            return trim(($n['firstname'] ?? '') . ' ' . ($n['lastname'] ?? ''));
        }, Staff::classTeachers($objId)));
        try {
            return (new \ilMail(ANONYMOUS_USER_ID))->enqueue(
                $to,
                '',
                '',
                self::fill($settings->dueText($kind . '_subject', $this->plugin), implode(', ', $teachers)),
                self::fill($settings->dueText($kind . '_body', $this->plugin), implode(', ', $teachers)),
                []
            ) === [];
        } catch (\Throwable $e) {
            // one broken mailbox must not keep the others from their mail
            \ilLoggerFactory::getRootLogger()->error('xsa_cb_deadline: ' . $e->getMessage());
            return false;
        }
    }

    /** Without a class teacher the line that names her is left out. */
    public static function fill(string $text, string $teachers): string
    {
        if ($teachers === '') {
            $text = (string) preg_replace('/^.*\{Klassenlehrkraft\}.*(\R|$)/mu', '', $text);
        }
        return TextBlocks::fill($text, ['Klassenlehrkraft' => $teachers]);
    }

    private function isThere(int $objId): bool
    {
        foreach (\ilObject::_getAllReferences($objId) as $refId) {
            if (!\ilObject::_isInTrash((int) $refId)) {
                return true;
            }
        }
        return false;
    }
}
