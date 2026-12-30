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
<#49>
<?php
// Module "Absentismus", administration: school forms, stages with the field
// assignment of their template, text blocks, contacts and help offers.
if (!$ilDB->tableExists('xsa_abs_school_form')) {
    $ilDB->createTable('xsa_abs_school_form', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => true, 'default' => ''],
        'position' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_school_form', ['id']);
    $ilDB->createSequence('xsa_abs_school_form');
}
if (!$ilDB->tableExists('xsa_abs_stage')) {
    $ilDB->createTable('xsa_abs_stage', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'form_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        // "minor" or "adult": two ordered lists per school form
        'age_group' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'minor'],
        'position' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => true, 'default' => ''],
        // letter template of the module (xsa_letter_template, module "absent"); 0 = module default
        'template_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        // days after "sent" until "next stage?"; 0 = default of the module
        'next_days' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_stage', ['id']);
    $ilDB->addIndex('xsa_abs_stage', ['form_id'], 'i1');
    $ilDB->createSequence('xsa_abs_stage');
}
if (!$ilDB->tableExists('xsa_abs_stage_field')) {
    $ilDB->createTable('xsa_abs_stage_field', [
        'stage_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'field_name' => ['type' => 'text', 'length' => 80, 'notnull' => true],
        // letter_date, stage_date, text_block, column, special
        'kind' => ['type' => 'text', 'length' => 20, 'notnull' => true, 'default' => ''],
        'param' => ['type' => 'text', 'length' => 255, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_stage_field', ['stage_id', 'field_name']);
}
if (!$ilDB->tableExists('xsa_abs_text_block')) {
    $ilDB->createTable('xsa_abs_text_block', [
        'block_key' => ['type' => 'text', 'length' => 64, 'notnull' => true],
        'content' => ['type' => 'clob', 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_text_block', ['block_key']);
}
if (!$ilDB->tableExists('xsa_abs_contact')) {
    $ilDB->createTable('xsa_abs_contact', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'full_name' => ['type' => 'text', 'length' => 255, 'notnull' => true, 'default' => ''],
        'role' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'email' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'phone' => ['type' => 'text', 'length' => 64, 'notnull' => false],
        // JSON list of school form ids; empty = all
        'forms' => ['type' => 'text', 'length' => 1000, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_contact', ['id']);
    $ilDB->createSequence('xsa_abs_contact');
}
if (!$ilDB->tableExists('xsa_abs_help_offer')) {
    $ilDB->createTable('xsa_abs_help_offer', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => true, 'default' => ''],
        'content' => ['type' => 'clob', 'notnull' => false],
        'link' => ['type' => 'text', 'length' => 1000, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_help_offer', ['id']);
    $ilDB->createSequence('xsa_abs_help_offer');
}
?>
<#50>
<?php
// Module "Absentismus", class entries: the class, its students (rows of the
// export, kept per student key so cases survive a new upload), the access
// list with reminder settings per user, and the column mapping.
if (!$ilDB->tableExists('xsa_abs_class')) {
    $ilDB->createTable('xsa_abs_class', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'class_name' => ['type' => 'text', 'length' => 100, 'notnull' => true, 'default' => ''],
        'form_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'teacher_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'teacher_initials' => ['type' => 'text', 'length' => 20, 'notnull' => false],
        'created_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'last_activity' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        // header of the last upload and, while columns are missing, the rows waiting for the mapping
        'header_json' => ['type' => 'clob', 'notnull' => false],
        'pending_json' => ['type' => 'clob', 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_class', ['entry_id']);
}
if (!$ilDB->tableExists('xsa_abs_student')) {
    $ilDB->createTable('xsa_abs_student', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        // "nr:<Nr>" or "h:<sha1 of last name|first name|birth date>"
        'student_key' => ['type' => 'text', 'length' => 120, 'notnull' => true, 'default' => ''],
        // the row of the export: column name => value
        'data_json' => ['type' => 'clob', 'notnull' => false],
        // 0 = no longer in the last upload (kept with its case)
        'present' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1],
        'updated' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_student', ['id']);
    $ilDB->addIndex('xsa_abs_student', ['entry_id'], 'i1');
    $ilDB->createSequence('xsa_abs_student');
}
if (!$ilDB->tableExists('xsa_abs_access')) {
    $ilDB->createTable('xsa_abs_access', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'reminders' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1],
        // 0 = default of the administration
        'draft_days' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'next_days' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_access', ['entry_id', 'usr_id']);
}
if (!$ilDB->tableExists('xsa_abs_col_map')) {
    $ilDB->createTable('xsa_abs_col_map', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'field' => ['type' => 'text', 'length' => 40, 'notnull' => true],
        'col_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_col_map', ['entry_id', 'field']);
}
// Mapping patterns stay one shared list, filtered by module.
if (!$ilDB->tableColumnExists('xsa_map_pattern', 'module')) {
    $ilDB->addTableColumn('xsa_map_pattern', 'module', ['type' => 'text', 'length' => 40, 'notnull' => true, 'default' => 'trainerday']);
}
?>
<#51>
<?php
// Letter templates chosen from an ILIAS file object: ref id and the file
// version that was copied ("Aktualisieren" copies a newer version).
if (!$ilDB->tableColumnExists('xsa_letter_template', 'src_ref_id')) {
    $ilDB->addTableColumn('xsa_letter_template', 'src_ref_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
if (!$ilDB->tableColumnExists('xsa_letter_template', 'src_version')) {
    $ilDB->addTableColumn('xsa_letter_template', 'src_version', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
?>
<#52>
<?php
// Absentismus: every school form uses one export template (stored in the
// shared mapping pattern list, module "absent"). The column mappings
// remembered automatically before are replaced by named export templates.
if (!$ilDB->tableColumnExists('xsa_abs_school_form', 'profile_id')) {
    $ilDB->addTableColumn('xsa_abs_school_form', 'profile_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
$ilDB->manipulateF('DELETE FROM xsa_map_pattern WHERE module = %s', ['text'], ['absent']);
?>
<#53>
<?php
// Absentismus procedures ("Verfahren"): one per student while running, with
// corrections from the check page that hold for later letters; and their
// letters (one per procedure step: draft, sent, cancelled).
if (!$ilDB->tableExists('xsa_abs_case')) {
    $ilDB->createTable('xsa_abs_case', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        // open / closed
        'status' => ['type' => 'text', 'length' => 20, 'notnull' => true, 'default' => 'open'],
        // field key => value, corrected on the check page
        'corrections' => ['type' => 'clob', 'notnull' => false],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'created_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'updated' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'closed' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_case', ['id']);
    $ilDB->addIndex('xsa_abs_case', ['entry_id'], 'i1');
    $ilDB->createSequence('xsa_abs_case');
}
if (!$ilDB->tableExists('xsa_abs_letter')) {
    $ilDB->createTable('xsa_abs_letter', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'case_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        // the step as it was when the letter was made (the admin may change the list later)
        'stage_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'age_group' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'minor'],
        'position' => ['type' => 'integer', 'length' => 2, 'notnull' => true, 'default' => 1],
        'stage_title' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        // draft / sent / cancelled
        'status' => ['type' => 'text', 'length' => 20, 'notnull' => true, 'default' => 'draft'],
        'letter_date' => ['type' => 'text', 'length' => 10, 'notnull' => false],
        'sent_date' => ['type' => 'text', 'length' => 10, 'notnull' => false],
        'absences' => ['type' => 'clob', 'notnull' => false],
        'partial' => ['type' => 'clob', 'notnull' => false],
        // p1 / p2 / both / student, and male / female / neutral
        'recipient' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'p1'],
        'salutation' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'neutral'],
        // corrections of this letter only (dates, absences)
        'corrections' => ['type' => 'clob', 'notnull' => false],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'created_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'updated' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_letter', ['id']);
    $ilDB->addIndex('xsa_abs_letter', ['case_id'], 'i1');
    $ilDB->createSequence('xsa_abs_letter');
}
?>
<#54>
<?php
// Absentismus: salutation per procedure step: "choose" (the teacher chooses
// neutral / Frau / Herr), or always "family" / always "neutral".
if (!$ilDB->tableColumnExists('xsa_abs_stage', 'salutation')) {
    $ilDB->addTableColumn('xsa_abs_stage', 'salutation', ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'choose']);
}
?>
<#55>
<?php
// Absentismus: kinds of procedure steps (letter, contact person, talk,
// own step) and the entries of such steps in a procedure (the contact
// persons are the contacts of "Kontakte & Hilfen").
if (!$ilDB->tableColumnExists('xsa_abs_stage', 'kind')) {
    $ilDB->addTableColumn('xsa_abs_stage', 'kind', ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'letter']);
}
if (!$ilDB->tableColumnExists('xsa_abs_stage', 'contact_function')) {
    $ilDB->addTableColumn('xsa_abs_stage', 'contact_function', ['type' => 'text', 'length' => 100, 'notnull' => false]);
}
if (!$ilDB->tableColumnExists('xsa_abs_letter', 'kind')) {
    $ilDB->addTableColumn('xsa_abs_letter', 'kind', ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'letter']);
}
if (!$ilDB->tableColumnExists('xsa_abs_letter', 'note')) {
    $ilDB->addTableColumn('xsa_abs_letter', 'note', ['type' => 'clob', 'notnull' => false]);
}
if (!$ilDB->tableColumnExists('xsa_abs_letter', 'participants')) {
    $ilDB->addTableColumn('xsa_abs_letter', 'participants', ['type' => 'text', 'length' => 255, 'notnull' => false]);
}
if (!$ilDB->tableColumnExists('xsa_abs_letter', 'person_id')) {
    $ilDB->addTableColumn('xsa_abs_letter', 'person_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
?>
<#56>
<?php
// Absentismus: contact persons can be set inactive (no longer offered in
// new steps; procedures keep the name).
if (!$ilDB->tableColumnExists('xsa_abs_contact', 'active')) {
    $ilDB->addTableColumn('xsa_abs_contact', 'active', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1]);
}
?>
<#57>
<?php
// Absentismus: files attached to a step, letter or note of a procedure
// (bytes in the resource storage, removed with their entry).
if (!$ilDB->tableExists('xsa_abs_attachment')) {
    $ilDB->createTable('xsa_abs_attachment', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'case_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'letter_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'rid' => ['type' => 'text', 'length' => 64, 'notnull' => true, 'default' => ''],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => true, 'default' => ''],
        'size' => ['type' => 'integer', 'length' => 8, 'notnull' => true, 'default' => 0],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'created_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_attachment', ['id']);
    $ilDB->addIndex('xsa_abs_attachment', ['letter_id'], 'i1');
    $ilDB->addIndex('xsa_abs_attachment', ['case_id'], 'i2');
    $ilDB->createSequence('xsa_abs_attachment');
}
?>
<#58>
<?php
// Absentismus: time of a step or note ("H:i"; letters have only a date).
if (!$ilDB->tableColumnExists('xsa_abs_letter', 'step_time')) {
    $ilDB->addTableColumn('xsa_abs_letter', 'step_time', ['type' => 'text', 'length' => 5, 'notnull' => false]);
}
?>
<#59>
<?php
// Absentismus: when a person was last reminded about a class (per kind:
// "draft" = letters in draft, "next" = next step due).
if (!$ilDB->tableExists('xsa_abs_reminder')) {
    $ilDB->createTable('xsa_abs_reminder', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'kind' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => ''],
        'last_sent' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_abs_reminder', ['entry_id', 'usr_id', 'kind']);
}
?>
<#60>
<?php
// Absentismus: help offers and the mail to social work are gone (user
// decision): table, their text blocks and field assignments.
if ($ilDB->tableExists('xsa_abs_help_offer')) {
    $ilDB->dropTable('xsa_abs_help_offer');
}
if ($ilDB->sequenceExists('xsa_abs_help_offer')) {
    $ilDB->dropSequence('xsa_abs_help_offer');
}
$ilDB->manipulate("DELETE FROM xsa_abs_text_block WHERE block_key IN ('help_heading', 'mail_social_subject', 'mail_social_body')");
$ilDB->manipulate("DELETE FROM xsa_abs_stage_field WHERE (kind = 'special' AND param = 'help_offers') OR (kind = 'text_block' AND param = 'help_heading')");
?>
<#61>
<?php
// Absentismus: follow-up ("Wiedervorlage") of a procedure: date and note.
if (!$ilDB->tableColumnExists('xsa_abs_case', 'resubmit_date')) {
    $ilDB->addTableColumn('xsa_abs_case', 'resubmit_date', ['type' => 'text', 'length' => 10, 'notnull' => false]);
}
if (!$ilDB->tableColumnExists('xsa_abs_case', 'resubmit_note')) {
    $ilDB->addTableColumn('xsa_abs_case', 'resubmit_note', ['type' => 'clob', 'notnull' => false]);
}
?>
<#62>
<?php
// Absentismus: attachments the plugin made itself (the letter as sent) are locked.
if (!$ilDB->tableColumnExists('xsa_abs_attachment', 'locked')) {
    $ilDB->addTableColumn('xsa_abs_attachment', 'locked', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0]);
}
?>
<#63>
<?php
// General › Lehrkräfte: the plugin's list of teachers (class teacher of, subjects).
if (!$ilDB->tableExists('xsa_teacher')) {
    $ilDB->createTable('xsa_teacher', [
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'classes' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
        'subjects' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
        'updated' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_teacher', ['usr_id']);
}
?>
<#64>
<?php
// Module "Notenabfrage": grade scales, templates (owner 0 = administration)
// and the mail texts changed by the administration.
if (!$ilDB->tableExists('xsa_grd_scale')) {
    $ilDB->createTable('xsa_grd_scale', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'grades' => ['type' => 'clob', 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_grd_scale', ['id']);
    $ilDB->createSequence('xsa_grd_scale');
}
if (!$ilDB->tableExists('xsa_grd_template')) {
    $ilDB->createTable('xsa_grd_template', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'owner_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'kind' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'all'],
        'scale_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'columns_json' => ['type' => 'clob', 'notnull' => false],
        'others_visible' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1],
        'show_mean' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1],
        'weighted' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_grd_template', ['id']);
    $ilDB->addIndex('xsa_grd_template', ['owner_id'], 'i1');
    $ilDB->createSequence('xsa_grd_template');
}
if (!$ilDB->tableExists('xsa_grd_text_block')) {
    $ilDB->createTable('xsa_grd_text_block', [
        'block_key' => ['type' => 'text', 'length' => 64, 'notnull' => true, 'default' => ''],
        'content' => ['type' => 'clob', 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_grd_text_block', ['block_key']);
}
?>
<#65>
<?php
// Tab "Verwaltung" of the School Administration object: the teacher list
// belongs to one object (obj_id; 0 = old rows of the administration, taken
// over by the first object that opens its list) and central class lists.
if ($ilDB->tableExists('xsa_teacher') && !$ilDB->tableColumnExists('xsa_teacher', 'obj_id')) {
    $ilDB->addTableColumn('xsa_teacher', 'obj_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
    $ilDB->dropPrimaryKey('xsa_teacher');
    $ilDB->addPrimaryKey('xsa_teacher', ['obj_id', 'usr_id']);
}
if (!$ilDB->tableExists('xsa_school_class')) {
    $ilDB->createTable('xsa_school_class', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'title' => ['type' => 'text', 'length' => 100, 'notnull' => false],
        'updated' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_school_class', ['id']);
    $ilDB->addIndex('xsa_school_class', ['obj_id'], 'i1');
    $ilDB->createSequence('xsa_school_class');
}
if (!$ilDB->tableExists('xsa_school_student')) {
    $ilDB->createTable('xsa_school_student', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'class_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'student_key' => ['type' => 'text', 'length' => 120, 'notnull' => false],
        'data_json' => ['type' => 'clob', 'notnull' => false],
        'archived' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
        'in_last' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1],
        'updated' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_school_student', ['id']);
    $ilDB->addIndex('xsa_school_student', ['class_id'], 'i1');
    $ilDB->createSequence('xsa_school_student');
}
?>
<#66>
<?php
// Verwaltung › Rechte: per person and module a level (empty table for a
// module = not set up yet: "write" is enough, as before).
if (!$ilDB->tableExists('xsa_right')) {
    $ilDB->createTable('xsa_right', [
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'module' => ['type' => 'text', 'length' => 20, 'notnull' => true, 'default' => ''],
        'level' => ['type' => 'text', 'length' => 20, 'notnull' => true, 'default' => ''],
    ]);
    $ilDB->addPrimaryKey('xsa_right', ['obj_id', 'usr_id', 'module']);
}
?>
<#67>
<?php
// Module "Notenabfrage": one query per entry (columns and scale are a copy,
// later changes of a template do not touch it), its students (copy of the
// central class list), the invited teachers and the grades.
if (!$ilDB->tableExists('xsa_grd_query')) {
    $ilDB->createTable('xsa_grd_query', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'created_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'class_title' => ['type' => 'text', 'length' => 100, 'notnull' => false],
        'kind' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'all'],
        'scale_json' => ['type' => 'clob', 'notnull' => false],
        'columns_json' => ['type' => 'clob', 'notnull' => false],
        'others_visible' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1],
        'show_mean' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1],
        'weighted' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
        'deadline' => ['type' => 'text', 'length' => 10, 'notnull' => false],
        'last_activity' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_grd_query', ['entry_id']);
}
if (!$ilDB->tableExists('xsa_grd_student')) {
    $ilDB->createTable('xsa_grd_student', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'student_key' => ['type' => 'text', 'length' => 120, 'notnull' => false],
        'last_name' => ['type' => 'text', 'length' => 100, 'notnull' => false],
        'first_name' => ['type' => 'text', 'length' => 100, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_grd_student', ['id']);
    $ilDB->addIndex('xsa_grd_student', ['entry_id'], 'i1');
    $ilDB->createSequence('xsa_grd_student');
}
if (!$ilDB->tableExists('xsa_grd_member')) {
    $ilDB->createTable('xsa_grd_member', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'columns_json' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_grd_member', ['entry_id', 'usr_id']);
}
if (!$ilDB->tableExists('xsa_grd_value')) {
    $ilDB->createTable('xsa_grd_value', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'col_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'grade' => ['type' => 'text', 'length' => 20, 'notnull' => false],
        'updated' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_grd_value', ['entry_id', 'student_id', 'col_id', 'usr_id']);
}
?>
<#68>
<?php
// Notenabfrage: when a teacher got the invitation, when the query last reminded.
if ($ilDB->tableExists('xsa_grd_member') && !$ilDB->tableColumnExists('xsa_grd_member', 'invited')) {
    $ilDB->addTableColumn('xsa_grd_member', 'invited', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
if ($ilDB->tableExists('xsa_grd_query') && !$ilDB->tableColumnExists('xsa_grd_query', 'reminded')) {
    $ilDB->addTableColumn('xsa_grd_query', 'reminded', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
?>
<#69>
<?php
// Kollegium (user decision 2026-12-16): per teacher "Klassenlehrkraft für" and
// "Unterrichtet in"; the levels per module (xsa_right) and the subjects are gone.
if ($ilDB->tableExists('xsa_teacher') && !$ilDB->tableColumnExists('xsa_teacher', 'teaches')) {
    $ilDB->addTableColumn('xsa_teacher', 'teaches', ['type' => 'text', 'length' => 4000, 'notnull' => false]);
}
if ($ilDB->tableExists('xsa_right')) {
    $ilDB->dropTable('xsa_right');
}
?>
<#70>
<?php
// One School Administration object = one class (user decision 2026-12-16):
// the Kollegium is the teachers of the class, a flag marks the class teachers.
if ($ilDB->tableExists('xsa_teacher') && !$ilDB->tableColumnExists('xsa_teacher', 'class_teacher')) {
    $ilDB->addTableColumn('xsa_teacher', 'class_teacher', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0]);
    // whoever was entered as class teacher of some class keeps it
    $ilDB->manipulate("UPDATE xsa_teacher SET class_teacher = 1 WHERE classes IS NOT NULL AND classes <> '' AND classes <> '[]'");
}
?>
<#71>
<?php
// One object = one class (user decision 2026-12-16): the class is a field of the object.
if ($ilDB->tableExists('xsa_data') && !$ilDB->tableColumnExists('xsa_data', 'class_title')) {
    $ilDB->addTableColumn('xsa_data', 'class_title', ['type' => 'text', 'length' => 100, 'notnull' => false]);
}
?>
<#72>
<?php
// Klassenstammdaten: the format (shared mapping pattern list) the last file was read with.
if ($ilDB->tableExists('xsa_school_class') && !$ilDB->tableColumnExists('xsa_school_class', 'profile_id')) {
    $ilDB->addTableColumn('xsa_school_class', 'profile_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
?>
<#73>
<?php
// Notenabfrage: the grade scale can be switched off per query (free entries,
// means only of whole numbers); the default "Schulnoten" are 1 to 6 (user decision 2026-12-16).
if ($ilDB->tableExists('xsa_grd_query') && !$ilDB->tableColumnExists('xsa_grd_query', 'use_scale')) {
    $ilDB->addTableColumn('xsa_grd_query', 'use_scale', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1]);
}
if ($ilDB->tableExists('xsa_grd_scale')) {
    // only the unchanged default scale 1+ … 6 is replaced by 1 … 6
    $old = [];
    for ($g = 1; $g <= 5; $g++) {
        $old[] = [$g . '+', round($g - 0.3, 1)];
        $old[] = [(string) $g, (float) $g];
        $old[] = [$g . '-', round($g + 0.3, 1)];
    }
    $old[] = ['6', 6.0];
    $new = array_map(static fn(int $g): array => [(string) $g, (float) $g], range(1, 6));
    $set = $ilDB->query('SELECT * FROM xsa_grd_scale');
    while ($row = $ilDB->fetchAssoc($set)) {
        $grades = json_decode((string) ($row['grades'] ?? ''), true);
        if (!is_array($grades)) {
            continue;
        }
        $grades = array_map(static fn($g): array => [(string) ($g[0] ?? ''), (float) ($g[1] ?? 0)], $grades);
        if ($grades == $old) {
            $ilDB->update('xsa_grd_scale', ['grades' => ['clob', json_encode($new)]], ['id' => ['integer', (int) $row['id']]]);
        }
    }
}
?>
<#74>
<?php
// Notenabfrage: "Mich benachrichtigen, wenn alle Noten eingetragen sind" (user decision 2026-12-16)
foreach (['notify_complete', 'complete_notified'] as $column) {
    if ($ilDB->tableExists('xsa_grd_query') && !$ilDB->tableColumnExists('xsa_grd_query', $column)) {
        $ilDB->addTableColumn('xsa_grd_query', $column, ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0]);
    }
}
?>
<#75>
<?php
// one object = one class: its education programme ("Bildungsgang", user decision 2026-12-16)
if ($ilDB->tableExists('xsa_data') && !$ilDB->tableColumnExists('xsa_data', 'school_form_id')) {
    $ilDB->addTableColumn('xsa_data', 'school_form_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
?>
<#76>
<?php
// Absentismus without a birth date: the teacher sets "volljährig" by hand (-1 unknown, 0 minor, 1 adult; user decision 2026-12-16)
if ($ilDB->tableExists('xsa_abs_student') && !$ilDB->tableColumnExists('xsa_abs_student', 'adult')) {
    $ilDB->addTableColumn('xsa_abs_student', 'adult', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => -1]);
}
?>
<#77>
<?php
// Notenabfrage: the students always follow Verwaltung › Klassenstammdaten; archived/missing ones are hidden, their grades stay (user decision 2026-12-16)
if ($ilDB->tableExists('xsa_grd_student') && !$ilDB->tableColumnExists('xsa_grd_student', 'active')) {
    $ilDB->addTableColumn('xsa_grd_student', 'active', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1]);
}
?>
<#78>
<?php
// Module "Gefährdung der Versetzung" (promorisk), administration: levels, texts, templates per education programme
if (!$ilDB->tableExists('xsa_pr_level')) {
    $ilDB->createTable('xsa_pr_level', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'track_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'position' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'code' => ['type' => 'text', 'length' => 10, 'notnull' => false],
        'name' => ['type' => 'text', 'length' => 100, 'notnull' => false],
        'cross_field' => ['type' => 'text', 'length' => 100, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_pr_level', ['id']);
    $ilDB->addIndex('xsa_pr_level', ['track_id'], 'i1');
    $ilDB->createSequence('xsa_pr_level');
}
if (!$ilDB->tableExists('xsa_pr_track_text')) {
    $ilDB->createTable('xsa_pr_track_text', [
        'track_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'text_key' => ['type' => 'text', 'length' => 30, 'notnull' => true, 'default' => ''],
        'content' => ['type' => 'text', 'length' => 255, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_pr_track_text', ['track_id', 'text_key']);
}
if (!$ilDB->tableExists('xsa_pr_text_block')) {
    $ilDB->createTable('xsa_pr_text_block', [
        'block_key' => ['type' => 'text', 'length' => 50, 'notnull' => true, 'default' => ''],
        'content' => ['type' => 'clob', 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_pr_text_block', ['block_key']);
}
if (!$ilDB->tableExists('xsa_pr_template')) {
    $ilDB->createTable('xsa_pr_template', [
        'track_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'grp' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => ''],
        'template_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_pr_template', ['track_id', 'grp']);
}
if (!$ilDB->tableExists('xsa_pr_field')) {
    $ilDB->createTable('xsa_pr_field', [
        'track_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'grp' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => ''],
        'field_name' => ['type' => 'text', 'length' => 100, 'notnull' => true, 'default' => ''],
        'assignment' => ['type' => 'text', 'length' => 255, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_pr_field', ['track_id', 'grp', 'field_name']);
}
?>
<#79>
<?php
// Gefährdung der Versetzung: one entry per conference, its students (from Klassenstammdaten), levels per subject, own templates
if (!$ilDB->tableExists('xsa_pr_entry')) {
    $ilDB->createTable('xsa_pr_entry', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'conference_date' => ['type' => 'text', 'length' => 10, 'notnull' => false],
        'letter_date' => ['type' => 'text', 'length' => 10, 'notnull' => false],
        'subjects_json' => ['type' => 'clob', 'notnull' => false],
        'created_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'sent_at' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'last_change' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_pr_entry', ['entry_id']);
}
if (!$ilDB->tableExists('xsa_pr_student')) {
    $ilDB->createTable('xsa_pr_student', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'student_key' => ['type' => 'text', 'length' => 120, 'notnull' => false],
        'last_name' => ['type' => 'text', 'length' => 100, 'notnull' => false],
        'first_name' => ['type' => 'text', 'length' => 100, 'notnull' => false],
        'active' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1],
        'adult' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => -1],
        'correction_json' => ['type' => 'clob', 'notnull' => false],
        'returned_at' => ['type' => 'text', 'length' => 10, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_pr_student', ['id']);
    $ilDB->addIndex('xsa_pr_student', ['entry_id'], 'i1');
    $ilDB->createSequence('xsa_pr_student');
}
if (!$ilDB->tableExists('xsa_pr_value')) {
    $ilDB->createTable('xsa_pr_value', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'subject' => ['type' => 'text', 'length' => 100, 'notnull' => true, 'default' => ''],
        'code' => ['type' => 'text', 'length' => 10, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_pr_value', ['entry_id', 'student_id', 'subject']);
}
if (!$ilDB->tableExists('xsa_pr_own_template')) {
    $ilDB->createTable('xsa_pr_own_template', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'owner_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'entry_title' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'subjects_json' => ['type' => 'clob', 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_pr_own_template', ['id']);
    $ilDB->addIndex('xsa_pr_own_template', ['owner_id'], 'i1');
    $ilDB->createSequence('xsa_pr_own_template');
}
?>
<#80>
<?php
// Gefährdung der Versetzung: the letters as sent ("Als verschickt markieren"), locked files in the resource storage
if (!$ilDB->tableExists('xsa_pr_sent')) {
    $ilDB->createTable('xsa_pr_sent', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'grp' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => ''],
        'rid' => ['type' => 'text', 'length' => 64, 'notnull' => false],
        'file_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'letters' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'created_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_pr_sent', ['id']);
    $ilDB->addIndex('xsa_pr_sent', ['entry_id'], 'i1');
    $ilDB->createSequence('xsa_pr_sent');
}
?>
<#81>
<?php
// Bildungsgang: its grade scale (Allgemein › Notenskalen), proposed for a new Notenabfrage of its classes
if ($ilDB->tableExists('xsa_abs_school_form') && !$ilDB->tableColumnExists('xsa_abs_school_form', 'scale_id')) {
    $ilDB->addTableColumn('xsa_abs_school_form', 'scale_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
?>
<#82>
<?php
// Gefährdung der Versetzung: the class teacher who signs the letters (user decision 2026-12-16)
if ($ilDB->tableExists('xsa_pr_entry') && !$ilDB->tableColumnExists('xsa_pr_entry', 'signer_id')) {
    $ilDB->addTableColumn('xsa_pr_entry', 'signer_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
?>
<#83>
<?php
// Gefährdung der Versetzung: «Gefaehrdungsstufe» is the number of the level ("die Gefährdungsstufe 3 gegeben ist",
// user decision 2026-12-16); assignments saved with the old suggestion (the name) are switched
if ($ilDB->tableExists('xsa_pr_field')) {
    $ilDB->manipulateF(
        'UPDATE xsa_pr_field SET assignment = %s WHERE LOWER(field_name) = %s AND assignment = %s',
        ['text', 'text', 'text'],
        ['special:level_code', 'gefaehrdungsstufe', 'special:level_name']
    );
}
?>
<#84>
<?php
// Schüler*innen › Fürs Sekretariat: every change by hand of a student record (who, when, field, old, new);
// "done" = taken over into the school computer (user decision 2026-12-17; nothing is deleted automatically)
if (!$ilDB->tableExists('xsa_school_change')) {
    $ilDB->createTable('xsa_school_change', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'item' => ['type' => 'text', 'length' => 200, 'notnull' => true, 'default' => ''],
        'old_value' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
        'new_value' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
        'user_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'changed' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'done' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'done_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'done_how' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => ''],
    ]);
    $ilDB->addPrimaryKey('xsa_school_change', ['id']);
    $ilDB->addIndex('xsa_school_change', ['obj_id', 'student_id'], 'i1');
    $ilDB->createSequence('xsa_school_change');
}
?>
<#85>
<?php
// Schüler*innen › Lücken finden: findings hidden by hand ("Ausblenden"), only while the value stays the same
if (!$ilDB->tableExists('xsa_school_ignore')) {
    $ilDB->createTable('xsa_school_ignore', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'item' => ['type' => 'text', 'length' => 200, 'notnull' => true, 'default' => ''],
        'rule' => ['type' => 'text', 'length' => 30, 'notnull' => true, 'default' => ''],
        'value_hash' => ['type' => 'text', 'length' => 40, 'notnull' => true, 'default' => ''],
        'user_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_school_ignore', ['id']);
    $ilDB->addIndex('xsa_school_ignore', ['obj_id'], 'i1');
    $ilDB->createSequence('xsa_school_ignore');
}
?>
<#86>
<?php
// Sprechtag takes the students of the object: the old upload check, its corrections,
// the list of missing letter data and the trainer day mapping patterns are gone
// (since 1.7.124 the corrections are written into the rows first: old days keep their list)
if ($ilDB->tableExists('xsa_tcd_finding') && $ilDB->tableExists('xsa_tcd_override')) {
    (new \SchoolAdministration\Modules\TrainerConsultationDay\Data\OldCorrections($ilDB))->writeIntoRows();
}
foreach (['xsa_tcd_finding', 'xsa_tcd_override', 'xsa_tcd_check_ignore', 'xsa_tcd_missing', 'xsa_tcd_extra_col'] as $table) {
    if ($ilDB->tableExists($table)) {
        $ilDB->dropTable($table);
    }
    if ($ilDB->sequenceExists($table)) {
        $ilDB->dropSequence($table);
    }
}
if ($ilDB->tableExists('xsa_map_pattern') && $ilDB->tableColumnExists('xsa_map_pattern', 'module')) {
    $ilDB->manipulateF('DELETE FROM xsa_map_pattern WHERE module = %s', ['text'], ['trainerday']);
}
?>
<#87>
<?php
// Lehrkräfte › Umfragen: a question with answers, every teacher of the Kollegium votes (not anonymous)
if (!$ilDB->tableExists('xsa_poll')) {
    $ilDB->createTable('xsa_poll', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'question' => ['type' => 'text', 'length' => 1000, 'notnull' => true, 'default' => ''],
        'options' => ['type' => 'clob', 'notnull' => false],
        'multi' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
        'deadline' => ['type' => 'date', 'notnull' => false],
        'remind_days' => ['type' => 'integer', 'length' => 2, 'notnull' => true, 'default' => 0],
        'reminded' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'delete_days' => ['type' => 'integer', 'length' => 4, 'notnull' => false],
        'created_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'sent' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_poll', ['id']);
    $ilDB->addIndex('xsa_poll', ['obj_id'], 'i1');
    $ilDB->createSequence('xsa_poll');
}
if (!$ilDB->tableExists('xsa_poll_answer')) {
    $ilDB->createTable('xsa_poll_answer', [
        'poll_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'choices' => ['type' => 'text', 'length' => 1000, 'notnull' => true, 'default' => '[]'],
        'comment' => ['type' => 'clob', 'notnull' => false],
        'changed' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_poll_answer', ['poll_id', 'usr_id']);
}
if (!$ilDB->tableExists('xsa_poll_text')) {
    $ilDB->createTable('xsa_poll_text', [
        'block_key' => ['type' => 'text', 'length' => 64, 'notnull' => true, 'default' => ''],
        'content' => ['type' => 'clob', 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_poll_text', ['block_key']);
}
?>
<#88>
<?php
// Umfragen: who is asked (user ids as JSON; empty = the whole Kollegium, polls before this step)
if ($ilDB->tableExists('xsa_poll') && !$ilDB->tableColumnExists('xsa_poll', 'voters')) {
    $ilDB->addTableColumn('xsa_poll', 'voters', ['type' => 'clob', 'notnull' => false]);
}
?>
<#89>
<?php
// ILIAS accounts of the students: courses/groups searched, links (proposed/confirmed/none), log, notified state
if (!$ilDB->tableExists('xsa_acc_source')) {
    $ilDB->createTable('xsa_acc_source', [
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
    ]);
    $ilDB->addPrimaryKey('xsa_acc_source', ['obj_id', 'ref_id']);
}
if (!$ilDB->tableExists('xsa_acc_link')) {
    $ilDB->createTable('xsa_acc_link', [
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'state' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => ''],
        'reason' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => ''],
        'changed' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'changed_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_acc_link', ['obj_id', 'student_id']);
}
if (!$ilDB->tableExists('xsa_acc_log')) {
    $ilDB->createTable('xsa_acc_log', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'action' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => ''],
        'done_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'done_at' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_acc_log', ['id']);
    $ilDB->addIndex('xsa_acc_log', ['obj_id'], 'i1');
    $ilDB->createSequence('xsa_acc_log');
}
if (!$ilDB->tableExists('xsa_acc_notice')) {
    $ilDB->createTable('xsa_acc_notice', [
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'notified' => ['type' => 'clob', 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_acc_notice', ['obj_id']);
}
?>
<#90>
<?php
// Module "Abgaben": one entry = one submission (deadline, sheet, reminders), the ticks per student, sheet templates, mail text blocks
if (!$ilDB->tableExists('xsa_sbm')) {
    $ilDB->createTable('xsa_sbm', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'created_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'deadline' => ['type' => 'date', 'notnull' => false],
        'remind_days' => ['type' => 'integer', 'length' => 2, 'notnull' => true, 'default' => 0],
        'reminded' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'parents' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
        'file_rid' => ['type' => 'text', 'length' => 64, 'notnull' => false],
        'sent' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_sbm', ['entry_id']);
}
if (!$ilDB->tableExists('xsa_sbm_check')) {
    $ilDB->createTable('xsa_sbm_check', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'done_at' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'done_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_sbm_check', ['entry_id', 'student_id']);
}
if (!$ilDB->tableExists('xsa_sbm_sheet')) {
    $ilDB->createTable('xsa_sbm_sheet', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'title' => ['type' => 'text', 'length' => 200, 'notnull' => true, 'default' => ''],
        'file_rid' => ['type' => 'text', 'length' => 64, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_sbm_sheet', ['id']);
    $ilDB->createSequence('xsa_sbm_sheet');
}
if (!$ilDB->tableExists('xsa_sbm_text')) {
    $ilDB->createTable('xsa_sbm_text', [
        'block_key' => ['type' => 'text', 'length' => 64, 'notnull' => true],
        'content' => ['type' => 'clob', 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_sbm_text', ['block_key']);
}
?>
<#91>
<?php
// ILIAS calendar: the appointments the plugin made (one per person and source) and its personal calendar per person
if (!$ilDB->tableExists('xsa_cal')) {
    $ilDB->createTable('xsa_cal', [
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'ckey' => ['type' => 'text', 'length' => 64, 'notnull' => true],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'cal_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'hash' => ['type' => 'text', 'length' => 32, 'notnull' => true, 'default' => ''],
    ]);
    $ilDB->addPrimaryKey('xsa_cal', ['usr_id', 'ckey']);
    $ilDB->addIndex('xsa_cal', ['obj_id'], 'i1');
}
if (!$ilDB->tableExists('xsa_cal_cat')) {
    $ilDB->createTable('xsa_cal_cat', [
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'cat_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
    ]);
    $ilDB->addPrimaryKey('xsa_cal_cat', ['usr_id']);
}
?>
<#92>
<?php
// Klassengeschäfte: several columns per entry ("Abhaken" or "Notiz"); ticks per column, notes per column
if (!$ilDB->tableExists('xsa_sbm_col')) {
    $ilDB->createTable('xsa_sbm_col', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'pos' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => true, 'default' => ''],
        'kind' => ['type' => 'text', 'length' => 8, 'notnull' => true, 'default' => 'check'],
    ]);
    $ilDB->addPrimaryKey('xsa_sbm_col', ['id']);
    $ilDB->addIndex('xsa_sbm_col', ['entry_id'], 'i1');
    $ilDB->createSequence('xsa_sbm_col');
}
if (!$ilDB->tableColumnExists('xsa_sbm_check', 'col_id')) {
    // 0 = the one column of a Klassengeschäft made before columns existed
    $ilDB->addTableColumn('xsa_sbm_check', 'col_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
    $ilDB->dropPrimaryKey('xsa_sbm_check');
    $ilDB->addPrimaryKey('xsa_sbm_check', ['entry_id', 'col_id', 'student_id']);
}
if (!$ilDB->tableExists('xsa_sbm_note')) {
    $ilDB->createTable('xsa_sbm_note', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'col_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'note' => ['type' => 'text', 'length' => 1000, 'notnull' => false],
        'changed' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'changed_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_sbm_note', ['entry_id', 'col_id', 'student_id']);
}
?>
<#93>
<?php
// demo data in an object (Einstellungen › Demodaten): no mails, accounts or calendar entries
if (!$ilDB->tableColumnExists('xsa_data', 'is_demo')) {
    $ilDB->addTableColumn('xsa_data', 'is_demo', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0]);
}
?>
<#94>
<?php
// Termine of an object (tab "Termine"): the appointments, where they were written, the linked groups/courses
if (!$ilDB->tableExists('xsa_event')) {
    $ilDB->createTable('xsa_event', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'location' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'description' => ['type' => 'clob', 'notnull' => false],
        'fullday' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1],
        'start_ts' => ['type' => 'integer', 'length' => 8, 'notnull' => true, 'default' => 0],
        'end_ts' => ['type' => 'integer', 'length' => 8, 'notnull' => true, 'default' => 0],
        'remind_days' => ['type' => 'integer', 'length' => 2, 'notnull' => true, 'default' => 0],
        'reminded' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
        'created_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'created_at' => ['type' => 'integer', 'length' => 8, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_event', ['id']);
    $ilDB->addIndex('xsa_event', ['obj_id'], 'i1');
    $ilDB->createSequence('xsa_event');
}
if (!$ilDB->tableExists('xsa_event_cal')) {
    // target: "school" or "ref:<ref_id>"; cal_id 0 = not written (demo data)
    $ilDB->createTable('xsa_event_cal', [
        'event_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'target' => ['type' => 'text', 'length' => 30, 'notnull' => true],
        'cal_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_event_cal', ['event_id', 'target']);
}
if (!$ilDB->tableExists('xsa_event_grp')) {
    $ilDB->createTable('xsa_event_grp', [
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
    ]);
    $ilDB->addPrimaryKey('xsa_event_grp', ['obj_id', 'ref_id']);
}
if (!$ilDB->tableColumnExists('xsa_data', 'event_remind')) {
    $ilDB->addTableColumn('xsa_data', 'event_remind', ['type' => 'integer', 'length' => 2, 'notnull' => true, 'default' => 0]);
}
?>
<#95>
<?php
// Klassenämter of an object (tab "Übersicht"): class speaker, parent representatives and their deputies
if (!$ilDB->tableExists('xsa_office')) {
    $ilDB->createTable('xsa_office', [
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'office' => ['type' => 'text', 'length' => 20, 'notnull' => true],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'parent_n' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
        'name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'phone' => ['type' => 'text', 'length' => 100, 'notnull' => false],
        'email' => ['type' => 'text', 'length' => 255, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_office', ['obj_id', 'office']);
}
?>
<#96>
<?php
// Übersicht › Zusammenfassung: own columns and free texts per student
if (!$ilDB->tableExists('xsa_sum_col')) {
    $ilDB->createTable('xsa_sum_col', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'sort' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_sum_col', ['id']);
    $ilDB->addIndex('xsa_sum_col', ['obj_id'], 'i1');
    $ilDB->createSequence('xsa_sum_col');
}
if (!$ilDB->tableExists('xsa_sum_cell')) {
    $ilDB->createTable('xsa_sum_cell', [
        'col_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'content' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
        'changed_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'changed_at' => ['type' => 'integer', 'length' => 8, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_sum_cell', ['col_id', 'student_id']);
}
?>
<#97>
<?php
// The plugin is called "EasyClass" (user decision 2026-12-18): the personal
// calendars "Schulverwaltung" the plugin made get the new name
if ($ilDB->tableExists('xsa_cal_cat')) {
    $ilDB->manipulate(
        'UPDATE cal_categories SET title = ' . $ilDB->quote('EasyClass', 'text')
        . ' WHERE cat_id IN (SELECT cat_id FROM xsa_cal_cat) AND title IN ('
        . $ilDB->quote('Schulverwaltung', 'text') . ', ' . $ilDB->quote('School Administration', 'text') . ')'
    );
}
?>
<#98>
<?php
// Consultation day: invitation by letter or by e-mail (user decision 2026-12-25); existing days stay "by letter"
if ($ilDB->tableExists('xsa_tcd_day')) {
    if (!$ilDB->tableColumnExists('xsa_tcd_day', 'invite_by')) {
        $ilDB->addTableColumn('xsa_tcd_day', 'invite_by', ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'letter']);
    }
    if (!$ilDB->tableColumnExists('xsa_tcd_day', 'invite_subject')) {
        $ilDB->addTableColumn('xsa_tcd_day', 'invite_subject', ['type' => 'text', 'length' => 255, 'notnull' => false]);
    }
    if (!$ilDB->tableColumnExists('xsa_tcd_day', 'invite_body')) {
        $ilDB->addTableColumn('xsa_tcd_day', 'invite_body', ['type' => 'clob', 'notnull' => false]);
    }
}
if (!$ilDB->tableExists('xsa_tcd_invited')) {
    $ilDB->createTable('xsa_tcd_invited', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'letter_hash' => ['type' => 'text', 'length' => 40, 'notnull' => true],
        'sent_at' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_invited', ['entry_id', 'letter_hash']);
}
?>
<#99>
<?php
// Tab "EasyClass" of groups and courses: which group an object belongs to (user decision 2026-12-26)
if (!$ilDB->tableExists('xsa_group_link')) {
    $ilDB->createTable('xsa_group_link', [
        'grp_ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
    ]);
    $ilDB->addPrimaryKey('xsa_group_link', ['grp_ref_id']);
    $ilDB->addIndex('xsa_group_link', ['obj_id'], 'i1');
}
?>
<#100>
<?php
// The plugin is called "KDM Klassendatenmanager" (user decision 2026-12-26): the personal
// calendars "EasyClass" the plugin made get the new name
if ($ilDB->tableExists('xsa_cal_cat')) {
    $ilDB->manipulate(
        'UPDATE cal_categories SET title = ' . $ilDB->quote('KDM', 'text')
        . ' WHERE cat_id IN (SELECT cat_id FROM xsa_cal_cat) AND title IN ('
        . $ilDB->quote('EasyClass', 'text') . ', ' . $ilDB->quote('School administration', 'text') . ')'
    );
}
?>
<#101>
<?php
// "Idee oder Problem?": messages of the teachers to the administration (user decision 2026-12-26)
if (!$ilDB->tableExists('xsa_feedback')) {
    $ilDB->createTable('xsa_feedback', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'kind' => ['type' => 'text', 'length' => 20, 'notnull' => true, 'default' => 'idea'],
        'page' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'version' => ['type' => 'text', 'length' => 20, 'notnull' => false],
        'message' => ['type' => 'clob', 'notnull' => false],
        'state' => ['type' => 'text', 'length' => 20, 'notnull' => true, 'default' => 'new'],
        'answer' => ['type' => 'clob', 'notnull' => false],
        'created' => ['type' => 'integer', 'length' => 8, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_feedback', ['id']);
    $ilDB->addIndex('xsa_feedback', ['usr_id'], 'i1');
    $ilDB->addIndex('xsa_feedback', ['state'], 'i2');
    $ilDB->createSequence('xsa_feedback');
}
?>
<#102>
<?php
// The plugin is called "Klassendatenmanager", in English "Class Data Manager" (user decision
// 2026-12-26, replaces "KDM"): the personal calendars get the name in the language of their owner
if ($ilDB->tableExists('xsa_cal_cat')) {
    $set = $ilDB->query("SELECT value FROM settings WHERE module = 'common' AND keyword = 'language'");
    $default = (string) ($ilDB->fetchAssoc($set)['value'] ?? 'en');
    foreach (['=' => 'Klassendatenmanager', '<>' => 'Class Data Manager'] as $operator => $name) {
        $ilDB->manipulate(
            'UPDATE cal_categories SET title = ' . $ilDB->quote($name, 'text')
            . ' WHERE title = ' . $ilDB->quote('KDM', 'text') . ' AND cat_id IN (SELECT c.cat_id FROM xsa_cal_cat c'
            . " LEFT JOIN usr_pref p ON p.usr_id = c.usr_id AND p.keyword = 'language'"
            . ' WHERE COALESCE(p.value, ' . $ilDB->quote($default, 'text') . ') ' . $operator . " 'de')"
        );
    }
}
// one name per language now, no short and long one (these settings were only in 1.7.139)
$ilDB->manipulate("DELETE FROM settings WHERE module = 'xsa_config' AND keyword IN ('plugin_name_short', 'plugin_name_long', 'plugin_name_calendar')");
?>
<#103>
<?php
// Consultation day for several classes (user decision 2026-12-26): the other classes of a day and the consent of their class teachers
if (!$ilDB->tableExists('xsa_tcd_class')) {
    $ilDB->createTable('xsa_tcd_class', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'state' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'asked'],
        'asked_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'asked_at' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'answered_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'answered_at' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_tcd_class', ['entry_id', 'obj_id']);
    $ilDB->addIndex('xsa_tcd_class', ['obj_id'], 'i1');
}
?>
<#104>
<?php
// Where a new object is made (user decision 2026-12-26): a new installation only with the tab of groups,
// an updated one both with the tab and in the repository (nothing stored). The switch is the one of ILIAS.
$set = $ilDB->query("SELECT last_update_version FROM il_plugin WHERE plugin_id = 'xsa'");
if ((string) ($ilDB->fetchAssoc($set)['last_update_version'] ?? '') === '') {
    $ilDB->replace(
        'settings',
        ['module' => ['text', 'common'], 'keyword' => ['text', 'obj_dis_creation_xsa']],
        ['value' => ['clob', '1']]
    );
}
?>
<#105>
<?php
// Automatic deletion of the accounts of companies (user decision 2026-12-26): off after an update from a version
// that did not have it yet, or the first cron run would delete all old accounts and send mails. A stored setting stays.
$set = $ilDB->query("SELECT last_update_version FROM il_plugin WHERE plugin_id = 'xsa'");
$before = (string) ($ilDB->fetchAssoc($set)['last_update_version'] ?? '');
$set = $ilDB->query("SELECT value FROM settings WHERE module = 'xsa_config' AND keyword = 'account_retention_enabled'");
if ($ilDB->numRows($set) === 0 && \SchoolAdministration\Accounts\AccountRetention::isOffAfterUpdateFrom($before)) {
    $ilDB->insert('settings', [
        'module' => ['text', 'xsa_config'],
        'keyword' => ['text', 'account_retention_enabled'],
        'value' => ['clob', '0'],
    ]);
}
?>
<#106>
<?php
// Consultation day for companies or for parents (user decision 2026-12-27): existing days stay for companies
if (!$ilDB->tableColumnExists('xsa_tcd_day', 'audience')) {
    $ilDB->addTableColumn('xsa_tcd_day', 'audience', ['type' => 'text', 'length' => 20, 'notnull' => true, 'default' => 'companies']);
}
?>
<#107>
<?php
// Subjects of the class (user decision 2026-12-27), entered once for all modules
if (!$ilDB->tableColumnExists('xsa_data', 'subjects_json')) {
    $ilDB->addTableColumn('xsa_data', 'subjects_json', ['type' => 'clob', 'notnull' => false]);
}
?>
<#108>
<?php
// Education programme: full-time or vocational school (user decision 2026-12-27); 0 = worked out from the students
if ($ilDB->tableExists('xsa_abs_school_form') && !$ilDB->tableColumnExists('xsa_abs_school_form', 'kind')) {
    $ilDB->addTableColumn('xsa_abs_school_form', 'kind', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0]);
}
?>
<#109>
<?php
// The plugin is called "Schulias" (user decision 2026-12-27): the personal calendars with the old
// default name get the new one; a name set by the school (or by the owner of the calendar) stays
if ($ilDB->tableExists('xsa_cal_cat')) {
    $set = $ilDB->query("SELECT keyword, value FROM settings WHERE module = 'xsa_config' AND keyword IN ('plugin_name_de', 'plugin_name_en', 'plugin_name_calendar')");
    $names = [];
    while ($row = $ilDB->fetchAssoc($set)) {
        $names[$row['keyword']] = trim((string) $row['value']);
    }
    $set = $ilDB->query("SELECT value FROM settings WHERE module = 'common' AND keyword = 'language'");
    $default = (string) ($ilDB->fetchAssoc($set)['value'] ?? 'en');
    $calendars = json_decode($names['plugin_name_calendar'] ?? '', true);
    foreach (['de' => ['=', 'Klassendatenmanager'], 'en' => ['<>', 'Class Data Manager']] as $lang => [$operator, $old]) {
        if (($names['plugin_name_' . $lang] ?? '') !== '') {
            continue;
        }
        $ilDB->manipulate(
            'UPDATE cal_categories SET title = ' . $ilDB->quote('Schulias', 'text')
            . ' WHERE title = ' . $ilDB->quote($old, 'text') . ' AND cat_id IN (SELECT c.cat_id FROM xsa_cal_cat c'
            . " LEFT JOIN usr_pref p ON p.usr_id = c.usr_id AND p.keyword = 'language'"
            . ' WHERE COALESCE(p.value, ' . $ilDB->quote($default, 'text') . ') ' . $operator . " 'de')"
        );
        if (is_array($calendars)) {
            $calendars[$lang] = 'Schulias';
        }
    }
    if (is_array($calendars)) {
        $ilDB->manipulate(
            'UPDATE settings SET value = ' . $ilDB->quote((string) json_encode($calendars), 'text')
            . " WHERE module = 'xsa_config' AND keyword = 'plugin_name_calendar'"
        );
    }
}
?>
<#110>
<?php
// Salutation of a trainer chosen by hand (user decision 2026-12-27): company + trainer as a hash, never the names
if (!$ilDB->tableExists('xsa_trainer_gender')) {
    $ilDB->createTable('xsa_trainer_gender', [
        'name_hash' => ['type' => 'text', 'length' => 40, 'notnull' => true],
        'gender' => ['type' => 'text', 'length' => 8, 'notnull' => true, 'default' => ''],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'changed' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_trainer_gender', ['name_hash']);
}
?>
<#111>
<?php
// Finished letters a teacher files for documentation (user decision 2026-12-27): per student of the class list
if (!$ilDB->tableExists('xsa_letter_file')) {
    $ilDB->createTable('xsa_letter_file', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'rid' => ['type' => 'text', 'length' => 64, 'notnull' => true, 'default' => ''],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => true, 'default' => ''],
        'letter_date' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => ''],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'created_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_letter_file', ['id']);
    $ilDB->addIndex('xsa_letter_file', ['obj_id', 'student_id'], 'i1');
    $ilDB->createSequence('xsa_letter_file');
}
?>
<#112>
<?php
// Module Klassenbuch (user messages 2026-12-27): settings, periods, subject and content per block, mark and remark per student
if (!$ilDB->tableExists('xsa_cb')) {
    $ilDB->createTable('xsa_cb', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'mode' => ['type' => 'text', 'length' => 8, 'notnull' => true, 'default' => 'select'],
        'weekdays' => ['type' => 'text', 'length' => 16, 'notnull' => true, 'default' => '1,2,3,4,5'],
    ]);
    $ilDB->addPrimaryKey('xsa_cb', ['entry_id']);
}
if (!$ilDB->tableExists('xsa_cb_period')) {
    $ilDB->createTable('xsa_cb_period', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'date_from' => ['type' => 'text', 'length' => 10, 'notnull' => true],
        'date_to' => ['type' => 'text', 'length' => 10, 'notnull' => true],
    ]);
    $ilDB->addPrimaryKey('xsa_cb_period', ['entry_id', 'date_from', 'date_to']);
}
if (!$ilDB->tableExists('xsa_cb_lesson')) {
    $ilDB->createTable('xsa_cb_lesson', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'day' => ['type' => 'text', 'length' => 10, 'notnull' => true],
        'block' => ['type' => 'text', 'length' => 8, 'notnull' => true],
        'subject' => ['type' => 'text', 'length' => 100, 'notnull' => false],
        'content' => ['type' => 'text', 'length' => 1000, 'notnull' => false],
        'changed' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'changed_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_cb_lesson', ['entry_id', 'day', 'block']);
}
if (!$ilDB->tableExists('xsa_cb_mark')) {
    $ilDB->createTable('xsa_cb_mark', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'day' => ['type' => 'text', 'length' => 10, 'notnull' => true],
        'block' => ['type' => 'text', 'length' => 8, 'notnull' => true],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'mark' => ['type' => 'text', 'length' => 4, 'notnull' => false],
        'minutes' => ['type' => 'integer', 'length' => 2, 'notnull' => true, 'default' => 0],
        'note' => ['type' => 'text', 'length' => 1000, 'notnull' => false],
        'changed' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'changed_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_cb_mark', ['entry_id', 'day', 'block', 'student_id']);
}
?>
<#113>
<?php
// Klassenbuch (user decision 2026-12-27): entries are saved at once, an hour counts once it is closed; so far only complete hours were stored
if (!$ilDB->tableExists('xsa_cb_done')) {
    $ilDB->createTable('xsa_cb_done', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'day' => ['type' => 'text', 'length' => 10, 'notnull' => true],
        'block' => ['type' => 'text', 'length' => 8, 'notnull' => true],
        'closed' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'closed_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_cb_done', ['entry_id', 'day', 'block']);
    $ilDB->manipulate("INSERT INTO xsa_cb_done (entry_id, day, block, closed, closed_by)"
        . " SELECT entry_id, day, block, MAX(changed), MAX(changed_by) FROM xsa_cb_mark WHERE mark IS NOT NULL AND mark <> '' GROUP BY entry_id, day, block");
}
?>
<#114>
<?php
// Klassenbuch (user message 2026-12-27): who made the entries of an hour (also of an open one: closed = 0), and what was changed later
if (!$ilDB->tableColumnExists('xsa_cb_done', 'entered')) {
    $ilDB->addTableColumn('xsa_cb_done', 'entered', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
    $ilDB->addTableColumn('xsa_cb_done', 'entered_by', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
    $ilDB->manipulate('UPDATE xsa_cb_done SET entered = closed, entered_by = closed_by');
    $ilDB->manipulate('INSERT INTO xsa_cb_done (entry_id, day, block, closed, closed_by, entered, entered_by)'
        . ' SELECT m.entry_id, m.day, m.block, 0, 0, MIN(m.changed), MIN(m.changed_by) FROM xsa_cb_mark m'
        . ' LEFT JOIN xsa_cb_done d ON d.entry_id = m.entry_id AND d.day = m.day AND d.block = m.block WHERE d.entry_id IS NULL GROUP BY m.entry_id, m.day, m.block');
}
if (!$ilDB->tableExists('xsa_cb_log')) {
    $ilDB->createTable('xsa_cb_log', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'day' => ['type' => 'text', 'length' => 10, 'notnull' => true],
        'block' => ['type' => 'text', 'length' => 8, 'notnull' => true],
        'student_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'field' => ['type' => 'text', 'length' => 8, 'notnull' => true],
        'old_value' => ['type' => 'text', 'length' => 1000, 'notnull' => false],
        'new_value' => ['type' => 'text', 'length' => 1000, 'notnull' => false],
        'changed' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'changed_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_cb_log', ['id']);
    $ilDB->createSequence('xsa_cb_log');
    $ilDB->addIndex('xsa_cb_log', ['entry_id', 'day'], 'i1');
}
?>
<#115>
<?php
// Klassenbuch (user message 2026-12-27): a late arrival can be excused too, it stays "V" with its minutes
if (!$ilDB->tableColumnExists('xsa_cb_mark', 'excuse')) {
    $ilDB->addTableColumn('xsa_cb_mark', 'excuse', ['type' => 'text', 'length' => 1, 'notnull' => false]);
}
?>
<#116>
<?php
// Klassenbuch (user messages 2026-12-27): when somebody got the last backup, by mail and by download
if (!$ilDB->tableExists('xsa_cb_backup')) {
    $ilDB->createTable('xsa_cb_backup', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'user_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'sent' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'saved' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_cb_backup', ['entry_id', 'user_id']);
}
?>
<#117>
<?php
// Klassenbuch (user messages 2026-12-27): a task with its date, and material (references to ILIAS objects) per hour
if (!$ilDB->tableColumnExists('xsa_cb_lesson', 'task')) {
    $ilDB->addTableColumn('xsa_cb_lesson', 'task', ['type' => 'text', 'length' => 1000, 'notnull' => false]);
    $ilDB->addTableColumn('xsa_cb_lesson', 'due', ['type' => 'text', 'length' => 10, 'notnull' => false]);
}
if (!$ilDB->tableColumnExists('xsa_cb', 'folder_ref')) {
    $ilDB->addTableColumn('xsa_cb', 'folder_ref', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
if (!$ilDB->tableExists('xsa_cb_material')) {
    $ilDB->createTable('xsa_cb_material', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'day' => ['type' => 'text', 'length' => 10, 'notnull' => true],
        'block' => ['type' => 'text', 'length' => 8, 'notnull' => true],
        'ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'title' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'changed' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'changed_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_cb_material', ['id']);
    $ilDB->createSequence('xsa_cb_material');
    $ilDB->addIndex('xsa_cb_material', ['entry_id', 'day'], 'i1');
}
?>
<#118>
<?php
// Klassenbuch (user messages 2026-12-27): closing an hour writes a news item and a task (exercise) into the ILIAS group
if (!$ilDB->tableColumnExists('xsa_cb', 'share')) {
    $ilDB->addTableColumn('xsa_cb', 'share', ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1]);
    $ilDB->addTableColumn('xsa_cb', 'exc_ref', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
if (!$ilDB->tableExists('xsa_cb_shared')) {
    $ilDB->createTable('xsa_cb_shared', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'day' => ['type' => 'text', 'length' => 10, 'notnull' => true],
        'block' => ['type' => 'text', 'length' => 8, 'notnull' => true],
        'news_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'ass_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'hash' => ['type' => 'text', 'length' => 32, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_cb_shared', ['entry_id', 'day', 'block']);
    $ilDB->addIndex('xsa_cb_shared', ['ass_id'], 'i1');
}
?>

<#119>
<?php
// Klassenbuch (user messages 2026-12-27): the task of an hour can be an assignment of an existing ILIAS exercise
if (!$ilDB->tableColumnExists('xsa_cb_lesson', 'ass_id')) {
    $ilDB->addTableColumn('xsa_cb_lesson', 'ass_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
    $ilDB->addTableColumn('xsa_cb_lesson', 'exc_ref', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
?>

<#120>
<?php
// Klassenbuch (user messages 2026-12-27): the timetable of the class, only for proposals
if (!$ilDB->tableExists('xsa_cb_plan')) {
    $ilDB->createTable('xsa_cb_plan', [
        'entry_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'plan' => ['type' => 'clob', 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xsa_cb_plan', ['entry_id']);
}
?>

<#121>
<?php
// Klassenbuch (user message 2026-12-28): material can be one page of a learning module or wiki
if (!$ilDB->tableColumnExists('xsa_cb_material', 'sub_id')) {
    $ilDB->addTableColumn('xsa_cb_material', 'sub_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
}
?>

<#122>
<?php
// To-dos (user message 2026-12-29): given by a teacher to a group or course, each one an assignment of an ILIAS exercise
if (!$ilDB->tableExists('xsa_todo')) {
    $ilDB->createTable('xsa_todo', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'grp_ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'title' => ['type' => 'text', 'length' => 200, 'notnull' => false],
        'due' => ['type' => 'text', 'length' => 10, 'notnull' => false],
        'ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'sub_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'ref_title' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'ass_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'own' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 1],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'created_by' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xsa_todo', ['id']);
    $ilDB->createSequence('xsa_todo');
    $ilDB->addIndex('xsa_todo', ['grp_ref_id'], 'i1');
    $ilDB->addIndex('xsa_todo', ['ass_id'], 'i2');
}
if (!$ilDB->tableExists('xsa_todo_exc')) {
    $ilDB->createTable('xsa_todo_exc', [
        'grp_ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'exc_ref' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
    ]);
    $ilDB->addPrimaryKey('xsa_todo_exc', ['grp_ref_id']);
}
?>

<#123>
<?php
// To-dos (user messages 2026-12-29): for one person (only in the plugin), and a mail the day before; the ones given before get none
foreach (['usr_id' => 4, 'done' => 4, 'remind' => 1, 'reminded' => 4] as $column => $length) {
    if (!$ilDB->tableColumnExists('xsa_todo', $column)) {
        $ilDB->addTableColumn('xsa_todo', $column, ['type' => 'integer', 'length' => $length, 'notnull' => true, 'default' => 0]);
    }
}
if (!$ilDB->indexExistsByFields('xsa_todo', ['usr_id'])) {
    $ilDB->addIndex('xsa_todo', ['usr_id'], 'i3');
}
?>

<#124>
<?php
// "Feedback" for the whole of ILIAS (user messages 2026-12-29): what a message is about; the ones written before are about the plugin
if (!$ilDB->tableColumnExists('xsa_feedback', 'area')) {
    $ilDB->addTableColumn('xsa_feedback', 'area', ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'plugin']);
}
?>
