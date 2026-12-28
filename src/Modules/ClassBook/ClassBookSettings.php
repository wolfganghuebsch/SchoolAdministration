<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook;

use SchoolAdministration\Config\Settings;
use SchoolAdministration\Modules\ClassBook\Data\Blocks;
use SchoolAdministration\Modules\ClassBook\Data\Marks;

/** Installation-wide settings of the class book (prefix "cb_"): the hours of a day, the deadline for excuses, the monthly backup and the retention. */
final class ClassBookSettings
{
    /** Proposed when the deadline is switched on. */
    public const DUE_DAYS = 14;
    /** Who can be told by mail. */
    public const DUE_MAIL_TO = ['students', 'parents', 'companies'];
    /** Mail texts: for the students, for parents and companies. */
    public const DUE_TEXTS = ['student_subject', 'student_body', 'other_subject', 'other_body'];
    /** Texts of the mail with the backup; "big": the file is too large for a mail. */
    public const BACKUP_TEXTS = ['subject', 'body', 'big'];
    private const KEEP_DAYS = 366;

    public function __construct(private readonly Settings $settings = new Settings())
    {
    }

    public function blocks(): Blocks
    {
        return Blocks::fromJson($this->settings->get('cb_hours', ''));
    }

    public function saveBlocks(Blocks $blocks): void
    {
        $this->settings->set('cb_hours', $blocks->toJson());
    }

    /** @return array<string, string> code => symbol of the school, only where it differs from the usual one */
    public function symbols(): array
    {
        $symbols = json_decode($this->settings->get('cb_symbols', ''), true);
        return is_array($symbols) ? Marks::cleanSymbols(array_filter($symbols, is_string(...))) ?? [] : [];
    }

    /** @param array<string, string> $symbols from Marks::cleanSymbols() */
    public function saveSymbols(array $symbols): void
    {
        $this->settings->set('cb_symbols', $symbols === [] ? '' : (string) json_encode($symbols, JSON_UNESCAPED_UNICODE));
    }

    /** Days until an open absence is unexcused, 0: never (default). */
    public function dueDays(): int
    {
        return max(0, (int) $this->settings->get('cb_due_days', '0'));
    }

    /** The day the deadline was switched on; first asked for after a transfer of the settings: today. */
    public function dueSince(): string
    {
        $since = $this->settings->get('cb_due_since', '');
        if ($since === '') {
            $since = date('Y-m-d');
            $this->settings->set('cb_due_since', $since);
        }
        return $since;
    }

    public function saveDueDays(int $days): void
    {
        if ($days > 0 && $this->dueDays() === 0) {
            $this->settings->set('cb_due_since', date('Y-m-d'));
        }
        $this->settings->set('cb_due_days', (string) max(0, $days));
    }

    /** @param 'students'|'parents'|'companies' $who off by default */
    public function dueMailTo(string $who): bool
    {
        return $this->settings->get('cb_due_mail_' . $who, '0') === '1';
    }

    /** Is anybody told? */
    public function dueMails(): bool
    {
        return array_filter(self::DUE_MAIL_TO, $this->dueMailTo(...)) !== [];
    }

    /** @param value-of<self::DUE_TEXTS> $part the default comes from the language file until changed */
    public function dueText(string $part, \ilPlugin $plugin): string
    {
        $text = $this->settings->get('cb_due_' . $part, '');
        return $text !== '' ? $text : str_replace('\n', "\n", $plugin->txt('cb_due_tb_' . $part));
    }

    /**
     * An empty or unchanged text is not stored: it follows the language file.
     *
     * @param array<string, bool>   $mailTo
     * @param array<string, string> $texts
     */
    public function saveDueMail(array $mailTo, array $texts, \ilPlugin $plugin): void
    {
        foreach (self::DUE_MAIL_TO as $who) {
            $this->settings->set('cb_due_mail_' . $who, ($mailTo[$who] ?? false) ? '1' : '0');
        }
        foreach (self::DUE_TEXTS as $part) {
            $text = trim(str_replace("\r\n", "\n", $texts[$part] ?? ''));
            $default = str_replace('\n', "\n", $plugin->txt('cb_due_tb_' . $part));
            $this->settings->set('cb_due_' . $part, $text === $default ? '' : $text);
        }
    }

    /** The monthly backup by mail; it only goes to who has set a password. */
    public function backupOn(): bool
    {
        return $this->settings->get('cb_backup_on', '1') === '1';
    }

    /** @param value-of<self::BACKUP_TEXTS> $part the default comes from the language file until changed */
    public function backupText(string $part, \ilPlugin $plugin): string
    {
        $text = $this->settings->get('cb_backup_' . $part, '');
        return $text !== '' ? $text : str_replace('\n', "\n", $plugin->txt('cb_backup_tb_' . $part));
    }

    public function saveBackupOn(bool $on): void
    {
        $this->settings->set('cb_backup_on', $on ? '1' : '0');
    }

    /** An empty or unchanged text is not stored. @param array<string, string> $texts */
    public function saveBackupTexts(array $texts, \ilPlugin $plugin): void
    {
        foreach (self::BACKUP_TEXTS as $part) {
            $text = trim(str_replace("\r\n", "\n", $texts[$part] ?? ''));
            $default = str_replace('\n', "\n", $plugin->txt('cb_backup_tb_' . $part));
            $this->settings->set('cb_backup_' . $part, $text === $default ? '' : $text);
        }
    }

    /** Closing an hour writes a news item into the ILIAS group. */
    public function shareNews(): bool
    {
        return $this->settings->get('cb_share_news', '1') === '1';
    }

    /** Closing an hour with a task writes it into an ILIAS exercise ("To-Dos"). */
    public function shareTasks(): bool
    {
        return $this->settings->get('cb_share_tasks', '1') === '1';
    }

    /** Students see their own absences on the dashboard. */
    public function showOwn(): bool
    {
        return $this->settings->get('cb_show_own', '1') === '1';
    }

    public function saveShare(bool $news, bool $tasks, bool $own): void
    {
        $this->settings->set('cb_show_own', $own ? '1' : '0');
        $this->settings->set('cb_share_news', $news ? '1' : '0');
        $this->settings->set('cb_share_tasks', $tasks ? '1' : '0');
    }

    public function keepOn(): bool
    {
        return $this->settings->get('cb_keep_on', '1') === '1';
    }

    /** Days after the end of the school year of the last period of the class. */
    public function keepDays(): int
    {
        return max(1, (int) $this->settings->get('cb_keep_days', (string) self::KEEP_DAYS));
    }

    public function saveKeep(bool $on, int $days): void
    {
        $this->settings->set('cb_keep_on', $on ? '1' : '0');
        $this->settings->set('cb_keep_days', (string) max(1, $days));
    }
}
