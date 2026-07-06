<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Process time adjustments submitted from view.php.
 *
 * Handles three actions:
 *   process   — apply add_time[] values for one or more users
 *   undo_user — revert all active adjustments for a single user
 *   undo_all  — revert all active adjustments for the whole course
 *
 * @package    local_addtimer
 * @copyright  2026 Awakelab
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_addtimer\local\adjustment_manager;
use local_addtimer\local\data_manager;

// -----------------------------------------------------------------------
// Parameters.
// -----------------------------------------------------------------------
$courseid = required_param('courseid', PARAM_INT);
$action   = optional_param('action', 'process', PARAM_ALPHAEXT);
$userid   = optional_param('userid', 0, PARAM_INT);

// -----------------------------------------------------------------------
// Auth + access.
// -----------------------------------------------------------------------
$course  = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
$context = context_course::instance($course->id);

require_login($course);
require_sesskey();

$syscontext = context_system::instance();
if (!has_capability('local/addtimer:viewreport', $context) &&
    !has_capability('local/addtimer:viewall', $syscontext)) {
    throw new moodle_exception('error_nopermission', 'local_addtimer');
}

// -----------------------------------------------------------------------
// Dispatch.
// -----------------------------------------------------------------------
if ($action === 'process') {

    $add_times = optional_param_array('add_time', [], PARAM_RAW);

    foreach ($add_times as $uid => $value) {
        $uid = (int)$uid;
        if ($uid <= 0) {
            continue;
        }
        // Accept formats like "2h 30m", "2h30m", "0h 45m".
        if (!preg_match('/(\d+)h\s*(\d+)m/', (string)$value, $m)) {
            continue;
        }
        $secs = (int)$m[1] * 3600 + (int)$m[2] * 60;
        if ($secs <= 0) {
            continue;
        }
        adjustment_manager::process_user_adjustment($courseid, $uid, $secs, $USER->id);
        // Sincronizar caché del informe global (opcional — nunca bloquea el proceso).
        try { data_manager::sync_to_cache($courseid, $uid); } catch (\Throwable $e) {}
    }

    redirect(
        new moodle_url('/local/addtimer/view.php', ['courseid' => $courseid]),
        get_string('adjustment_processed', 'local_addtimer'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );

} else if ($action === 'undo_user' && $userid > 0) {

    adjustment_manager::undo_user_adjustments($courseid, $userid);
    try { data_manager::sync_to_cache($courseid, $userid); } catch (\Throwable $e) {}

    redirect(
        new moodle_url('/local/addtimer/view.php', ['courseid' => $courseid]),
        get_string('adjustment_undone', 'local_addtimer'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );


} else if ($action === 'cleanup' && is_siteadmin()) {

    // Delete all synthetic logstore events for this course and reset adjustments.
    $ids = $DB->get_fieldset_sql(
        "SELECT id FROM {logstore_standard_log} WHERE courseid = :c AND other = :o",
        ['c' => $courseid, 'o' => '{"synthetic":1}']
    );
    if ($ids) {
        list($in, $inparams) = $DB->get_in_or_equal($ids);
        $DB->execute("DELETE FROM {logstore_standard_log} WHERE id $in", $inparams);
    }
    $DB->execute(
        "UPDATE {local_addtimer_adjustments} SET undone = 1, timeundone = :now WHERE courseid = :c AND undone = 0",
        ['now' => time(), 'c' => $courseid]
    );

    redirect(
        new moodle_url('/local/addtimer/view.php', ['courseid' => $courseid]),
        get_string('cleanup_complete', 'local_addtimer', count($ids ?? [])),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );

} else if ($action === 'undo_all') {

    adjustment_manager::undo_all_adjustments($courseid);
    try { data_manager::sync_to_cache($courseid, 0); } catch (\Throwable $e) {}

    redirect(
        new moodle_url('/local/addtimer/view.php', ['courseid' => $courseid]),
        get_string('adjustment_undone', 'local_addtimer'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );

}

// Fallback redirect.
redirect(new moodle_url('/local/addtimer/view.php', ['courseid' => $courseid]));
