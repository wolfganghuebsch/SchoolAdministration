<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback;

use SchoolAdministration\Config\ConfigLink;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\School\PollTexts;

/**
 * Who is told about new messages (user question 2026-12-29, "wie erfahre ich
 * da von nachrichten?"): persons chosen in "Rückmeldungen", nobody at first.
 * They get at most one ILIAS mail a day, only the number and a link, never a
 * name or text, and a number at the button on top of ILIAS. Only who may open
 * the list can be chosen; who may no longer open it is told nothing.
 */
final class Notice
{
    public const SETTING = 'feedback_notify';
    /** Newest message a mail went out for. */
    public const SETTING_LAST = 'feedback_notified_id';
    public const CMD_INBOX = 'inbox';

    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
    }

    /** @return list<int> user ids */
    public static function chosen(): array
    {
        return (new Settings())->getIntList(self::SETTING);
    }

    public static function isRecipient(int $userId): bool
    {
        return in_array($userId, self::chosen(), true) && self::mayOpen($userId);
    }

    private static function mayOpen(int $userId): bool
    {
        global $DIC;
        $refId = ConfigLink::refId();
        return $refId > 0 && $DIC->rbac()->system()->checkAccessOfUser($userId, 'write', $refId);
    }

    /** @return array<int, string> everybody who may open the list: user id => name (login) */
    public static function candidates(): array
    {
        global $DIC;
        $refId = ConfigLink::refId();
        $review = $DIC->rbac()->review();
        $ids = [];
        foreach ($review->getGlobalRoles() as $roleId) {
            if ((int) $roleId === SYSTEM_ROLE_ID || $refId > 0 && $DIC->rbac()->system()->checkPermission($refId, (int) $roleId, 'write')) {
                array_push($ids, ...array_map('intval', $review->assignedUsers((int) $roleId)));
            }
        }
        $people = [];
        foreach (array_unique($ids) as $id) {
            if ($id !== ANONYMOUS_USER_ID && \ilObjUser::_lookupActive($id)) {
                $people[$id] = self::name($id);
            }
        }
        natcasesort($people);
        return $people;
    }

    public static function name(int $userId): string
    {
        $n = \ilObjUser::_lookupName($userId);
        return trim(($n['firstname'] ?? '') . ' ' . ($n['lastname'] ?? '')) . ' (' . ($n['login'] ?? '') . ')';
    }

    /** Works in a mail too: the page of the button leads on to the list. */
    public static function link(): string
    {
        return ILIAS_HTTP_PATH . '/ilias.php?baseClass=ilUIPluginRouterGUI&cmdClass=ilSchoolAdministrationFeedbackGUI&cmd=' . self::CMD_INBOX;
    }

    /** Daily cron job: only if something came since the last mail. @return int number of mails */
    public function mail(): int
    {
        $settings = new Settings();
        $repo = new FeedbackRepository($this->db);
        $newest = $repo->newestNew();
        if ($newest <= $settings->getInt(self::SETTING_LAST)) {
            return 0;
        }
        $texts = new PollTexts($this->db, $this->plugin);
        $values = ['Anzahl' => (string) $repo->countNew(), 'Link' => self::link()];
        $sent = 0;
        foreach (self::chosen() as $userId) {
            $login = (string) \ilObjUser::_lookupLogin($userId);
            if ($login === '' || !\ilObjUser::_lookupActive($userId) || !self::mayOpen($userId)) {
                continue;
            }
            try {
                $errors = (new \ilMail(ANONYMOUS_USER_ID))->enqueue(
                    $login,
                    '',
                    '',
                    TextBlocks::fill($texts->get('mail_feedback_new_subject'), $values),
                    TextBlocks::fill($texts->get('mail_feedback_new_body'), $values),
                    []
                );
                $sent += $errors === [] ? 1 : 0;
            } catch (\Throwable $e) {
                // one broken mailbox must not keep the others from their mail
                \ilLoggerFactory::getRootLogger()->error('xsa_feedback: ' . $e->getMessage());
            }
        }
        if ($sent > 0) {
            $settings->set(self::SETTING_LAST, (string) $newest);
        }
        return $sent;
    }
}
