<?php

declare(strict_types=1);

namespace SchoolAdministration\Todo;

/**
 * One to-do of one class or of one person: what is to be done until when, and
 * what to open for it. One for a person is never in ILIAS (see PersonTodos).
 */
final class Todo
{
    public const TITLE_MAX = 200;

    /**
     * @param string $due      Y-m-d, '' without a date (only possible with an existing exercise)
     * @param int    $refId    ILIAS object to open, 0: none
     * @param int    $subId    page of a learning module or wiki, 0: the object itself
     * @param bool   $own      the plugin made the assignment; false: it is one of an existing exercise
     * @param int    $usrId    the person it is for, 0: everybody of the group
     * @param int    $done     time the person ticked it, only with $usrId
     * @param bool   $remind   mail the day before to who is not done
     */
    public function __construct(
        public readonly int $id,
        public readonly int $group,
        public readonly string $title,
        public readonly string $due,
        public readonly int $refId,
        public readonly int $subId,
        public readonly string $refTitle,
        public readonly int $assId,
        public readonly bool $own,
        public readonly int $createdBy,
        public readonly int $usrId = 0,
        public readonly int $done = 0,
        public readonly bool $remind = false
    ) {
    }

    /** One line, and "<" never begins a tag: ILIAS prints titles as they are. */
    public static function clean(string $title): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $title));
        return mb_substr((string) preg_replace('~<(?=[a-z/!?])~i', '< ', $line), 0, self::TITLE_MAX);
    }

    /** The day before, or still on the day itself if the cron job did not run; never for one given only then. */
    public static function reminderDue(string $due, int $created, string $today): bool
    {
        if ($due === '' || $due < $today) {
            return false;
        }
        $before = date('Y-m-d', (int) strtotime($due . ' -1 day'));
        return $today >= $before && ($today === $before || date('Y-m-d', $created) < $before);
    }

    /** Until the end of the day. */
    public static function deadline(string $due): ?int
    {
        return $due !== '' ? (int) strtotime($due . ' 23:59') : null;
    }

    /** What stands in the assignment. @param string $link already escaped, '' for none */
    public static function html(string $title, string $openLabel, string $link, string $from): string
    {
        return '<p>' . self::e($title) . ($link !== '' ? '<br><strong>' . self::e($openLabel) . ':</strong> ' . $link : '') . '</p><p>' . self::e($from) . '</p>';
    }

    /** Escaped; the templates of ILIAS swallow {word}. */
    public static function e(string $value): string
    {
        return str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }
}
