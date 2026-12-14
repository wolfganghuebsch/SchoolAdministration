<#1>
<?php
if (!$ilDB->tableExists('xsa_data')) {
    $ilDB->createTable('xsa_data', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'is_online' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
        'module' => ['type' => 'text', 'length' => 64, 'notnull' => true, 'default' => 'trainerday'],
    ]);
    $ilDB->addPrimaryKey('xsa_data', ['id']);
}
?>
<#2>
<?php
// Trainer consultation day: uploaded data sources
if (!$ilDB->tableExists('xsa_tcd_source')) {
    $ilDB->createTable('xsa_tcd_source', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => true],
        'file_rid' => ['type' => 'text', 'length' => 64, 'notnull' => false],
        'teacher_usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => false],
        'header_json' => ['type' => 'clob', 'notnull' => false],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_source', ['id']);
    $ilDB->addIndex('xsa_tcd_source', ['obj_id'], 'i1');
    $ilDB->createSequence('xsa_tcd_source');
}
?>
<#3>
<?php
// Mapping source column -> standard field
if (!$ilDB->tableExists('xsa_tcd_mapping')) {
    $ilDB->createTable('xsa_tcd_mapping', [
        'source_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'column_index' => ['type' => 'integer', 'length' => 2, 'notnull' => true],
        'column_name' => ['type' => 'text', 'length' => 255, 'notnull' => true],
        'field' => ['type' => 'text', 'length' => 64, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_mapping', ['source_id', 'column_index']);
}
?>
<#4>
<?php
// Imported rows (deleted after the retention period)
if (!$ilDB->tableExists('xsa_tcd_row')) {
    $ilDB->createTable('xsa_tcd_row', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'source_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'row_no' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'data_json' => ['type' => 'clob', 'notnull' => false],
        'recipient_key' => ['type' => 'text', 'length' => 255, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_row', ['id']);
    $ilDB->addIndex('xsa_tcd_row', ['source_id'], 'i1');
    $ilDB->addIndex('xsa_tcd_row', ['recipient_key'], 'i2');
    $ilDB->createSequence('xsa_tcd_row');
}
?>
<#5>
<?php
// Plugin configuration: entity => ILIAS global roles
if (!$ilDB->tableExists('xsa_entity_role')) {
    $ilDB->createTable('xsa_entity_role', [
        'entity' => ['type' => 'text', 'length' => 32, 'notnull' => true],
        'role_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
    ]);
    $ilDB->addPrimaryKey('xsa_entity_role', ['entity', 'role_id']);
}
?>
<#6>
<?php
// Plugin configuration: areas (start page and further containers) per entity
if (!$ilDB->tableExists('xsa_entity_area')) {
    $ilDB->createTable('xsa_entity_area', [
        'entity' => ['type' => 'text', 'length' => 32, 'notnull' => true],
        'ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'is_start' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_entity_area', ['entity', 'ref_id']);
}
?>
<#7>
<?php
// Date of the consultation day, used for the automatic deletion of data sources
if (!$ilDB->tableColumnExists('xsa_data', 'event_date')) {
    $ilDB->addTableColumn('xsa_data', 'event_date', ['type' => 'date', 'notnull' => false]);
}
?>
<#8>
<?php
// Own letter template of each object (resource storage id)
if (!$ilDB->tableColumnExists('xsa_data', 'template_rid')) {
    $ilDB->addTableColumn('xsa_data', 'template_rid', ['type' => 'text', 'length' => 64, 'notnull' => false]);
}
?>
<#9>
<?php
// Letter templates uploaded in the plugin administration (any number)
if (!$ilDB->tableExists('xsa_letter_template')) {
    $ilDB->createTable('xsa_letter_template', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => true],
        'rid' => ['type' => 'text', 'length' => 64, 'notnull' => true],
        'file_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'owner' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_letter_template', ['id']);
    $ilDB->createSequence('xsa_letter_template');
}
?>
<#10>
<?php
// Settings of each trainer consultation day (one row per object)
if (!$ilDB->tableExists('xsa_tcd_settings')) {
    $ilDB->createTable('xsa_tcd_settings', [
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'start_time' => ['type' => 'text', 'length' => 5, 'notnull' => false],
        'end_time' => ['type' => 'text', 'length' => 5, 'notnull' => false],
        'slot_minutes' => ['type' => 'integer', 'length' => 2, 'notnull' => false],
        'reply_to' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'sender_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'reminder_days' => ['type' => 'integer', 'length' => 2, 'notnull' => false],
        'inv_subject' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'inv_body' => ['type' => 'clob', 'notnull' => false],
        'rem_subject' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'rem_body' => ['type' => 'clob', 'notnull' => false],
        'template_id' => ['type' => 'integer', 'length' => 4, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_settings', ['obj_id']);
}
?>
<#11>
<?php
// Teams of each trainer consultation day: name, teachers, room
if (!$ilDB->tableExists('xsa_tcd_team')) {
    $ilDB->createTable('xsa_tcd_team', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'name' => ['type' => 'text', 'length' => 255, 'notnull' => true],
        'teachers' => ['type' => 'text', 'length' => 1000, 'notnull' => false],
        'room' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'sorting' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_team', ['id']);
    $ilDB->addIndex('xsa_tcd_team', ['obj_id'], 'i1');
    $ilDB->createSequence('xsa_tcd_team');
}
?>
<#12>
<?php
// Move the former admin settings (mail, consultation day defaults, letter
// template) into the objects, then delete the old keys. Runs once.
$old = [];
$set = $ilDB->queryF('SELECT keyword, value FROM settings WHERE module = %s', ['text'], ['xsa_config']);
while ($row = $ilDB->fetchAssoc($set)) {
    $old[$row['keyword']] = $row['value'];
}

// former default letter template => first entry of the template list
$templateId = null;
$rid = (string) ($old['letter_template'] ?? '');
if ($rid !== '') {
    $set = $ilDB->queryF(
        'SELECT title FROM il_resource_revision WHERE rid = %s ORDER BY version_number DESC',
        ['text'],
        [$rid]
    );
    $rev = $ilDB->fetchAssoc($set);
    if ($rev) {
        $fileName = (string) $rev['title'];
        $templateId = $ilDB->nextId('xsa_letter_template');
        $ilDB->insert('xsa_letter_template', [
            'id' => ['integer', $templateId],
            'title' => ['text', pathinfo($fileName, PATHINFO_FILENAME)],
            'rid' => ['text', $rid],
            'file_name' => ['text', $fileName],
            'created' => ['integer', time()],
            'owner' => ['integer', 0],
        ]);
    }
}

$teams = json_decode((string) ($old['tcd_teams'] ?? '[]'), true);
$teams = is_array($teams) ? $teams : [];
$text = static fn(string $key) => array_key_exists($key, $old) && $old[$key] !== '' ? (string) $old[$key] : null;
$int = static fn(string $key) => array_key_exists($key, $old) && $old[$key] !== '' ? (int) $old[$key] : null;

$set = $ilDB->query('SELECT id, template_rid FROM xsa_data');
while ($obj = $ilDB->fetchAssoc($set)) {
    $objId = (int) $obj['id'];
    $exists = $ilDB->fetchAssoc($ilDB->queryF('SELECT obj_id FROM xsa_tcd_settings WHERE obj_id = %s', ['integer'], [$objId]));
    if (!$exists) {
        $ilDB->insert('xsa_tcd_settings', [
            'obj_id' => ['integer', $objId],
            'start_time' => ['text', $text('tcd_start')],
            'end_time' => ['text', $text('tcd_end')],
            'slot_minutes' => ['integer', $int('tcd_slot_minutes')],
            'reply_to' => ['text', $text('mail_reply_to')],
            'sender_name' => ['text', $text('mail_sender_name')],
            'reminder_days' => ['integer', $int('mail_reminder_days')],
            'inv_subject' => ['text', $text('mail_invitation_subject')],
            'inv_body' => ['clob', $text('mail_invitation_body')],
            'rem_subject' => ['text', $text('mail_reminder_subject')],
            'rem_body' => ['clob', $text('mail_reminder_body')],
            // Objects without an own copy get one from this template on first use;
            // for objects with a copy the origin is unknown.
            'template_id' => ['integer', (string) ($obj['template_rid'] ?? '') === '' ? $templateId : null],
        ]);
    }
    $hasTeams = $ilDB->fetchAssoc($ilDB->queryF('SELECT id FROM xsa_tcd_team WHERE obj_id = %s', ['integer'], [$objId]));
    if (!$hasTeams) {
        $sorting = 0;
        foreach ($teams as $team) {
            if (!is_array($team) || trim((string) ($team['team'] ?? '')) === '') {
                continue;
            }
            $sorting += 10;
            $ilDB->insert('xsa_tcd_team', [
                'id' => ['integer', $ilDB->nextId('xsa_tcd_team')],
                'obj_id' => ['integer', $objId],
                'name' => ['text', (string) $team['team']],
                'teachers' => ['text', ''],
                'room' => ['text', (string) ($team['room'] ?? '')],
                'sorting' => ['integer', $sorting],
            ]);
        }
    }
}

// School data, mail, consultation day defaults and the old template key are
// no longer used by the plugin administration.
$obsolete = ['letter_template'];
foreach (array_keys($old) as $keyword) {
    if (preg_match('/^(mail|tcd|school)_/', $keyword)) {
        $obsolete[] = $keyword;
    }
}
$ilDB->manipulate(
    'DELETE FROM settings WHERE module = ' . $ilDB->quote('xsa_config', 'text')
    . ' AND ' . $ilDB->in('keyword', $obsolete, false, 'text')
);
?>
<#13>
<?php
// Plugin configuration: home area (one category) per entity
if (!$ilDB->tableExists('xsa_entity_home')) {
    $ilDB->createTable('xsa_entity_home', [
        'entity' => ['type' => 'text', 'length' => 32, 'notnull' => true],
        'ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
    ]);
    $ilDB->addPrimaryKey('xsa_entity_home', ['entity']);
}
?>
<#14>
<?php
// Native ILIAS group a module created in the home area of an entity
if (!$ilDB->tableExists('xsa_module_group')) {
    $ilDB->createTable('xsa_module_group', [
        'module' => ['type' => 'text', 'length' => 32, 'notnull' => true],
        'entity' => ['type' => 'text', 'length' => 32, 'notnull' => true],
        'ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
    ]);
    $ilDB->addPrimaryKey('xsa_module_group', ['module', 'entity']);
}
?>
<#15>
<?php
// Hub architecture: module entries (instances) inside a School Administration object
if (!$ilDB->tableExists('xsa_entry')) {
    $ilDB->createTable('xsa_entry', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'module' => ['type' => 'text', 'length' => 32, 'notnull' => true],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => true],
        'description' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
        'sort' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'event_date' => ['type' => 'date', 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_entry', ['id']);
    $ilDB->addIndex('xsa_entry', ['obj_id'], 'i1');
    $ilDB->createSequence('xsa_entry');
}
?>
<#16>
<?php
// Data sources and teams belong to an entry now (obj_id stays for old rows only)
foreach (['xsa_tcd_source', 'xsa_tcd_team'] as $table) {
    if (!$ilDB->tableColumnExists($table, 'entry_id')) {
        $ilDB->addTableColumn($table, 'entry_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
        $ilDB->addIndex($table, ['entry_id'], 'i2');
    }
    $ilDB->modifyTableColumn($table, 'obj_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
?>
<#17>
<?php
// Settings of one consultation day entry, including its letter template copy
if (!$ilDB->tableExists('xsa_tcd_day')) {
    $ilDB->createTable('xsa_tcd_day', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'start_time' => ['type' => 'text', 'length' => 5, 'notnull' => false],
        'end_time' => ['type' => 'text', 'length' => 5, 'notnull' => false],
        'slot_minutes' => ['type' => 'integer', 'length' => 2, 'notnull' => false],
        'reply_to' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'sender_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'reminder_days' => ['type' => 'integer', 'length' => 2, 'notnull' => false],
        'inv_subject' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'inv_body' => ['type' => 'clob', 'notnull' => false],
        'rem_subject' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'rem_body' => ['type' => 'clob', 'notnull' => false],
        'template_id' => ['type' => 'integer', 'length' => 4, 'notnull' => false],
        'template_rid' => ['type' => 'text', 'length' => 64, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_day', ['entry_id']);
}
?>
<#18>
<?php
// Native ILIAS groups used as class groups of an entry (references only)
if (!$ilDB->tableExists('xsa_class_group')) {
    $ilDB->createTable('xsa_class_group', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'class_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_class_group', ['entry_id', 'ref_id']);
}
?>
<#19>
<?php
// Migration: every existing object becomes a hub with ONE entry holding its data
$set = $ilDB->query(
    'SELECT d.id, d.module, d.event_date, d.template_rid, o.title, o.description '
    . 'FROM xsa_data d JOIN object_data o ON o.obj_id = d.id'
);
while ($obj = $ilDB->fetchAssoc($set)) {
    $objId = (int) $obj['id'];
    $has = $ilDB->fetchAssoc($ilDB->queryF('SELECT id FROM xsa_entry WHERE obj_id = %s', ['integer'], [$objId]));
    if ($has) {
        continue;
    }
    $entryId = $ilDB->nextId('xsa_entry');
    $ilDB->insert('xsa_entry', [
        'id' => ['integer', $entryId],
        'obj_id' => ['integer', $objId],
        'module' => ['text', (string) ($obj['module'] ?: 'trainerday')],
        'title' => ['text', (string) $obj['title']],
        'description' => ['text', (string) ($obj['description'] ?? '')],
        'sort' => ['integer', 10],
        'created' => ['integer', time()],
        'event_date' => ['date', $obj['event_date'] ? substr((string) $obj['event_date'], 0, 10) : null],
    ]);
    $ilDB->manipulate(
        'UPDATE xsa_tcd_source SET entry_id = ' . $ilDB->quote($entryId, 'integer')
        . ' WHERE obj_id = ' . $ilDB->quote($objId, 'integer')
    );
    $ilDB->manipulate(
        'UPDATE xsa_tcd_team SET entry_id = ' . $ilDB->quote($entryId, 'integer')
        . ' WHERE obj_id = ' . $ilDB->quote($objId, 'integer')
    );
    $old = $ilDB->tableExists('xsa_tcd_settings')
        ? $ilDB->fetchAssoc($ilDB->queryF('SELECT * FROM xsa_tcd_settings WHERE obj_id = %s', ['integer'], [$objId]))
        : null;
    $old = $old ?: [];
    $ilDB->insert('xsa_tcd_day', [
        'entry_id' => ['integer', $entryId],
        'start_time' => ['text', $old['start_time'] ?? null],
        'end_time' => ['text', $old['end_time'] ?? null],
        'slot_minutes' => ['integer', $old['slot_minutes'] ?? null],
        'reply_to' => ['text', $old['reply_to'] ?? null],
        'sender_name' => ['text', $old['sender_name'] ?? null],
        'reminder_days' => ['integer', $old['reminder_days'] ?? null],
        'inv_subject' => ['text', $old['inv_subject'] ?? null],
        'inv_body' => ['clob', $old['inv_body'] ?? null],
        'rem_subject' => ['text', $old['rem_subject'] ?? null],
        'rem_body' => ['clob', $old['rem_body'] ?? null],
        'template_id' => ['integer', $old['template_id'] ?? null],
        'template_rid' => ['text', (string) ($obj['template_rid'] ?? '')],
    ]);
}
?>
<#20>
<?php
// The per-object settings table was copied into xsa_tcd_day by step 19
if ($ilDB->tableExists('xsa_tcd_settings')) {
    $ilDB->dropTable('xsa_tcd_settings');
}
?>
<#21>
<?php
// Teachers of a team are real ILIAS users (only the user ids are stored)
if (!$ilDB->tableExists('xsa_tcd_team_member')) {
    $ilDB->createTable('xsa_tcd_team_member', [
        'team_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_team_member', ['team_id', 'usr_id']);
}
?>
<#22>
<?php
// The team name is optional now ("Team <n>" otherwise). Existing names,
// rooms and the old free-text teachers ("previous entry") are kept.
$ilDB->modifyTableColumn('xsa_tcd_team', 'name', ['type' => 'text', 'length' => 255, 'notnull' => false]);
?>
<#23>
<?php
// Native ILIAS booking pool of a team (reference only; slots and
// reservations are always read live from the pool)
if (!$ilDB->tableColumnExists('xsa_tcd_team', 'pool_ref_id')) {
    $ilDB->addTableColumn('xsa_tcd_team', 'pool_ref_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
?>
<#24>
<?php
// Data sources: origin (upload / ILIAS file object), reference of the
// file object (only the ref id is stored), read options and last read time
$cols = [
    'origin' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'upload'],
    'file_ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    'read_options' => ['type' => 'text', 'length' => 255, 'notnull' => false],
    'last_read' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
];
foreach ($cols as $name => $def) {
    if (!$ilDB->tableColumnExists('xsa_tcd_source', $name)) {
        $ilDB->addTableColumn('xsa_tcd_source', $name, $def);
    }
}
$ilDB->manipulate('UPDATE xsa_tcd_source SET last_read = created WHERE last_read = 0');
?>
<#25>
<?php
// Field mapping per entry (column name => field), reused for files with
// the same headers. Taken over from the first data source of each entry.
if (!$ilDB->tableExists('xsa_tcd_entry_map')) {
    $ilDB->createTable('xsa_tcd_entry_map', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'column_index' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'column_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'field' => ['type' => 'text', 'length' => 100, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_entry_map', ['entry_id', 'column_index']);
    $set = $ilDB->query('SELECT entry_id, MIN(id) sid FROM xsa_tcd_source WHERE entry_id > 0 GROUP BY entry_id');
    while ($row = $ilDB->fetchAssoc($set)) {
        $maps = $ilDB->queryF(
            'SELECT column_index, column_name, field FROM xsa_tcd_mapping WHERE source_id = %s',
            ['integer'],
            [(int) $row['sid']]
        );
        while ($m = $ilDB->fetchAssoc($maps)) {
            $ilDB->insert('xsa_tcd_entry_map', [
                'entry_id' => ['integer', (int) $row['entry_id']],
                'column_index' => ['integer', (int) $m['column_index']],
                'column_name' => ['text', $m['column_name']],
                'field' => ['text', $m['field']],
            ]);
        }
    }
}
?>
<#26>
<?php
// Own letter templates of an entry; the entry chooses exactly one of the
// school templates (administration) or its own ones ("school:<id>" / "own:<id>").
if (!$ilDB->tableExists('xsa_tcd_template')) {
    $ilDB->createTable('xsa_tcd_template', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'rid' => ['type' => 'text', 'length' => 64, 'notnull' => false],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_template', ['id']);
    $ilDB->addIndex('xsa_tcd_template', ['entry_id'], 'i1');
    $ilDB->createSequence('xsa_tcd_template');
}
if (!$ilDB->tableColumnExists('xsa_tcd_day', 'template_sel')) {
    $ilDB->addTableColumn('xsa_tcd_day', 'template_sel', ['type' => 'text', 'length' => 30, 'notnull' => false]);
    // the entry's former copy becomes an own template and stays selected
    $set = $ilDB->query('SELECT entry_id, template_id, template_rid FROM xsa_tcd_day');
    while ($row = $ilDB->fetchAssoc($set)) {
        $sel = null;
        if ((string) $row['template_rid'] !== '') {
            $id = $ilDB->nextId('xsa_tcd_template');
            $ilDB->insert('xsa_tcd_template', [
                'id' => ['integer', $id],
                'entry_id' => ['integer', (int) $row['entry_id']],
                'title' => ['text', ''],
                'rid' => ['text', $row['template_rid']],
                'created' => ['integer', time()],
            ]);
            $sel = 'own:' . $id;
        } elseif ($row['template_id'] !== null) {
            $sel = 'school:' . (int) $row['template_id'];
        }
        $ilDB->update(
            'xsa_tcd_day',
            ['template_sel' => ['text', $sel], 'template_rid' => ['text', '']],
            ['entry_id' => ['integer', (int) $row['entry_id']]]
        );
    }
}
?>
<#27>
<?php
// "Ausbildende" (trainers) merge into "Betriebe" (companies): every company
// has one account for its trainers. Nothing is lost: roles, home area,
// start page, further areas and module groups move to the companies; where
// the companies already have their own, the trainers' ones are kept as
// further areas.
$from = 'trainers';
$to = 'companies';
$exists = static function (string $sql, array $types, array $values) use ($ilDB): bool {
    return (bool) $ilDB->fetchAssoc($ilDB->queryF($sql, $types, $values));
};

// roles
$set = $ilDB->queryF('SELECT role_id FROM xsa_entity_role WHERE entity = %s', ['text'], [$from]);
while ($row = $ilDB->fetchAssoc($set)) {
    if (!$exists('SELECT 1 FROM xsa_entity_role WHERE entity = %s AND role_id = %s', ['text', 'integer'], [$to, (int) $row['role_id']])) {
        $ilDB->insert('xsa_entity_role', ['entity' => ['text', $to], 'role_id' => ['integer', (int) $row['role_id']]]);
    }
}

// start page and further areas
$addArea = static function (int $refId, bool $isStart) use ($ilDB, $to, $exists): void {
    if ($exists('SELECT 1 FROM xsa_entity_area WHERE entity = %s AND ref_id = %s', ['text', 'integer'], [$to, $refId])) {
        if ($isStart) {
            $ilDB->update('xsa_entity_area', ['is_start' => ['integer', 1]], ['entity' => ['text', $to], 'ref_id' => ['integer', $refId]]);
        }
        return;
    }
    $ilDB->insert('xsa_entity_area', [
        'entity' => ['text', $to],
        'ref_id' => ['integer', $refId],
        'is_start' => ['integer', (int) $isStart],
    ]);
};
$hasStart = $exists('SELECT 1 FROM xsa_entity_area WHERE entity = %s AND is_start = 1', ['text'], [$to]);
$set = $ilDB->queryF('SELECT ref_id, is_start FROM xsa_entity_area WHERE entity = %s ORDER BY is_start DESC', ['text'], [$from]);
while ($row = $ilDB->fetchAssoc($set)) {
    $isStart = (int) $row['is_start'] === 1 && !$hasStart;
    $addArea((int) $row['ref_id'], $isStart);
    $hasStart = $hasStart || $isStart;
}

// home area
$set = $ilDB->queryF('SELECT ref_id FROM xsa_entity_home WHERE entity = %s', ['text'], [$from]);
if ($row = $ilDB->fetchAssoc($set)) {
    $home = (int) $row['ref_id'];
    $own = $ilDB->fetchAssoc($ilDB->queryF('SELECT ref_id FROM xsa_entity_home WHERE entity = %s', ['text'], [$to]));
    if (!$own) {
        $ilDB->insert('xsa_entity_home', ['entity' => ['text', $to], 'ref_id' => ['integer', $home]]);
    } elseif ((int) $own['ref_id'] !== $home) {
        $addArea($home, false);
    }
}

// groups of the modules (the native groups themselves stay in ILIAS)
$set = $ilDB->queryF('SELECT module, ref_id FROM xsa_module_group WHERE entity = %s', ['text'], [$from]);
while ($row = $ilDB->fetchAssoc($set)) {
    if (!$exists('SELECT 1 FROM xsa_module_group WHERE module = %s AND entity = %s', ['text', 'text'], [$row['module'], $to])) {
        $ilDB->insert('xsa_module_group', [
            'module' => ['text', $row['module']],
            'entity' => ['text', $to],
            'ref_id' => ['integer', (int) $row['ref_id']],
        ]);
    }
}

foreach (['xsa_entity_role', 'xsa_entity_area', 'xsa_entity_home', 'xsa_module_group'] as $table) {
    $ilDB->manipulateF('DELETE FROM ' . $table . ' WHERE entity = %s', ['text'], [$from]);
}

// Teachers have no areas any more: if their areas were used for the
// permission to create objects, they become chosen containers there.
$setting = static function (string $key) use ($ilDB): ?string {
    $row = $ilDB->fetchAssoc($ilDB->queryF(
        'SELECT value FROM settings WHERE module = %s AND keyword = %s',
        ['text', 'text'],
        ['xsa_config', $key]
    ));
    return $row ? (string) $row['value'] : null;
};
if ($setting('create_teacher_areas') !== '0') {
    $ids = [];
    foreach (['xsa_entity_area', 'xsa_entity_home'] as $table) {
        $set = $ilDB->queryF('SELECT ref_id FROM ' . $table . ' WHERE entity = %s', ['text'], ['teachers']);
        while ($row = $ilDB->fetchAssoc($set)) {
            $ids[] = (int) $row['ref_id'];
        }
    }
    $current = json_decode((string) $setting('create_containers'), true);
    $merged = array_values(array_unique(array_merge(is_array($current) ? array_map('intval', $current) : [], $ids)));
    $ilDB->replace(
        'settings',
        ['module' => ['text', 'xsa_config'], 'keyword' => ['text', 'create_containers']],
        ['value' => ['text', json_encode($merged)]]
    );
    $ilDB->replace(
        'settings',
        ['module' => ['text', 'xsa_config'], 'keyword' => ['text', 'create_teacher_areas']],
        ['value' => ['text', '0']]
    );
}
?>
<#28>
<?php
// Letter templates of an entry may be links to ILIAS file objects (ref id
// only, the current version is read on use).
if (!$ilDB->tableColumnExists('xsa_tcd_template', 'file_ref_id')) {
    $ilDB->addTableColumn('xsa_tcd_template', 'file_ref_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
if (!$ilDB->tableColumnExists('xsa_tcd_template', 'last_read')) {
    $ilDB->addTableColumn('xsa_tcd_template', 'last_read', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
// Online switch per entry; existing entries stay online.
if (!$ilDB->tableColumnExists('xsa_entry', 'is_online')) {
    $ilDB->addTableColumn('xsa_entry', 'is_online', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1]);
}
?>
<#29>
<?php
// Field mapping patterns: private (owner) or school-wide, at most one default.
// A pattern is identified by the hash of its normalized mapping.
if (!$ilDB->tableExists('xsa_map_pattern')) {
    $ilDB->createTable('xsa_map_pattern', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => true],
        'owner' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'school' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
        'is_default' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
        'hash' => ['type' => 'text', 'length' => 40, 'notnull' => true],
        'map_json' => ['type' => 'clob', 'notnull' => false],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_map_pattern', ['id']);
    $ilDB->addIndex('xsa_map_pattern', ['hash'], 'i1');
    $ilDB->createSequence('xsa_map_pattern');
}
?>
<#30>
<?php
// Field mapping by placeholders: placeholder of the letter template =>
// column of the data, plus the grouping column ("one letter per", key
// "@group"). Former mappings (column => built-in field) are converted:
// every field becomes the placeholder it used to fill (e.g. company =>
// [Betrieb]); the grouping column is the former trainer e-mail column,
// else the company column. Columns without a field needed no mapping
// (a placeholder with the column's name is recognised automatically).
// The former table stays as internal column roles.
if (!$ilDB->tableExists('xsa_tcd_ph_map')) {
    $ilDB->createTable('xsa_tcd_ph_map', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'ph_key' => ['type' => 'text', 'length' => 100, 'notnull' => true],
        'column_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_ph_map', ['entry_id', 'ph_key']);
}
$xsaNames = [
    'trainee_last_name' => 'Schüler-Nachname', 'trainee_first_name' => 'Schüler-Vorname', 'trainee_class' => 'Klasse',
    'trainee_login' => 'Schüler-Login', 'class_teacher' => 'Lehrkraft', 'company' => 'Betrieb',
    'trainer_salutation' => 'Anrede', 'trainer_title' => 'Titel', 'trainer_last_name' => 'Ausbilder-Nachname',
    'trainer_first_name' => 'Ausbilder-Vorname', 'trainer_email' => 'E-Mail', 'trainer_phone' => 'Telefon',
    'street' => 'Straße', 'postal_code' => 'PLZ', 'city' => 'Ort',
];
$xsaPhKey = static fn(string $name): string => mb_strtolower((string) preg_replace('/\s+/u', '', $name));
$xsaColKey = static fn(string $name): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
/** @param array<string, string> $fields column => field */
$xsaGroup = static function (array $fields): string {
    foreach (['trainer_email', 'company'] as $wanted) {
        $column = array_search($wanted, $fields, true);
        if ($column !== false) {
            return (string) $column;
        }
    }
    return '';
};

// mappings of the entries
$xsaEntries = [];
$set = $ilDB->query('SELECT entry_id, column_name, field FROM xsa_tcd_entry_map ORDER BY entry_id, column_index');
while ($row = $ilDB->fetchAssoc($set)) {
    if ((string) $row['field'] !== '') {
        $xsaEntries[(int) $row['entry_id']][(string) $row['column_name']] = (string) $row['field'];
    } else {
        $xsaEntries[(int) $row['entry_id']] ??= [];
    }
}
foreach ($xsaEntries as $entryId => $fields) {
    $done = $ilDB->fetchAssoc($ilDB->queryF('SELECT 1 FROM xsa_tcd_ph_map WHERE entry_id = %s', ['integer'], [$entryId]));
    if ($done) {
        continue;
    }
    $rows = ['@group' => $xsaGroup($fields)];
    foreach ($fields as $column => $field) {
        if (isset($xsaNames[$field])) {
            $rows[$xsaPhKey($xsaNames[$field])] = $column;
        }
    }
    foreach ($rows as $key => $column) {
        $ilDB->insert('xsa_tcd_ph_map', [
            'entry_id' => ['integer', $entryId],
            'ph_key' => ['text', $key],
            'column_name' => ['text', $column],
        ]);
    }
}

// patterns: {column: field} => {"ph:<placeholder>": column, "@group": column}
$set = $ilDB->query('SELECT id, map_json FROM xsa_map_pattern');
$xsaPatterns = [];
while ($row = $ilDB->fetchAssoc($set)) {
    $xsaPatterns[(int) $row['id']] = json_decode((string) $row['map_json'], true);
}
foreach ($xsaPatterns as $id => $map) {
    if (!is_array($map) || array_key_exists('@group', $map)) {
        continue;
    }
    $fields = array_filter(array_map('strval', $map), 'strlen');
    $new = ['@group' => $xsaColKey($xsaGroup($fields))];
    foreach ($fields as $column => $field) {
        if (isset($xsaNames[$field])) {
            $new[$xsaColKey('ph:' . $xsaPhKey($xsaNames[$field]))] = $xsaColKey((string) $column);
        }
    }
    ksort($new, SORT_STRING);
    $json = (string) json_encode($new, JSON_UNESCAPED_UNICODE);
    $ilDB->update('xsa_map_pattern', [
        'map_json' => ['clob', $json],
        'hash' => ['text', sha1($json)],
    ], ['id' => ['integer', $id]]);
}
?>
<#31>
<?php
// Plausibility check of the data sources: time of the last check per
// source, findings with state, corrections (overrides of single cells)
// and "always ignore" (rule + value) per entry.
if (!$ilDB->tableColumnExists('xsa_tcd_source', 'checked_at')) {
    $ilDB->addTableColumn('xsa_tcd_source', 'checked_at', ['type' => 'integer', 'length' => 4, 'notnull' => false]);
}
if (!$ilDB->tableExists('xsa_tcd_finding')) {
    $ilDB->createTable('xsa_tcd_finding', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'source_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'row_no' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'column_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'rule' => ['type' => 'text', 'length' => 30, 'notnull' => true],
        'severity' => ['type' => 'text', 'length' => 10, 'notnull' => true],
        'original' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
        'suggestion' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
        'state' => ['type' => 'text', 'length' => 10, 'notnull' => true],
        'corrected' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
        'changed_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'changed_at' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_finding', ['id']);
    $ilDB->createSequence('xsa_tcd_finding');
    $ilDB->addIndex('xsa_tcd_finding', ['source_id'], 'i1');
}
if (!$ilDB->tableExists('xsa_tcd_override')) {
    $ilDB->createTable('xsa_tcd_override', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'source_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'row_no' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'column_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'original' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
        'corrected' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
        'changed_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'changed_at' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_override', ['id']);
    $ilDB->createSequence('xsa_tcd_override');
    $ilDB->addIndex('xsa_tcd_override', ['source_id'], 'i1');
}
if (!$ilDB->tableExists('xsa_tcd_check_ignore')) {
    $ilDB->createTable('xsa_tcd_check_ignore', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'rule' => ['type' => 'text', 'length' => 30, 'notnull' => true],
        'value_hash' => ['type' => 'text', 'length' => 40, 'notnull' => true],
        'ignored_value' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_check_ignore', ['entry_id', 'rule', 'value_hash']);
}
?>
<#32>
<?php
// Rows that are not used for letters: 1 = empty (no value in the columns
// used by the letters, e.g. only a running number), 2 = ignored by the user
// ("ignore whole row"). Set by the plausibility check.
if (!$ilDB->tableColumnExists('xsa_tcd_row', 'skipped')) {
    $ilDB->addTableColumn('xsa_tcd_row', 'skipped', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0]);
}
?>
<#33>
<?php
// Booking setup of an entry: the native group and booking pool created by
// the plugin ("Set up booking"), the home category and the start page of
// the company role after login (group, pool or dashboard).
if (!$ilDB->tableExists('xsa_tcd_booking')) {
    $ilDB->createTable('xsa_tcd_booking', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'cat_ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'grp_ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'pool_ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'login_target' => ['type' => 'text', 'length' => 20, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_booking', ['entry_id']);
}
// Booking object of a team in the pool of the entry.
if (!$ilDB->tableColumnExists('xsa_tcd_team', 'book_obj_id')) {
    $ilDB->addTableColumn('xsa_tcd_team', 'book_obj_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
// One registration code (core reg_registration_codes) per letter
// (recipient key of the "one letter per" column).
if (!$ilDB->tableExists('xsa_tcd_reg_code')) {
    $ilDB->createTable('xsa_tcd_reg_code', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'recipient_key' => ['type' => 'text', 'length' => 255, 'notnull' => true],
        'label' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'code_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_reg_code', ['entry_id', 'recipient_key']);
}
// The groups per user group of the administration are replaced by one
// group per consultation day (the ILIAS groups themselves stay).
if ($ilDB->tableExists('xsa_module_group')) {
    $ilDB->dropTable('xsa_module_group');
}
?>
<#34>
<?php
// Access of the trainers per consultation day: pre-created accounts
// ("accounts", default) or registration with code ("code"). Days that
// already have registration codes keep "code".
if (!$ilDB->tableColumnExists('xsa_tcd_booking', 'access_mode')) {
    $ilDB->addTableColumn('xsa_tcd_booking', 'access_mode', ['type' => 'text', 'length' => 10, 'notnull' => false]);
    $ilDB->manipulate("UPDATE xsa_tcd_booking SET access_mode = 'accounts'");
    if ($ilDB->tableExists('xsa_tcd_reg_code')) {
        $ilDB->manipulate("UPDATE xsa_tcd_booking SET access_mode = 'code' WHERE entry_id IN (SELECT DISTINCT entry_id FROM xsa_tcd_reg_code)");
    }
}
// Every ILIAS account the plugin created or took over (code registration
// into the group of a day): only these are listed and deleted by the plugin.
if (!$ilDB->tableExists('xsa_account')) {
    $ilDB->createTable('xsa_account', [
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'recipient_key' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'label' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'origin' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'account'],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_account', ['usr_id']);
    $ilDB->addIndex('xsa_account', ['entry_id'], 'i1');
}
?>
<#35>
<?php
// Booking pool without schedule: one booking object per appointment.
// The plugin remembers which team and time an object stands for.
if (!$ilDB->tableExists('xsa_tcd_slot')) {
    $ilDB->createTable('xsa_tcd_slot', [
        'book_obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'team_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'slot_from' => ['type' => 'text', 'length' => 5, 'notnull' => false],
        'slot_to' => ['type' => 'text', 'length' => 5, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_slot', ['book_obj_id']);
    $ilDB->addIndex('xsa_tcd_slot', ['entry_id'], 'i1');
}
// Max. bookings per trainer (overall limit of the pool), default 3.
if (!$ilDB->tableColumnExists('xsa_tcd_booking', 'max_bookings')) {
    $ilDB->addTableColumn('xsa_tcd_booking', 'max_bookings', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 3]);
}
?>
<#36>
<?php
// Booking mails: switches and two more mail texts per consultation day.
foreach (['notify_book', 'notify_cancel', 'notify_copy', 'notify_remind'] as $column) {
    if (!$ilDB->tableColumnExists('xsa_tcd_day', $column)) {
        $ilDB->addTableColumn('xsa_tcd_day', $column, ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1]);
    }
}
foreach (['conf_subject' => 'text', 'canc_subject' => 'text', 'conf_body' => 'clob', 'canc_body' => 'clob'] as $column => $type) {
    if (!$ilDB->tableColumnExists('xsa_tcd_day', $column)) {
        $ilDB->addTableColumn('xsa_tcd_day', $column, $type === 'text'
            ? ['type' => 'text', 'length' => 255, 'notnull' => false]
            : ['type' => 'clob', 'notnull' => false]);
    }
}
// What was sent per reservation: 0 = not yet, -1 = known without mail, else unix time.
if (!$ilDB->tableExists('xsa_tcd_notice')) {
    $ilDB->createTable('xsa_tcd_notice', [
        'rsv_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'booked_sent' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'cancel_sent' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_notice', ['rsv_id']);
    $ilDB->addIndex('xsa_tcd_notice', ['entry_id'], 'i1');
    // existing reservations get no booking mail; open ones still get a cancellation mail
    if ($ilDB->tableExists('xsa_tcd_slot') && $ilDB->tableExists('booking_reservation')) {
        $ilDB->manipulate(
            'INSERT INTO xsa_tcd_notice (rsv_id, entry_id, booked_sent, cancel_sent)'
            . ' SELECT r.booking_reservation_id, s.entry_id, -1, CASE WHEN r.status = 5 THEN -1 ELSE 0 END'
            . ' FROM booking_reservation r JOIN xsa_tcd_slot s ON s.book_obj_id = r.object_id'
        );
    }
}
// Reminder before the day: once per entry and trainer.
if (!$ilDB->tableExists('xsa_tcd_reminder')) {
    $ilDB->createTable('xsa_tcd_reminder', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'user_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'sent' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_reminder', ['entry_id', 'user_id']);
}
?>
<#37>
<?php
// The plugin no longer manages landing pages (target group pages) and no
// longer writes the login page: drop their settings and the cron job entry.
// The content pages created earlier stay in ILIAS (deleted by hand if wanted).
$res = $ilDB->queryF('SELECT keyword FROM settings WHERE module = %s', ['text'], ['xsa_config']);
$drop = [];
while ($row = $ilDB->fetchAssoc($res)) {
    $keyword = (string) $row['keyword'];
    foreach (['trainer_page_', 'landing_', 'login_box_'] as $prefix) {
        if (str_starts_with($keyword, $prefix)) {
            $drop[] = $keyword;
            break;
        }
    }
}
foreach ($drop as $keyword) {
    $ilDB->manipulateF(
        'DELETE FROM settings WHERE module = %s AND keyword = %s',
        ['text', 'text'],
        ['xsa_config', $keyword]
    );
}
if ($ilDB->tableExists('cron_job')) {
    $ilDB->manipulateF('DELETE FROM cron_job WHERE job_id = %s', ['text'], ['xsa_trainer_page']);
}
?>
<#38>
<?php
// classes a team is responsible for (JSON list); the letter shows the teams of its trainees' classes
if (!$ilDB->tableColumnExists('xsa_tcd_team', 'classes')) {
    $ilDB->addTableColumn('xsa_tcd_team', 'classes', ['type' => 'text', 'length' => 1000, 'notnull' => false]);
}
?>
<#39>
<?php
// Letter templates belong to a module (own list and own default per
// module); existing ones and the default go to the trainer consultation day.
if (!$ilDB->tableColumnExists('xsa_letter_template', 'module')) {
    $ilDB->addTableColumn('xsa_letter_template', 'module', ['type' => 'text', 'length' => 32, 'notnull' => true, 'default' => '']);
}
$ilDB->manipulateF('UPDATE xsa_letter_template SET module = %s WHERE module = %s', ['text', 'text'], ['trainerday', '']);
$res = $ilDB->queryF(
    'SELECT value FROM settings WHERE module = %s AND keyword = %s',
    ['text', 'text'],
    ['xsa_config', 'default_template']
);
$row = $ilDB->fetchAssoc($res);
if ($row) {
    $exists = $ilDB->queryF(
        'SELECT 1 FROM settings WHERE module = %s AND keyword = %s',
        ['text', 'text'],
        ['xsa_config', 'default_template_trainerday']
    );
    if (!$ilDB->fetchAssoc($exists)) {
        $ilDB->insert('settings', [
            'module' => ['text', 'xsa_config'],
            'keyword' => ['text', 'default_template_trainerday'],
            'value' => ['clob', (string) $row['value']],
        ]);
    }
    $ilDB->manipulateF(
        'DELETE FROM settings WHERE module = %s AND keyword = %s',
        ['text', 'text'],
        ['xsa_config', 'default_template']
    );
}
?>
<#40>
<?php
// "Always ignore": never store the plain cell value. Ignored columns and
// rows keep their reference (header / "<source id>:<line>") in ignored_ref;
// the column ignored_value is emptied and dropped.
if ($ilDB->tableExists('xsa_tcd_check_ignore')) {
    if (!$ilDB->tableColumnExists('xsa_tcd_check_ignore', 'ignored_ref')) {
        $ilDB->addTableColumn('xsa_tcd_check_ignore', 'ignored_ref', ['type' => 'text', 'length' => 1000, 'notnull' => false]);
    }
    if ($ilDB->tableColumnExists('xsa_tcd_check_ignore', 'ignored_value')) {
        $res = $ilDB->query("SELECT entry_id, rule, value_hash, ignored_value FROM xsa_tcd_check_ignore WHERE rule IN ('@column', '@row')");
        while ($row = $ilDB->fetchAssoc($res)) {
            $ilDB->update(
                'xsa_tcd_check_ignore',
                ['ignored_ref' => ['text', mb_substr((string) $row['ignored_value'], 0, 1000)]],
                [
                    'entry_id' => ['integer', (int) $row['entry_id']],
                    'rule' => ['text', (string) $row['rule']],
                    'value_hash' => ['text', (string) $row['value_hash']],
                ]
            );
        }
        $ilDB->manipulate('UPDATE xsa_tcd_check_ignore SET ignored_value = NULL');
        $ilDB->dropTableColumn('xsa_tcd_check_ignore', 'ignored_value');
    }
}
?>
<#41>
<?php
// Start page of the companies: only "booking view" or "dashboard"; the
// old targets "group" and "pool" become "booking view".
if ($ilDB->tableExists('xsa_tcd_booking')) {
    $ilDB->manipulate("UPDATE xsa_tcd_booking SET login_target = 'view' WHERE login_target IN ('group', 'pool')");
}
$ilDB->manipulate("UPDATE settings SET value = 'view' WHERE module = 'xsa_config' AND keyword = 'companies_login_target' AND value IN ('group', 'pool')");
?>
<#42>
<?php
// Missing letter data: what was missing once stays listed (marked as
// entered once it has a value). Only a hash of the person (class, last
// and first name) and the field name are stored, no values.
if (!$ilDB->tableExists('xsa_tcd_missing')) {
    $ilDB->createTable('xsa_tcd_missing', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'person' => ['type' => 'text', 'length' => 40, 'notnull' => true],
        'field' => ['type' => 'text', 'length' => 255, 'notnull' => true],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'resolved' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_missing', ['entry_id', 'person', 'field']);
}
// Further columns of the data that are checked for missing values
// (mostly filled, but empty for some).
if (!$ilDB->tableExists('xsa_tcd_extra_col')) {
    $ilDB->createTable('xsa_tcd_extra_col', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'col_name' => ['type' => 'text', 'length' => 255, 'notnull' => true],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_extra_col', ['entry_id', 'col_name']);
}
?>
<#43>
<?php
// Reminder mail to companies without a booking: when it was sent last.
if ($ilDB->tableExists('xsa_tcd_day') && !$ilDB->tableColumnExists('xsa_tcd_day', 'reminder_sent')) {
    $ilDB->addTableColumn('xsa_tcd_day', 'reminder_sent', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
// The former "invitation" mail was never sent; it is the reminder mail now
// with a new default text: saved copies of the old default are dropped.
if ($ilDB->tableExists('xsa_tcd_day')) {
    $ilDB->manipulate("UPDATE xsa_tcd_day SET inv_subject = NULL, inv_body = NULL");
}
?>
<#44>
<?php
// A column only called "Anrede" (often the trainee's) is no longer the
// salutation of the trainer: saved assignments of such a column are removed.
if ($ilDB->tableExists('xsa_tcd_entry_map')) {
    $ilDB->manipulate(
        "UPDATE xsa_tcd_entry_map SET field = NULL WHERE field = 'trainer_salutation' AND LOWER(TRIM(column_name)) IN ('anrede', 'salutation')"
    );
}
?>
<#45>
<?php
// Neutral salutation of a consultation day (empty = the one of the administration).
if ($ilDB->tableExists('xsa_tcd_day') && !$ilDB->tableColumnExists('xsa_tcd_day', 'salutation')) {
    $ilDB->addTableColumn('xsa_tcd_day', 'salutation', ['type' => 'text', 'length' => 255, 'notnull' => false]);
}
?>
<#46>
<?php
// "Brief neu senden": the account was realigned with the current data and
// needs a new letter or reminder mail (cleared when its start password is set).
if ($ilDB->tableExists('xsa_account') && !$ilDB->tableColumnExists('xsa_account', 'resend')) {
    $ilDB->addTableColumn('xsa_account', 'resend', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0]);
}
?>
<#47>
<?php
// "Briefe sind versendet": lock of a consultation day (final).
if (!$ilDB->tableExists('xsa_tcd_lock')) {
    $ilDB->createTable('xsa_tcd_lock', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'locked_at' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'locked_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_lock', ['entry_id']);
}
?>
<#48>
<?php
// The creator (owner) of the object gets a copy of the booking mails (per day, on by default, also for existing days).
if ($ilDB->tableExists('xsa_tcd_day') && !$ilDB->tableColumnExists('xsa_tcd_day', 'notify_owner')) {
    $ilDB->addTableColumn('xsa_tcd_day', 'notify_owner', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1]);
}
?>
