<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback;

/** One message to the administration: a wish, a problem or praise, about ILIAS or this plugin. */
final class Feedback
{
    public const KINDS = ['idea', 'problem', 'praise'];

    /** What it is about, told by the page it was written on. */
    public const ILIAS = 'ilias';
    public const PLUGIN = 'plugin';
    public const AREAS = [self::ILIAS, self::PLUGIN];

    public const NEW = 'new';
    public const READ = 'read';
    public const PLANNED = 'planned';
    public const DONE = 'done';
    public const DECLINED = 'declined';
    public const STATES = [self::NEW, self::READ, self::PLANNED, self::DONE, self::DECLINED];
    /** Still to decide: the filter "Offen" of the administration. */
    public const OPEN = [self::NEW, self::READ];

    public const MAX_LENGTH = 4000;
    /** Messages of one person within 24 hours: nobody floods the list. */
    public const MAX_PER_DAY = 10;

    public function __construct(
        public readonly int $id,
        public readonly int $usrId,
        public readonly string $kind,
        public readonly string $page,
        public readonly string $version,
        public readonly string $message,
        public readonly string $state,
        public readonly string $answer,
        public readonly int $created,
        public readonly string $area = self::PLUGIN
    ) {
    }

    /**
     * "ILIAS: Kurs" or "<name of the plugin>: Sprechtag › 1. Termin".
     *
     * @param string $pluginName Config\PluginName::get()
     */
    public function place(string $pluginName): string
    {
        return ($this->area === self::ILIAS ? 'ILIAS' : $pluginName) . ($this->page !== '' ? ': ' . $this->page : '');
    }

    /** Short title for lists: the first line of the message. */
    public function title(): string
    {
        $line = trim((string) (preg_split('/\R/u', trim($this->message))[0] ?? ''));
        return mb_strimwidth($line, 0, 90, '…');
    }
}
