<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Submissions\Data;

/**
 * One column of a Klassengeschäft (user decision 2026-12-17): "Abhaken"
 * (a tick per student), "Text" (e.g. "15 €"; filled = handed in) or
 * "Text ohne Erinnerung" (a note, never open). A student is open in a
 * column while it has no tick or no text. Id 0 is the one column
 * of a Klassengeschäft made before there were columns (title '' = the
 * default "Abgegeben").
 */
final class Column
{
    public const CHECK = 'check';
    /** a text column (stored as 'note', its name in 1.7.105) */
    public const TEXT = 'note';
    /** a text without reminder: never open */
    public const INFO = 'info';
    public const KINDS = [self::CHECK, self::TEXT, self::INFO];

    public function __construct(
        public readonly int $id,
        public readonly int $entryId,
        public readonly int $pos,
        public readonly string $title,
        public readonly string $kind = self::CHECK
    ) {
    }

    public function isCheck(): bool
    {
        return $this->kind === self::CHECK;
    }

    /** Counts for "handed in" and the reminders (not a text without reminder). */
    public function reminds(): bool
    {
        return $this->kind !== self::INFO;
    }

    public static function kind(string $kind): string
    {
        return in_array($kind, self::KINDS, true) ? $kind : self::CHECK;
    }

    public function label(string $default): string
    {
        return $this->title !== '' ? $this->title : $default;
    }

    /**
     * The columns a student has not handed in: no tick, or an empty text.
     *
     * @param list<self> $columns
     * @param array<int, array<int, mixed>> $ticks column id => student id => tick
     * @param array<int, array<int, string>> $texts column id => student id => text
     * @return list<self>
     */
    public static function missing(array $columns, array $ticks, array $texts, int $studentId): array
    {
        return array_values(array_filter($columns, static fn(self $c): bool => !$c->reminds() ? false : ($c->isCheck()
            ? !isset($ticks[$c->id][$studentId])
            : trim($texts[$c->id][$studentId] ?? '') === '')));
    }

    /**
     * What a reminder names as missing: the titles of the missing columns;
     * with only one column the Klassengeschäft itself (e.g. "Kopiergeld",
     * not "Abgegeben").
     *
     * @param list<self> $columns all columns
     * @param list<self> $missing
     */
    public static function missingText(array $columns, array $missing, string $entryTitle, string $default): string
    {
        if (count(array_filter($columns, static fn(self $c): bool => $c->reminds())) <= 1) {
            return $entryTitle;
        }
        return implode(', ', array_map(static fn(self $c): string => $c->label($default), $missing));
    }
}
