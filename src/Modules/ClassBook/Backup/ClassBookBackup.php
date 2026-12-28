<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Backup;

use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Modules\ClassBook\ClassBookModule;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;
use SchoolAdministration\School\Staff;

/**
 * The backup of a class book (user messages 2026-12-27): the whole book as
 * PDF and Excel file, readable without ILIAS and the plugin, in a ZIP with
 * the password of the teacher. Once a month by ILIAS mail to every class
 * teacher who has set a password, any time by a button. A book nobody has
 * changed since her last mail is not sent again.
 */
final class ClassBookBackup
{
    /** @var array<int, array<string, string>> entry id => files, made once per run */
    private array $made = [];

    public function __construct(private readonly \ilPlugin $plugin, private readonly \ilDBInterface $db, private readonly BackupPassword $passwords)
    {
    }

    /** The first run of a new month sends, for a new password the next run. */
    public static function isDue(int $sent, int $changed, int $now): bool
    {
        return $changed > $sent && date('Y-m', $sent) !== date('Y-m', $now);
    }

    /** @return array{mails: int, failed: int} */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $result = ['mails' => 0, 'failed' => 0];
        $settings = new ClassBookSettings();
        if (!$settings->backupOn()) {
            return $result;
        }
        $books = [];
        $repo = new BookRepository($this->db);
        $log = new BackupLog($this->db);
        $entries = new EntryRepository($this->db);
        foreach ($repo->lastDays() as $objId => $own) {
            if (Demo::isDemo($objId) || !$this->isThere($objId)) {
                continue;
            }
            $teachers = array_values(array_filter(Staff::classTeachers($objId), fn(int $id): bool => \ilObjUser::_lookupActive($id) && $this->passwords->isSet($id)));
            foreach ($teachers === [] ? [] : array_keys($own) as $entryId) {
                $entry = $entries->get($entryId, $objId);
                if ($entry === null || $entry->module !== ClassBookModule::ID) {
                    continue;
                }
                $times = $log->of($entryId);
                $changed = $repo->lastChange($entryId);
                foreach ($teachers as $userId) {
                    if (self::isDue($times[$userId]['sent'] ?? 0, $changed, $now)) {
                        $books[$userId][] = $entry;
                    }
                }
            }
        }
        foreach ($books as $userId => $own) {
            try {
                $sent = $this->send($userId, $own, $now);
            } catch (\Throwable $e) {
                // one broken mailbox must not keep the others from their backup
                \ilLoggerFactory::getRootLogger()->error('xsa_cb_backup: ' . $e->getMessage());
                $sent = false;
            }
            $result[$sent ? 'mails' : 'failed']++;
        }
        return $result;
    }

    /**
     * One mail with one ZIP for all class books of the person.
     *
     * @param list<Entry> $books
     */
    public function send(int $userId, array $books, int $now): bool
    {
        $password = $this->passwords->get($userId);
        $login = (string) \ilObjUser::_lookupLogin($userId);
        if ($password === null || $login === '' || $books === []) {
            return false;
        }
        $zip = $this->zip($books, $password, $now);
        $settings = new ClassBookSettings();
        $pool = new \ilFileDataMail(ANONYMOUS_USER_ID);
        $limit = min($pool->getUploadLimit(), $pool->getAttachmentsTotalSizeLimit() ?? PHP_INT_MAX);
        $fits = strlen($zip) < $limit;
        // system mail: ILIAS cleans the attachments of its own mails by itself
        $sent = (new \ilMail(ANONYMOUS_USER_ID))->enqueue(
            $login,
            '',
            '',
            $settings->backupText('subject', $this->plugin),
            $settings->backupText($fits ? 'body' : 'big', $this->plugin),
            $fits ? [$pool->storeAsAttachment($this->zipName($now), $zip)] : []
        ) === [];
        if ($sent) {
            $log = new BackupLog($this->db);
            foreach ($books as $entry) {
                $log->note($entry->id, $userId, 'sent', $now);
            }
        }
        return $sent;
    }

    /** @param list<Entry> $books */
    public function zip(array $books, #[\SensitiveParameter] string $password, int $now): string
    {
        $files = [];
        foreach ($books as $entry) {
            foreach ($this->files($entry, $now) as $name => $content) {
                // two books of the same name
                $files[isset($files[$name]) ? $entry->id . ' ' . $name : $name] = $content;
            }
        }
        return BackupZip::bytes($files, $password);
    }

    /** @return array<string, string> name => content of PDF and Excel file */
    private function files(Entry $entry, int $now): array
    {
        if (!isset($this->made[$entry->id])) {
            $book = new BookContents($this->db, $this->plugin, $entry);
            $name = self::fileName($book, $now);
            $this->made[$entry->id] = [$name . '.pdf' => BookPdf::bytes($book), $name . '.xlsx' => BookXlsx::bytes($book)];
            try {
                $own = new OwnFormat($this->db, $GLOBALS['DIC']->resourceStorage());
                $bytes = $own->bytes($book);
                if ($bytes !== null) {
                    $this->made[$entry->id][self::ownFileName((string) ($own->get()['title'] ?? ''), $book, $now)] = $bytes;
                }
            } catch (\Throwable $e) {
                // a broken file of the school must not cost anybody the backup
                \ilLoggerFactory::getRootLogger()->error('xsa_cb own format: ' . $e->getMessage());
            }
        }
        return $this->made[$entry->id];
    }

    /** "Klassenbuch BFS1 2027-01-10", only signs every system can store. */
    public static function fileName(BookContents $book, int $now): string
    {
        return self::plain($book->title()) . ' ' . date('Y-m-d', $now);
    }

    /** The file in the form of the school, by its own title. */
    public static function ownFileName(string $title, BookContents $book, int $now): string
    {
        return self::plain($title . ' ' . $book->class) . ' ' . date('Y-m-d', $now) . '.xlsx';
    }

    private static function plain(string $title): string
    {
        $name = strtr($title, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss', '/' => '-']);
        return trim((string) preg_replace('/[^A-Za-z0-9 ._-]+/', '', $name));
    }

    /** Without the class: it stands in the list of mails. */
    public function zipName(int $now): string
    {
        return $this->plugin->txt('cb_backup_file') . '_' . date('Y-m-d', $now) . '.zip';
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
