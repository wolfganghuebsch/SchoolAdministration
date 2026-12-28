<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Share;

/**
 * What the class reads about an hour: subject, content, task and material.
 * It never gets marks, remarks or names, so none can get into a news item.
 */
final class HourText
{
    private const TITLE = 80;

    /**
     * @param array{subject: string, content: string, task: string, due: string} $lesson
     * @param string $when "Montag, 28.12.2026, 1.–2. Stunde"
     * @param string $taskLabel "Aufgabe bis 30.12.2026:"
     * @param list<string> $material links, already escaped
     * @param string $taskLink the task is one of an existing exercise: link to it, already escaped
     */
    public function __construct(
        private readonly array $lesson,
        private readonly string $when,
        private readonly string $taskLabel,
        private readonly string $materialLabel,
        private readonly array $material,
        private readonly string $taskLink = ''
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->lesson['content'] === '' && !$this->hasTask() && $this->material === [];
    }

    public function hasTask(): bool
    {
        return $this->lesson['task'] !== '';
    }

    /** A task written in the class book: it needs an assignment of its own. */
    public function hasOwnTask(): bool
    {
        return $this->hasTask() && $this->taskLink === '';
    }

    /** Until the end of the day "Aufgabe bis", null: without a date. */
    public function deadline(): ?int
    {
        return $this->lesson['due'] !== '' ? (int) strtotime($this->lesson['due'] . ' 23:59') : null;
    }

    /** "Mathe: Dreisatz mit Verhältnissen" */
    public function newsTitle(): string
    {
        return $this->title($this->lesson['content'] !== '' ? $this->lesson['content'] : ($this->hasTask() ? $this->lesson['task'] : $this->materialLabel));
    }

    public function taskTitle(): string
    {
        return $this->title($this->lesson['task']);
    }

    private function title(string $text): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));
        // ILIAS prints titles as they are: "<" never begins a tag
        $line = (string) preg_replace('~<(?=[a-z/!?])~i', '< ', $line);
        if (mb_strlen($line) > self::TITLE) {
            $line = rtrim((string) preg_replace('/\s\S*$/u', '', mb_substr($line, 0, self::TITLE)), ' ,;.:') . ' …';
        }
        $subject = (string) preg_replace('~<(?=[a-z/!?])~i', '< ', $this->lesson['subject']);
        return ($subject !== '' ? $subject . ': ' : '') . $line;
    }

    public function newsHtml(): string
    {
        $lines = [self::e($this->when)];
        // the title has the content already, unless it is longer
        if ($this->lesson['content'] !== '' && (str_ends_with($this->newsTitle(), ' …') || str_contains($this->lesson['content'], "\n"))) {
            $lines[] = nl2br(self::e($this->lesson['content']), false);
        }
        if ($this->hasTask()) {
            $lines[] = '<strong>' . self::e($this->taskLabel) . '</strong> ' . ($this->taskLink !== '' ? $this->taskLink : nl2br(self::e($this->lesson['task']), false));
        }
        return implode('<br>', [...$lines, ...$this->materialLines()]);
    }

    public function taskHtml(): string
    {
        return '<p>' . implode('<br>', [nl2br(self::e($this->lesson['task']), false), ...$this->materialLines()]) . '</p><p>' . self::e($this->when) . '</p>';
    }

    /** @return list<string> */
    private function materialLines(): array
    {
        return $this->material !== [] ? ['<strong>' . self::e($this->materialLabel) . ':</strong> ' . implode(', ', $this->material)] : [];
    }

    public function hash(): string
    {
        return md5($this->newsTitle() . "\n" . $this->newsHtml() . "\n" . $this->lesson['due']);
    }

    private static function e(string $value): string
    {
        // the templates of ILIAS swallow {word}
        return str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }
}
