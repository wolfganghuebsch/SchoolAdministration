<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub\Gui;

use SchoolAdministration\Hub\GroupTab;

/**
 * The tabs of an ILIAS group or course on the pages of its object. ILIAS
 * builds them only inside the group (ilObjGroupGUI::getTabs() and
 * ilObjCourseGUI::getTabs() are protected and need the path of the
 * repository), so they are built here again: same order, same names, same
 * permission checks, ILIAS 10. The links lead into the group. After an update of ILIAS to
 * a new main version compare them with these two methods.
 */
final class GroupTabs
{
    private readonly bool $course;
    /** @var list<class-string> */
    private readonly array $path;

    public function __construct(private readonly \ILIAS\DI\Container $dic, private readonly int $refId)
    {
        $this->course = \ilObject::_lookupType($refId, true) === 'crs';
        $this->path = [\ilRepositoryGUI::class, $this->course ? \ilObjCourseGUI::class : \ilObjGroupGUI::class];
    }

    /** @param string $own link of the tab "Schulias" */
    public function add(string $own): void
    {
        /** @var \ilObjGroup|\ilObjCourse $object */
        $object = \ilObjectFactory::getInstanceByRefId($this->refId);
        $this->dic->language()->loadLanguageModule($this->course ? 'crs' : 'grp');
        $this->dic->language()->loadLanguageModule('cont');
        $ctrl = $this->dic->ctrl();
        foreach ($this->path as $class) {
            $ctrl->setParameterByClass($class, 'ref_id', $this->refId);
        }
        $this->content($object, $own);
        $this->middle($object);
        $this->end($object);
        foreach ($this->path as $class) {
            $ctrl->clearParameterByClass($class, 'ref_id');
        }
    }

    private function content(\ilContainer $object, string $own): void
    {
        $timeline = $object->isNewsTimelineEffective();
        $landing = $timeline && $object->isNewsTimelineLandingPageEffective();
        if ($landing) {
            $this->tab('news_timeline', 'cont_news_timeline_tab', [\ilNewsTimelineGUI::class], 'show');
        }
        $this->tab('view_content', 'content', [], 'view');
        // where the plugin SchoolAdministrationTab puts it: right after "Content"
        $this->dic->tabs()->addTab(GroupTab::ID, GroupTab::label(), $own);
        if ($timeline && !$landing) {
            $this->tab('news_timeline', 'cont_news_timeline_tab', [\ilNewsTimelineGUI::class], 'show');
        }
    }

    private function middle(\ilContainer $object): void
    {
        $write = $this->may('write');
        $participant = $this->isParticipant();
        if ($this->course) {
            if ($object->getViewMode() === \ilCourseConstants::IL_CRS_VIEW_TIMING && ($write || $object->getMemberObject()->isParticipant())) {
                $this->tab('timings_timings', 'timings_timings', [\ilCourseContentGUI::class], $write ? 'manageTimings' : 'managePersonalTimings');
            }
            if ($write && ($object->getViewMode() === \ilCourseConstants::IL_CRS_VIEW_OBJECTIVE || \ilCourseObjective::_getCountObjectives($object->getId()))) {
                $this->tab('crs_objectives', 'crs_objectives', [\ilLOEditorGUI::class], '');
            }
        }
        $this->tab('info_short', 'info_short', [\ilInfoScreenGUI::class], 'showSummary');
        if ($write) {
            $this->tab('settings', 'settings', [], 'edit');
        }
        $this->members($object, $participant);
        if ($write && \ilBadgeHandler::getInstance()->isObjectActive($object->getId())) {
            $this->tab('obj_tool_setting_badges', 'obj_tool_setting_badges', [\ilBadgeManagementGUI::class], '');
        }
        if ($this->course ? \ilContSkillPresentationGUI::isAccessible($this->refId) : $this->setting($object, \ilObjectServiceSettingsGUI::SKILLS)) {
            $this->tab('obj_tool_setting_skills', 'obj_tool_setting_skills', [\ilContainerSkillGUI::class, \ilContSkillPresentationGUI::class], '');
        }
        if ($this->course && $write && $this->setting($object, \ilObjectServiceSettingsGUI::BOOKING)) {
            $this->tab('obj_tool_setting_booking', 'obj_tool_setting_booking', [\ilBookingGatewayGUI::class], '');
        }
        if (\ilLearningProgressAccess::checkAccess($this->refId, $participant)) {
            $this->tab('learning_progress', 'learning_progress', [\ilLearningProgressGUI::class], '');
        }
    }

    /** As in ilMembershipGUI::addMemberTab(). */
    private function members(\ilContainer $object, bool $participant): void
    {
        $gui = $this->course ? \ilCourseMembershipGUI::class : \ilGroupMembershipGUI::class;
        if ($this->dic->access()->checkRbacOrPositionPermissionAccess('manage_members', 'manage_members', $this->refId)) {
            $this->tab('members', 'members', [$gui], '');
        } elseif ($participant && $object->getShowMembers()) {
            $this->tab('members', 'members', [$gui, \ilUsersGalleryGUI::class], 'view');
        } elseif ($participant && $object->getMailToMembersType() === 1
            && $this->dic->rbac()->system()->checkAccess('internal_mail', (new \ilMail((int) $this->dic->user()->getId()))->getMailObjectReferenceId())) {
            $this->tab('members', 'members', [$gui], 'mailMembersBtn');
        }
    }

    private function end(\ilContainer $object): void
    {
        if ($this->may('write')) {
            $this->tab('meta_data', 'meta_data', [\ilObjectMetaDataGUI::class, \ilMDEditorGUI::class], 'listSection');
            $this->tab('export', 'export', [\ilExportGUI::class], '');
        }
        if ($this->may('edit_permission')) {
            $this->tab('perm_settings', 'perm_settings', [\ilPermissionGUI::class], 'perm');
        }
        $userId = (int) $this->dic->user()->getId();
        $people = $this->course ? $object->getMemberObject() : $object->members_obj;
        $registration = $this->course ? \ilCourseRegistrationGUI::class : \ilGroupRegistrationGUI::class;
        if ($this->may('join') && !($this->course ? $people->isAssigned() : $people->isAssigned($userId))) {
            $waiting = $this->course
                ? \ilCourseWaitingList::_isOnList($userId, $object->getId())
                : \ilGroupWaitingList::_isOnList($userId, $object->getId());
            $this->tab($waiting ? 'leave' : 'join', $waiting ? 'membership_leave' : 'join', [$registration], 'show');
        }
        if ($this->may('leave') && ($this->course ? $people->isMember() : $people->isMember($userId))) {
            $this->tab('unsubscribe', $this->course ? 'crs_unsubscribe' : 'grp_btn_unsubscribe', [], $this->course ? 'unsubscribe' : 'leave');
        }
    }

    /** @param list<class-string> $classes below the GUI of the group */
    private function tab(string $id, string $langKey, array $classes, string $cmd): void
    {
        $this->dic->tabs()->addTab(
            $id,
            $this->dic->language()->txt($langKey),
            $this->dic->ctrl()->getLinkTargetByClass([...$this->path, ...$classes], $cmd)
        );
    }

    private function isParticipant(): bool
    {
        $userId = (int) $this->dic->user()->getId();
        return $this->course
            ? \ilCourseParticipants::_isParticipant($this->refId, $userId)
            : \ilGroupParticipants::_isParticipant($this->refId, $userId);
    }

    private function setting(\ilContainer $object, string $key): bool
    {
        return (bool) \ilContainer::_lookupContainerSetting($object->getId(), $key, '0');
    }

    private function may(string $permission): bool
    {
        return $this->dic->access()->checkAccess($permission, '', $this->refId);
    }
}
