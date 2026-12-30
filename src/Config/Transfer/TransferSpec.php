<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Transfer;

/**
 * What "Einstellungen sichern" takes along (user decision 2026-12-17):
 * only settings of the plugin administration, never data of objects
 * (students, classes, entries, accounts, grades). Tables in the order of
 * import (a table refers only to tables above it). Ids are renumbered on
 * import; a row is recognised by its key (e.g. the name).
 *
 * section: general | lists | texts | files | contacts
 * id:      own id column (sequence), null if none
 * key:     columns that recognise the row (refs already mapped); procedure
 *          steps by their title, never by their position (procedures point to them)
 * where:   only these rows (e.g. the school formats, not personal ones)
 * ref:     column => table it points to (id of that table)
 * jsonRef: column => table (JSON list of ids)
 * user:    columns with a user id (exported as login)
 * owner:   columns set to the importing person
 * reset:   column => value on import (e.g. link to an ILIAS file)
 * file:    [rid column, file name column or null]
 */
final class TransferSpec
{
    public const SECTIONS = ['general', 'lists', 'texts', 'files', 'contacts'];

    /** Settings that are internal, no longer used or carried over by name (SettingsPackage::exportPlaces()). Every school confirms the contract for the help chat itself and switches it on there, and chooses who is told about new messages. */
    public const SKIP_SETTINGS = ['abs_profile_seeded', 'grd_seeded', 'grd_default_template', 'create_containers', 'event_school_ref', 'class_folder_ref', 'todo_area_ref', 'helpchat_manual_ref', 'helpchat_contract', 'helpchat_on', 'class_tab', 'event_school_cal', 'plugin_name_calendar', 'cb_due_since', 'uninstall_until', 'feedback_notify', 'feedback_notified_id'];

    /** Beginnings of settings that belong to one day of the Sprechtag: their numbers mean another day on another server. */
    private const SKIP_PREFIXES = ['tcd_acc_stale_'];

    public static function skips(string $key): bool
    {
        foreach (self::SKIP_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        return in_array($key, self::SKIP_SETTINGS, true);
    }

    /** @return list<array{table: string, section: string, id: ?string, key: list<string>, where?: string, ref?: array<string, string>, jsonRef?: array<string, string>, user?: list<string>, owner?: list<string>, reset?: array<string, int|string>, file?: array{0: string, 1: ?string}}> */
    public static function tables(): array
    {
        $texts = [];
        foreach (['xsa_abs_text_block', 'xsa_grd_text_block', 'xsa_pr_text_block', 'xsa_poll_text', 'xsa_sbm_text'] as $table) {
            $texts[] = ['table' => $table, 'section' => 'texts', 'id' => null, 'key' => ['block_key']];
        }
        return [
            ['table' => 'xsa_map_pattern', 'section' => 'lists', 'id' => 'id', 'key' => ['module', 'title'], 'where' => 'school = 1', 'owner' => ['owner']],
            ['table' => 'xsa_grd_scale', 'section' => 'lists', 'id' => 'id', 'key' => ['title']],
            [
                'table' => 'xsa_letter_template', 'section' => 'files', 'id' => 'id', 'key' => ['module', 'title'],
                'owner' => ['owner'], 'reset' => ['src_ref_id' => 0, 'src_version' => 0], 'file' => ['rid', 'file_name'],
            ],
            [
                'table' => 'xsa_abs_school_form', 'section' => 'lists', 'id' => 'id', 'key' => ['title'],
                'ref' => ['profile_id' => 'xsa_map_pattern', 'scale_id' => 'xsa_grd_scale'],
            ],
            [
                'table' => 'xsa_abs_stage', 'section' => 'lists', 'id' => 'id', 'key' => ['form_id', 'age_group', 'title'],
                'ref' => ['form_id' => 'xsa_abs_school_form', 'template_id' => 'xsa_letter_template'],
            ],
            ['table' => 'xsa_abs_stage_field', 'section' => 'lists', 'id' => null, 'key' => ['stage_id', 'field_name'], 'ref' => ['stage_id' => 'xsa_abs_stage']],
            ['table' => 'xsa_pr_level', 'section' => 'lists', 'id' => 'id', 'key' => ['track_id', 'code'], 'ref' => ['track_id' => 'xsa_abs_school_form']],
            ['table' => 'xsa_pr_track_text', 'section' => 'lists', 'id' => null, 'key' => ['track_id', 'text_key'], 'ref' => ['track_id' => 'xsa_abs_school_form']],
            [
                'table' => 'xsa_pr_template', 'section' => 'lists', 'id' => null, 'key' => ['track_id', 'grp'],
                'ref' => ['track_id' => 'xsa_abs_school_form', 'template_id' => 'xsa_letter_template'],
            ],
            ['table' => 'xsa_pr_field', 'section' => 'lists', 'id' => null, 'key' => ['track_id', 'grp', 'field_name'], 'ref' => ['track_id' => 'xsa_abs_school_form']],
            ...$texts,
            ['table' => 'xsa_sbm_sheet', 'section' => 'files', 'id' => 'id', 'key' => ['title'], 'file' => ['file_rid', null]],
            [
                'table' => 'xsa_abs_contact', 'section' => 'contacts', 'id' => 'id', 'key' => ['full_name'],
                'user' => ['usr_id'], 'jsonRef' => ['forms' => 'xsa_abs_school_form'],
            ],
        ];
    }
}
