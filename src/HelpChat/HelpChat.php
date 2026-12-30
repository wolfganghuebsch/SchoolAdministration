<?php

declare(strict_types=1);

namespace SchoolAdministration\HelpChat;

use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityRoleRepository;
use SchoolAdministration\Config\PluginName;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Help\HelpBook;
use SchoolAdministration\Hub\GroupStaff;
use SchoolAdministration\Hub\LearningPages;
use SchoolAdministration\Module\ModuleRegistry;

/**
 * Help chat (user messages 2026-12-29): answers questions about ILIAS and
 * this plugin from their help. The question goes to the AI service of the
 * plugin LearningPageAssistant, which also counts and limits; here nothing
 * is stored. Off until the administration confirms that the school has a
 * contract for data processing with that service.
 */
final class HelpChat
{
    public const SETTING_ON = 'helpchat_on';
    public const SETTING_CONTRACT = 'helpchat_contract';
    public const SETTING_STUDENTS = 'helpchat_students';
    /** Reference ids as a list; until 1.7.234 one number. */
    private const SETTING_MANUALS = 'helpchat_manual_ref';
    /** '' = the text of the language file */
    public const SETTING_TASK = 'helpchat_task';
    /** The name the other plugin counts and logs under. */
    private const CALLER = 'Schulias';
    /** What the other plugin may answer instead of a text. */
    private const ERRORS = ['off', 'too_long', 'limit', 'busy', 'quota', 'refused', 'timeout', 'failed'];
    /** Room for the task, the format and the page beside the passages. */
    private const RESERVE = 1200;

    /** @var array<int, bool> */
    private static array $may = [];

    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
    }

    /** Never without the contract, however the switch got there. */
    public static function isOn(): bool
    {
        $settings = new Settings();
        return $settings->getBool(self::SETTING_ON) && $settings->getBool(self::SETTING_CONTRACT);
    }

    /** The other plugin is there and has a connection to an AI service. */
    public static function isReady(): bool
    {
        return LearningPages::call('isAiReady') === true;
    }

    /** Teachers and the school management; students only if the administration wants it. Never companies or parents. */
    public static function mayAsk(int $userId): bool
    {
        return self::$may[$userId] ??= $userId > 0 && $userId !== ANONYMOUS_USER_ID && self::isOn()
            && (self::isStaff($userId) || self::isStudent($userId)) && self::isReady();
    }

    public static function isStaff(int $userId): bool
    {
        return GroupStaff::isTeacher($userId) || GroupStaff::isManagement($userId);
    }

    /** Students ask only about ILIAS, so its help must be there or a manual they may read. */
    private static function isStudent(int $userId): bool
    {
        global $DIC;
        $settings = new Settings();
        return $settings->getBool(self::SETTING_STUDENTS)
            && $DIC->rbac()->review()->isAssignedToAtLeastOneGivenRole($userId, (new EntityRoleRepository($DIC->database()))->getRoles(Entity::STUDENTS))
            && self::manuals($userId) !== [];
    }

    /** @return list<int> the learning modules chosen, also those that are gone */
    public static function manualRefs(): array
    {
        return self::readRefs((new Settings())->get(self::SETTING_MANUALS));
    }

    /** @param list<int> $refIds */
    public static function chooseManuals(array $refIds): void
    {
        (new Settings())->setIntList(self::SETTING_MANUALS, self::cleanRefs($refIds));
    }

    /** @return list<int> */
    public static function readRefs(string $stored): array
    {
        return self::cleanRefs((array) json_decode($stored, true));
    }

    /**
     * @param array<mixed> $refIds
     * @return list<int>
     */
    private static function cleanRefs(array $refIds): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $refIds), static fn(int $id): bool => $id > 0)));
    }

    /** @return array<int, Manual> the learning modules chosen in addition to the help of ILIAS, by reference id */
    public static function chosenManuals(): array
    {
        global $DIC;
        $manuals = [];
        foreach (self::manualRefs() as $refId) {
            $manuals[$refId] = Manual::inRepository($DIC->database(), $refId);
        }
        return array_filter($manuals, static fn(Manual $m): bool => $m->exists());
    }

    /** @return list<Manual> the help of ILIAS: every package switched on there */
    public static function iliasHelp(): array
    {
        global $DIC;
        $packages = array_map(static fn(int $id): Manual => Manual::ofIlias($DIC->database(), $id), OnlineHelp::moduleIds());
        return array_values(array_filter($packages, static fn(Manual $m): bool => $m->exists()));
    }

    /** @return list<Manual> what this person may read about ILIAS */
    public static function manuals(int $userId): array
    {
        return array_values(array_filter([...self::iliasHelp(), ...array_values(self::chosenManuals())], static fn(Manual $m): bool => $m->mayRead($userId)));
    }

    public static function task(\ilPlugin $plugin): string
    {
        $own = trim((new Settings())->get(self::SETTING_TASK));
        return $own !== '' ? PluginName::fill($own) : $plugin->txt('hc_task');
    }

    /** Topics of the help for the administration only for who has it. */
    public static function isAdmin(int $userId): bool
    {
        global $DIC;
        return $DIC->rbac()->review()->isAssigned($userId, SYSTEM_ROLE_ID);
    }

    /**
     * @param list<array{role: string, text: string}>  $history see ChatPrompt::history()
     * @param \Closure(string, string, string): string $url     book, topic, section => address in the help
     * @return array{error: string, text: string, passages: list<Passage>, known: bool} error: '' or one of ERRORS
     */
    public function ask(int $userId, string $question, array $history, string $page, \Closure $url): array
    {
        $earlier = implode(' ', array_column(array_slice(array_filter($history, static fn(array $m): bool => $m['role'] === 'user'), -2), 'text'));
        $task = self::task($this->plugin);
        $format = $this->plugin->txt('hc_format');
        $room = ChatPrompt::MAX_INSTRUCTION - strlen($task) - strlen($format) - self::RESERVE;
        $passages = $this->passages($userId, $question, $earlier, $page, $url, $room);
        // nothing in the help: no request, no costs, nothing invented
        if ($passages === []) {
            return ['error' => '', 'text' => $this->plugin->txt('hc_nothing'), 'passages' => [], 'known' => false];
        }
        $where = $page !== '' ? sprintf($this->plugin->txt('hc_page'), $page) : '';
        $instruction = ChatPrompt::instruction($task, $format, $where, $passages);
        $answer = LearningPages::call('askAi', [self::CALLER, $userId, $instruction, $history, $question]);
        $text = is_array($answer) && ($answer['ok'] ?? false) === true && is_string($answer['text'] ?? null) ? trim($answer['text']) : '';
        if ($text === '') {
            $error = is_array($answer) ? ($answer['error'] ?? '') : 'off';
            return ['error' => in_array($error, self::ERRORS, true) ? $error : 'failed', 'text' => '', 'passages' => [], 'known' => true];
        }
        $read = ChatPrompt::read($text, $passages);
        return ['error' => $read['text'] === '' ? 'failed' : '', ...$read];
    }

    /** @return list<Passage> */
    private function passages(int $userId, string $question, string $earlier, string $page, \Closure $url, int $room): array
    {
        global $DIC;
        $all = [];
        $others = 0;
        if (self::isStaff($userId)) {
            foreach ([HelpBook::HELP => 'hc_source_help', HelpBook::SCENARIOS => 'help_scenarios'] as $name => $source) {
                $book = HelpBook::load($name, $DIC->language()->getLangKey(), PluginName::fill(...))
                    ->visible(self::isAdmin($userId), static fn(string $id): bool => ModuleRegistry::isEnabled($id));
                $all = [...$all, ...HelpTexts::passages($book, $this->plugin->txt($source), static fn(string $topic, string $section): string => $url($name, $topic, $section))];
            }
        }
        $stems = array_slice(PassageSearch::stems($question . ' ' . $earlier), 0, 12);
        foreach (self::manuals($userId) as $manual) {
            $pages = $manual->passages($stems);
            $all = [...$all, ...$pages['passages']];
            $others += $pages['others'];
        }
        return PassageSearch::find($all, $question, $earlier, $page, $room, others: $others);
    }
}
