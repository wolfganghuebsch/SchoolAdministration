<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Submissions;

use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\Modules\Submissions\Data\Column;
use SchoolAdministration\Modules\Submissions\Data\SbmTexts;
use SchoolAdministration\Modules\Submissions\Data\Submission;
use SchoolAdministration\School\AccountLinks;
use SchoolAdministration\School\Record;

/**
 * Announcement and reminder of a submission (user decision 2026-12-17):
 * ILIAS mail from the account of the sender to the students who have not
 * handed in (only CONFIRMED ILIAS accounts, Schüler*innen › ILIAS-Konten)
 * and, if chosen, to the e-mail addresses of their parents; everybody in
 * Bcc, the sheet attached. The mail names only the submission, never a
 * student.
 */
final class SbmMailer
{
    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
    }

    /**
     * Who would get the mail.
     *
     * @param list<Student> $students who has not handed in
     * @param array<string, string|null> $map
     * @return array{logins: list<string>, emails: list<string>, no_account: int, no_parent_mail: int}
     */
    public static function recipients(\ilDBInterface $db, int $objId, array $students, array $map, bool $parents): array
    {
        $links = (new AccountLinks($db, $objId))->confirmed();
        $logins = [];
        $emails = [];
        $noAccount = 0;
        $noParentMail = 0;
        foreach ($students as $s) {
            $login = isset($links[$s->id]) ? (string) \ilObjUser::_lookupLogin($links[$s->id]) : '';
            if ($login !== '') {
                $logins[] = $login;
            } else {
                $noAccount++;
            }
            if ($parents) {
                $found = false;
                foreach ([1, 2] as $n) {
                    $mail = trim(Record::value($s->row, $map, 'p' . $n . '_email'));
                    if ($mail !== '' && filter_var($mail, FILTER_VALIDATE_EMAIL)) {
                        $emails[] = $mail;
                        $found = true;
                    }
                }
                if (!$found) {
                    $noParentMail++;
                }
            }
        }
        return [
            'logins' => array_values(array_unique($logins)),
            'emails' => array_values(array_unique($emails)),
            'no_account' => $noAccount,
            'no_parent_mail' => $noParentMail,
        ];
    }

    /**
     * Mails everybody who still misses something, one mail per kind of gap
     * ({Fehlt}: what is missing, the same for all in Bcc), never a name.
     *
     * @param 'new'|'remind' $kind
     * @param list<Student> $students active students of the class
     * @param array<string, string|null> $map
     * @param list<Column> $columns
     * @param array<int, array<int, mixed>> $ticks
     * @param array<int, array<int, string>> $texts
     * @return array{students: int, parents: int, no_account: int, no_parent_mail: int, failed: int}|null null: nobody to send to; "failed": mails ILIAS refused
     */
    public function sendToOpen(string $kind, int $senderId, string $title, Submission $s, int $objId, int $refId, array $students, array $map, array $columns, array $ticks, array $texts, string $fileName, string $fileContent): ?array
    {
        if (\SchoolAdministration\Demo\Demo::isDemo($objId)) {
            return null;
        }
        $default = $this->plugin->txt('sbm_col_done');
        $groups = [];
        foreach ($students as $st) {
            $missing = Column::missing($columns, $ticks, $texts, $st->id);
            if ($missing === []) {
                continue;
            }
            $key = implode(',', array_map(static fn(Column $c): int => $c->id, $missing));
            $groups[$key]['missing'] = Column::missingText($columns, $missing, $title, $default);
            $groups[$key]['students'][] = $st;
        }
        $total = ['students' => 0, 'parents' => 0, 'no_account' => 0, 'no_parent_mail' => 0, 'failed' => 0];
        $any = false;
        foreach ($groups as $group) {
            $recipients = self::recipients($this->db, $objId, $group['students'], $map, $s->parents);
            $total['no_account'] += $recipients['no_account'];
            $total['no_parent_mail'] += $recipients['no_parent_mail'];
            if ($recipients['logins'] === [] && $recipients['emails'] === []) {
                continue;
            }
            $any = true;
            if ($this->send($kind, $senderId, $title, $s, $objId, $refId, $recipients, $fileName, $fileContent, $group['missing'])) {
                $total['students'] += count($recipients['logins']);
                $total['parents'] += count($recipients['emails']);
            } else {
                $total['failed']++;
            }
        }
        return $any ? $total : null;
    }

    /**
     * @param 'new'|'remind' $kind
     * @param array{logins: list<string>, emails: list<string>} $recipients
     * @return bool sent
     */
    public function send(string $kind, int $senderId, string $title, Submission $s, int $objId, int $refId, array $recipients, string $fileName, string $fileContent, string $missing = ''): bool
    {
        $bcc = array_merge($recipients['logins'], $recipients['emails']);
        if ($bcc === [] || \ilObjUser::_lookupLogin($senderId) === '' || \SchoolAdministration\Demo\Demo::isDemo($objId)) {
            return false;
        }
        $attachments = [];
        if ($fileContent !== '' && $fileName !== '') {
            try {
                // stored in the sender's mail attachments like a file added in the mail form
                $attachments[] = (new \ilFileDataMail($senderId))->storeAsAttachment($fileName, $fileContent);
            } catch (\Throwable) {
                $attachments = [];
            }
        }
        \SchoolAdministration\Config\PublicLinks::ensureHttpPath();
        $name = \ilObjUser::_lookupName($senderId);
        $values = [
            'Titel' => $title,
            // name of the placeholder before the module was called "Klassengeschäfte"
            'Abgabe' => $title,
            'Klasse' => \ilObjSchoolAdministration::lookupClassTitle($objId),
            'Datum' => $s->deadline !== null ? date('d.m.Y', (int) strtotime($s->deadline)) : '–',
            'Absender' => trim(($name['firstname'] ?? '') . ' ' . ($name['lastname'] ?? '')),
            'Fehlt' => $missing !== '' ? $missing : $title,
        ];
        $texts = new SbmTexts($this->db, $this->plugin);
        // ILIAS needs a recipient in "To": the sender (a copy for her inbox), everybody else in Bcc
        $errors = (new \ilMail($senderId))->enqueue(
            (string) \ilObjUser::_lookupLogin($senderId),
            '',
            implode(',', $bcc),
            TextBlocks::fill($texts->get('mail_' . $kind . '_subject'), $values),
            TextBlocks::fill($texts->get('mail_' . $kind . '_body'), $values),
            $attachments
        );
        return $errors === [];
    }
}
