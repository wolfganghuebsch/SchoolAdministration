<?php

declare(strict_types=1);

use ILIAS\FileUpload\Handler\AbstractCtrlAwareIRSSUploadHandler;
use ILIAS\FileUpload\Handler\BasicHandlerResult;
use ILIAS\FileUpload\Handler\HandlerResult;
use ILIAS\ResourceStorage\Stakeholder\ResourceStakeholder;
use SchoolAdministration\Config\ConfigStakeholder;

/**
 * Upload handler for the file inputs of the plugin configuration
 * (logo, letter template). Files go to the ILIAS resource storage.
 *
 * @ilCtrl_isCalledBy ilSchoolAdministrationUploadHandlerGUI: ilSchoolAdministrationConfigGUI
 */
class ilSchoolAdministrationUploadHandlerGUI extends AbstractCtrlAwareIRSSUploadHandler
{
    protected function getStakeholder(): ResourceStakeholder
    {
        return new ConfigStakeholder();
    }

    protected function getClassPath(): array
    {
        return [
            ilAdministrationGUI::class,
            ilObjComponentSettingsGUI::class,
            ilSchoolAdministrationConfigGUI::class,
            self::class,
        ];
    }

    protected function getUploadResult(): HandlerResult
    {
        if (!ilSchoolAdministrationConfigGUI::mayWrite()) {
            return new BasicHandlerResult(
                $this->getFileIdentifierParameterName(),
                HandlerResult::STATUS_FAILED,
                '',
                $this->language->txt('permission_denied')
            );
        }
        return parent::getUploadResult();
    }

    protected function getRemoveResult(string $identifier): HandlerResult
    {
        // Files are only removed when the form is saved, so that a click on
        // "remove" without saving does not lose the current file.
        return new BasicHandlerResult(
            $this->getFileIdentifierParameterName(),
            HandlerResult::STATUS_OK,
            $identifier,
            'removal deferred until save'
        );
    }
}
