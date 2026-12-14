<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/**
 * Columns "Team" and "Room" in the core list of the booking pool, the way
 * core does it: a local Advanced Metadata record of the pool (like
 * "Custom metadata" in the pool settings, ilAdvancedMDSettingsGUI) with two
 * text fields for the booking objects (sub type "bobj"). The record and
 * its fields are found by their import id, the plugin stores nothing.
 * Each user shows the columns in the pool list via "Columns".
 */
final class PoolColumns
{
    public const TEAM = 'team';
    public const ROOM = 'room';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public static function importId(int $poolObjId, string $field = ''): string
    {
        return 'xsa_tcd_pool_' . $poolObjId . ($field !== '' ? '_' . $field : '');
    }

    /** The pool has the columns (record exists and custom metadata is on). */
    public function exists(int $poolObjId): bool
    {
        return \ilAdvancedMDRecord::_lookupRecordIdByImportId(self::importId($poolObjId)) > 0
            && (bool) \ilContainer::_lookupContainerSetting($poolObjId, \ilObjectServiceSettingsGUI::CUSTOM_METADATA, '');
    }

    /**
     * Creates record and fields if missing.
     *
     * @return array{record: int, team: int, room: int}
     */
    public function ensure(int $poolObjId): array
    {
        global $DIC;
        \ilContainer::_writeContainerSetting($poolObjId, \ilObjectServiceSettingsGUI::CUSTOM_METADATA, '1');

        $recordId = \ilAdvancedMDRecord::_lookupRecordIdByImportId(self::importId($poolObjId));
        if ($recordId <= 0) {
            $title = $this->plugin->txt('bks_columns_record');
            $description = $this->plugin->txt('bks_columns_record_info');
            $record = new \ilAdvancedMDRecord();
            $record->setImportId(self::importId($poolObjId));
            $record->setTitle($title);
            $record->setDescription($description);
            $record->setActive(true);
            $record->setParentObject($poolObjId);
            $record->setAssignedObjectTypes([['obj_type' => 'book', 'sub_type' => 'bobj', 'optional' => false]]);
            $record->setDefaultLanguage($DIC->language()->getDefaultLanguage());
            $record->save();
            $translations = \ilAdvancedMDRecordTranslations::getInstanceByRecordId($record->getRecordId());
            $translations->addTranslationEntry($record->getDefaultLanguage(), true);
            $translations->updateTranslations($record->getDefaultLanguage(), $title, $description);
            $recordId = $record->getRecordId();
        }

        $ids = ['record' => $recordId];
        foreach ([self::TEAM => 'bks_columns_team', self::ROOM => 'bks_columns_room'] as $field => $key) {
            $definition = \ilAdvancedMDFieldDefinition::getInstanceByImportId(self::importId($poolObjId, $field));
            if ($definition === null) {
                $definition = \ilAdvancedMDFieldDefinition::getInstance(null, \ilAdvancedMDFieldDefinition::TYPE_TEXT);
                $definition->setRecordId($recordId);
                $definition->setImportId(self::importId($poolObjId, $field));
                $definition->setTitle($this->plugin->txt($key));
                $definition->setDescription($this->plugin->txt($key . '_info'));
                $definition->setSearchable(true);
                $definition->save(false, true);
            }
            $ids[$field] = (int) $definition->getFieldId();
        }
        return $ids;
    }

    /**
     * Writes team and room of one booking object (core ilAdvancedMDValues).
     *
     * @param array{record: int, team: int, room: int} $ids
     */
    public function write(int $poolObjId, int $objectId, array $ids, string $team, string $room): void
    {
        $values = new \ilAdvancedMDValues($ids['record'], $poolObjId, 'bobj', $objectId);
        $values->read();
        $group = $values->getADTGroup();
        foreach ([self::TEAM => $team, self::ROOM => $room] as $field => $text) {
            $element = $group->getElement((string) $ids[$field]);
            if ($element instanceof \ilADTText) {
                $element->setText(trim($text) !== '' ? trim($text) : null);
            }
        }
        $values->write();
    }
}
