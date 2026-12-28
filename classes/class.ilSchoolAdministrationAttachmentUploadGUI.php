<?php

declare(strict_types=1);

use ILIAS\FileUpload\Handler\AbstractCtrlAwareIRSSUploadHandler;
use ILIAS\FileUpload\Handler\BasicFileInfoResult;
use ILIAS\FileUpload\Handler\BasicHandlerResult;
use ILIAS\FileUpload\Handler\FileInfoResult;
use ILIAS\FileUpload\Handler\HandlerResult;
use ILIAS\ResourceStorage\Stakeholder\ResourceStakeholder;
use SchoolAdministration\Modules\Absent\Procedure\AttachmentRepository;
use SchoolAdministration\Modules\Absent\Procedure\AttachmentStakeholder;

/**
 * Upload handler of the "Anlagen" field in the forms of an Absentismus
 * procedure. Reached only through ilSchoolAdministrationEntryGUI, i.e.
 * after its checks ("write" and the class access list). An upload is
 * "pending" (no entry yet) until the form is saved; only the uploading
 * user can see or remove a pending file, old pending files are removed.
 *
 * @ilCtrl_isCalledBy ilSchoolAdministrationAttachmentUploadGUI: ilSchoolAdministrationEntryGUI
 */
class ilSchoolAdministrationAttachmentUploadGUI extends AbstractCtrlAwareIRSSUploadHandler
{
    private AttachmentRepository $attachments;
    private int $userId;

    public function __construct()
    {
        global $DIC;
        $this->attachments = new AttachmentRepository($DIC->database(), $DIC->resourceStorage());
        $this->userId = $DIC->user()->getId();
        parent::__construct();
    }

    protected function getStakeholder(): ResourceStakeholder
    {
        return new AttachmentStakeholder();
    }

    protected function getClassPath(): array
    {
        return [
            ilObjPluginDispatchGUI::class,
            ilObjSchoolAdministrationGUI::class,
            ilSchoolAdministrationEntryGUI::class,
            self::class,
        ];
    }

    protected function getUploadResult(): HandlerResult
    {
        $result = parent::getUploadResult();
        $rid = $result->getFileIdentifier();
        if ($result->getStatus() !== HandlerResult::STATUS_OK || $rid === '') {
            return $result;
        }
        $id = $this->irss->manage()->find($rid);
        $info = $id !== null ? $this->irss->manage()->getCurrentRevision($id)->getInformation() : null;
        $title = $info?->getTitle() ?? '';
        $size = $info?->getSize() ?? 0;
        if ($id === null || !AttachmentRepository::allowed($title, $size)) {
            if ($id !== null) {
                $this->irss->manage()->remove($id, $this->stakeholder);
            }
            return new BasicHandlerResult(
                $this->getFileIdentifierParameterName(),
                HandlerResult::STATUS_FAILED,
                '',
                $this->language->txt('msg_info_blacklisted')
            );
        }
        $this->attachments->addPending($rid, $title, $size, $this->userId);
        return $result;
    }

    protected function getRemoveResult(string $identifier): HandlerResult
    {
        // only a pending upload of this user; saved attachments are deleted on their entry's page
        $pending = $this->attachments->pending($identifier, $this->userId);
        if ($pending !== null) {
            $this->attachments->delete($pending);
        }
        return new BasicHandlerResult($this->getFileIdentifierParameterName(), HandlerResult::STATUS_OK, $identifier, 'ok');
    }

    public function getInfoResult(string $identifier): ?FileInfoResult
    {
        $pending = $this->attachments->pending($identifier, $this->userId);
        return $pending === null
            ? new BasicFileInfoResult($this->getFileIdentifierParameterName(), $identifier, 'unknown', 0, 'unknown')
            : new BasicFileInfoResult($this->getFileIdentifierParameterName(), $identifier, $pending['title'], $pending['size'], 'application/octet-stream');
    }
}
