<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Gui;

use ILIAS\Filesystem\Stream\Streams;
use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Modules\ClassBook\Backup\BackupLog;
use SchoolAdministration\Modules\ClassBook\Backup\BackupPassword;
use SchoolAdministration\Modules\ClassBook\Backup\BookContents;
use SchoolAdministration\Modules\ClassBook\Backup\BookPdf;
use SchoolAdministration\Modules\ClassBook\Backup\BookXlsx;
use SchoolAdministration\Modules\ClassBook\Backup\ClassBookBackup;
use SchoolAdministration\Modules\ClassBook\Backup\OwnFormat;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;
use SchoolAdministration\School\Staff;
use SchoolAdministration\UI\Intro;

/**
 * Tab "Sichern" of a class book (user messages 2026-12-27): the whole book
 * as a ZIP with the teacher's password, to download or by mail to herself;
 * PDF and Excel file also alone. Below it the password, set once for all her classes.
 */
final class BackupGui
{
    /** The page; the other commands begin with it. */
    public const COMMAND = 'cbBackup';
    public const COMMANDS = [self::COMMAND, 'cbBackupZip', 'cbBackupPdf', 'cbBackupXlsx', 'cbBackupOwn', 'cbBackupMail', 'cbBackupPassword', 'cbBackupOff'];

    private const F_PASSWORD = 'cb_backup_password';
    private const F_REPEAT = 'cb_backup_repeat';

    private \ILIAS\DI\Container $dic;
    private \ilCtrlInterface $ctrl;
    private Entry $entry;
    private int $userId;
    private BackupPassword $passwords;

    public function __construct(private readonly \ilSchoolAdministrationEntryGUI $gui, private readonly \ilPlugin $plugin)
    {
        global $DIC;
        $this->dic = $DIC;
        $this->ctrl = $DIC->ctrl();
        $this->entry = $gui->getEntry();
        $this->userId = (int) $DIC->user()->getId();
        $this->passwords = BackupPassword::create();
    }

    public function execute(string $command): string
    {
        return match ($command) {
            'cbBackupZip', 'cbBackupPdf', 'cbBackupXlsx', 'cbBackupOwn' => $this->download($command),
            'cbBackupMail' => $this->mail(),
            'cbBackupPassword' => $this->savePassword(),
            'cbBackupOff' => $this->off(),
            default => $this->page(),
        };
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    /** Also escapes braces: the ILIAS templates swallow {word}. */
    private function e(string $value): string
    {
        return str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    private function back(string $type, string $text): never
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $text, true);
        $this->ctrl->redirect($this->gui, self::COMMAND);
        exit;
    }

    private function page(): string
    {
        $factory = $this->dic->ui()->factory();
        $render = $this->dic->ui()->renderer()->render(...);
        $intro = Intro::html($this->plugin, 'cb_backup_info');
        if ((new BookRepository($this->dic->database()))->lastChange($this->entry->id) === 0) {
            return $intro . $render($factory->messageBox()->info($this->txt('cb_backup_empty')));
        }
        $set = $this->passwords->isSet($this->userId);
        $link = fn(string $command): string => $this->e($this->ctrl->getLinkTarget($this->gui, $command));
        $plain = '<a href="' . $link('cbBackupPdf') . '">PDF</a><a href="' . $link('cbBackupXlsx') . '">Excel</a>';
        $own = $this->ownFormat()->get();
        $plain .= $own === null ? '' : '<a href="' . $link('cbBackupOwn') . '">' . $this->e($own['title']) . '</a>';

        $html = '';
        if ($set) {
            $html = '<div class="xsa-cb-actions"><a class="btn btn-primary" href="' . $link('cbBackupZip') . '">' . $this->e($this->txt('cb_backup_zip')) . '</a>'
                . '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'cbBackupMail')) . '"><button type="submit" class="btn btn-default" name="cmd[cbBackupMail]">' . $this->e($this->txt('cb_backup_mail')) . '</button></form></div>';
        }
        $html .= '<p class="xsa-cb-plain">' . $this->e($this->txt($set ? 'cb_backup_plain' : 'cb_backup_only_plain')) . ' ' . $plain . '</p>';
        $last = (new BackupLog($this->dic->database()))->of($this->entry->id)[$this->userId] ?? null;
        if ($last !== null) {
            $html .= '<p class="help-block">' . $this->e(sprintf($this->txt($last['sent'] > $last['saved'] ? 'cb_backup_last_mail' : 'cb_backup_last_saved'), date('d.m.Y H:i', max($last)))) . '</p>';
        }
        return $intro
            . $render($factory->panel()->standard($this->txt('cb_backup_now'), $factory->legacy($html)))
            . $render($factory->panel()->standard($this->txt('cb_backup_monthly'), $factory->legacy($this->password($set))));
    }

    /** What happens every month and the form for the password. */
    private function password(bool $set): string
    {
        $monthly = (new ClassBookSettings())->backupOn() && in_array($this->userId, Staff::classTeachers($this->entry->objId), true);
        $state = $set ? ($monthly ? 'cb_backup_state_on' : 'cb_backup_state_set') : ($monthly ? 'cb_backup_state_none' : 'cb_backup_state_manual');
        $input = fn(string $name, string $key): string => '<label for="' . $name . '">' . $this->e($this->txt($key)) . '</label><input type="password" class="form-control" id="' . $name . '" name="' . $name . '" minlength="'
            . BackupPassword::MIN_LENGTH . '" maxlength="' . BackupPassword::MAX_LENGTH . '" autocomplete="new-password">';
        $form = '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'cbBackupPassword')) . '" class="xsa-cb-setup xsa-cb-password">'
            . $input(self::F_PASSWORD, 'cb_backup_pw') . '<p class="help-block">' . $this->e($this->txt('cb_backup_pw_info')) . '</p>' . $input(self::F_REPEAT, 'cb_backup_pw_repeat')
            . '<button type="submit" class="btn btn-' . ($set ? 'default' : 'primary') . '" name="cmd[cbBackupPassword]">' . $this->e($this->txt('cb_backup_pw_save')) . '</button></form>';
        $html = '<p>' . $this->e($this->txt($state)) . '</p>';
        if ($set) {
            $html .= '<details class="xsa-cb-change"><summary>' . $this->e($this->txt('cb_backup_pw_change')) . '</summary><p class="help-block">' . $this->e($this->txt('cb_backup_pw_change_info')) . '</p>' . $form . '</details>';
        } else {
            $html .= $form;
        }
        if ($set || $monthly && !$this->passwords->hasDeclined($this->userId)) {
            $html .= '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'cbBackupOff')) . '"><button type="submit" class="btn btn-link" name="cmd[cbBackupOff]">'
                . $this->e($this->txt($set ? 'cb_backup_pw_delete' : 'cb_backup_decline')) . '</button></form>';
        }
        return $html;
    }

    private function download(string $command): never
    {
        $db = $this->dic->database();
        $now = time();
        if ((new BookRepository($db))->lastChange($this->entry->id) === 0) {
            $this->back('info', $this->txt('cb_backup_empty'));
        }
        if ($command === 'cbBackupZip') {
            $password = $this->passwords->get($this->userId);
            if ($password === null) {
                $this->back('failure', $this->txt('cb_backup_state_manual'));
            }
            $backup = new ClassBookBackup($this->plugin, $db, $this->passwords);
            $this->deliver($backup->zip([$this->entry], $password, $now), $backup->zipName($now), 'application/zip', $now);
        }
        $book = new BookContents($db, $this->plugin, $this->entry);
        $name = ClassBookBackup::fileName($book, $now);
        if ($command === 'cbBackupPdf') {
            $this->deliver(BookPdf::bytes($book), $name . '.pdf', 'application/pdf', $now);
        }
        if ($command === 'cbBackupOwn') {
            try {
                $bytes = $this->ownFormat()->bytes($book);
            } catch (\Throwable $e) {
                \ilLoggerFactory::getRootLogger()->error('xsa_cb own format: ' . $e->getMessage());
                $bytes = null;
            }
            if ($bytes === null) {
                $this->back('failure', $this->txt('cb_format_failed'));
            }
            $this->deliver($bytes, ClassBookBackup::ownFileName((string) ($this->ownFormat()->get()['title'] ?? ''), $book, $now), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $now);
        }
        $this->deliver(BookXlsx::bytes($book), $name . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $now);
    }

    private function ownFormat(): OwnFormat
    {
        return new OwnFormat($this->dic->database(), $this->dic->resourceStorage());
    }

    private function deliver(string $bytes, string $name, string $type, int $now): never
    {
        (new BackupLog($this->dic->database()))->note($this->entry->id, $this->userId, 'saved', $now);
        $http = $this->dic->http();
        $http->saveResponse($http->response()
            ->withHeader('Content-Type', $type)
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody(Streams::ofString($bytes)));
        $http->sendResponse();
        $http->close();
        exit;
    }

    private function mail(): never
    {
        if (Demo::isDemo($this->entry->objId)) {
            $this->back('info', $this->txt('demo_mail_skipped'));
        }
        $sent = (new ClassBookBackup($this->plugin, $this->dic->database(), $this->passwords))->send($this->userId, [$this->entry], time());
        $this->back($sent ? 'success' : 'failure', $this->txt($sent ? 'cb_backup_mailed' : 'cb_backup_not_mailed'));
    }

    private function savePassword(): never
    {
        $body = $this->dic->http()->request()->getParsedBody();
        $value = static fn(string $name): string => is_array($body) && is_string($body[$name] ?? null) ? $body[$name] : '';
        $problem = BackupPassword::problem($value(self::F_PASSWORD), $value(self::F_REPEAT));
        if ($problem !== '') {
            $this->back('failure', $this->txt($problem));
        }
        $this->passwords->set($this->userId, $value(self::F_PASSWORD));
        $this->back('success', $this->txt('cb_backup_pw_saved'));
    }

    private function off(): never
    {
        $this->passwords->decline($this->userId);
        $this->back('success', $this->txt('cb_backup_off_done'));
    }
}
