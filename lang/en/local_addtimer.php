<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * English language strings for local_addtimer.
 *
 * @package    local_addtimer
 * @copyright  2026 Awakelab
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Plugin.
$string['pluginname']           = 'Student Tracking';

// Main page.
$string['selectcourse']         = 'Select course';
$string['selectcourse_help']    = 'Select a course to view the attendance and time report for participants.';
$string['viewreport']           = 'View report';
$string['nocourses']            = 'No courses available.';

// Table.
$string['reporttitle']          = 'Student Tracking';
$string['col_firstname']        = 'First name';
$string['col_lastname']         = 'Last name';
$string['col_attendance']       = 'Attendance';
$string['col_accumulated_time'] = 'Accumulated time';
$string['col_course_duration']  = 'Course duration';
$string['col_remaining_time']   = 'Remaining time (75%)';
$string['col_add_time']         = 'Add time';
$string['noenrolled']           = 'No participants enrolled in this course.';
$string['attendance_days']      = '{$a} days';
$string['time_hours']           = '{$a}h';
$string['time_format']          = '{$a->hours}h {$a->minutes}m';
$string['completed']            = 'Completed';
$string['exceeded']             = 'Exceeded';

// Navigation.
$string['backtocourses']        = '← Back to courses';

// Capabilities.
$string['addtimer:viewreport']  = 'View attendance and time report';
$string['addtimer:viewall']     = 'View report for all courses';

// Errors.
$string['error_nocourse']       = 'Course not found.';
$string['error_nopermission']   = 'You do not have permission to view this report.';
$string['error_nodependency']   = 'The block_configurable_reports plugin is not installed or active.';

// Adjustment actions.
$string['process_adjustment']  = 'Process Adjustment';
$string['undo_user']           = 'Undo';
$string['undo_all']            = 'Undo all';
$string['adjustment_processed'] = 'Adjustment processed successfully.';
$string['adjustment_undone']   = 'Adjustment reverted successfully.';
$string['col_undo_btn']        = 'Undo';

// Attendance fallback strings.
$string['no_sessions_defined'] = 'No sessions defined';

// Split real/corrected columns.
$string['col_attendance_real']           = 'Real Attendance';
$string['col_attendance_corrected']      = 'Corrected Attendance';
$string['col_accumulated_time_real']     = 'Real Accumulated Time';
$string['col_accumulated_time_corrected'] = 'Corrected Accumulated Time';
$string['days']                          = 'days';

// Duration labels and cleanup.
$string['course_duration_label']         = 'Course duration: ';
$string['required_75_label']             = '75% required: ';
$string['no_duration_warning']           = 'This course has no duration configured. Fill in the "Hours" field in the course settings.';
$string['cleanup_complete']              = 'Cleanup complete: {$a} synthetic events deleted.';
$string['logstore_fallback_warning']    = 'The global report (block_configurable_reports) has no data for this course. Accumulated time is being calculated directly from the Moodle logstore. Values may differ from the global report until it processes this course.';
