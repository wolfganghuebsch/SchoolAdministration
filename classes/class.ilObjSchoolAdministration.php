<?php

declare(strict_types=1);

use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\EntryService;

/**
 * Data object of a School Administration hub in the repository. The hub
 * itself only has title, description and online; the content are its
 * module entries (table xsa_entry).
 */
class ilObjSchoolAdministration extends ilObjectPlugin
{
    private bool $online = false;

    public function __construct(int $a_ref_id = 0)
    {
        parent::__construct($a_ref_id);
    }

    protected function initType(): void
    {
        $this->setType(ilSchoolAdministrationPlugin::ID);
    }

    protected function doCreate(bool $clone_mode = false): void
    {
        $this->db->insert('xsa_data', [
            'id' => ['integer', $this->getId()],
            'is_online' => ['integer', (int) $this->online],
        ]);
    }

    protected function doRead(): void
    {
        $set = $this->db->queryF('SELECT is_online FROM xsa_data WHERE id = %s', ['integer'], [$this->getId()]);
        if ($row = $this->db->fetchAssoc($set)) {
            $this->online = (bool) $row['is_online'];
        }
    }

    protected function doUpdate(): void
    {
        $this->db->update(
            'xsa_data',
            ['is_online' => ['integer', (int) $this->online]],
            ['id' => ['integer', $this->getId()]]
        );
    }

    /** Deleting the hub deletes all its entries with their data (usually already done when it went to the trash). */
    protected function doDelete(): void
    {
        global $DIC;
        (new \SchoolAdministration\Hub\TrashPurge($DIC, $this->getPlugin()))->purge($this->getId(), [$this->getRefId()]);
        $this->db->manipulateF('DELETE FROM xsa_data WHERE id = %s', ['integer'], [$this->getId()]);
    }

    /** Copying the hub copies all its entries (settings, teams, templates, class groups; no data sources). */
    protected function doCloneObject(ilObject2 $new_obj, int $a_target_id, ?int $a_copy_id = null): void
    {
        /** @var ilObjSchoolAdministration $new_obj */
        $new_obj->setOnline(false);
        $new_obj->update();
        $this->entryService()->copyAll($this->getId(), $new_obj->getId());
    }

    public function isOnline(): bool
    {
        return $this->online;
    }

    public function setOnline(bool $online): void
    {
        $this->online = $online;
    }

    private function entryService(): EntryService
    {
        return new EntryService($this->getPlugin(), new EntryRepository($this->db));
    }
}
