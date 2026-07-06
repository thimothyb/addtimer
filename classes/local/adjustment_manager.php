<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Adjustment manager: inserts synthetic logstore events to add time to users.
 *
 * Algorithm:
 *   1. Fill spare capacity on existing activity days (up to MAX_SECONDS_PER_DAY each).
 *   2. Expand those same days with a second window at 14:00 UTC.
 *   3. Add module events on the same active days at 07:00 UTC.
 *   4-6. Fall back to idle days using SCORM, other module types, and course_viewed events.
 *   All inserted events are recorded in {local_addtimer_adjustments} for undo support.
 *
 * @package    local_addtimer
 * @copyright  2026 Awakelab
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_addtimer\local;

defined('MOODLE_INTERNAL') || die();

use context_course;

/**
 * Manages time adjustments for users in a course.
 */
class adjustment_manager {

    /** Maximum gap between consecutive events to count as session time (4 hours). */
    const SESSION_LIMIT = 14400;

    /** Maximum synthetic seconds that can be added per day (8 hours). */
    const MAX_SECONDS_PER_DAY = 28800;

    // -----------------------------------------------------------------------
    // PUBLIC API
    // -----------------------------------------------------------------------

    /**
     * Process a time adjustment for a single user.
     *
     * Inserts synthetic log events so that the session-gap algorithm accumulates
     * exactly $seconds_to_add more seconds for the user in this course.
     *
     * @param int $courseid
     * @param int $userid
     * @param int $seconds_to_add
     * @param int $createdby  userid of the admin performing the adjustment
     * @return int  ID of the new {local_addtimer_adjustments} record, or 0 on no-op
     */
    public static function process_user_adjustment(int $courseid, int $userid, int $seconds_to_add, int $createdby): int {
        global $DB;

        if ($seconds_to_add <= 0) {
            return 0;
        }

        $context   = context_course::instance($courseid);
        $contextid = $context->id;

        // Limpiar eventos sintéticos anteriores de este usuario en este curso
        // para que cada procesamiento sea idempotente.
        $old_ids = $DB->get_fieldset_sql(
            "SELECT id FROM {logstore_standard_log} WHERE courseid = :c AND userid = :u AND other = :o",
            ['c' => $courseid, 'u' => $userid, 'o' => '{"synthetic":1}']
        );
        if ($old_ids) {
            list($in, $inparams) = $DB->get_in_or_equal($old_ids);
            $DB->execute("DELETE FROM {logstore_standard_log} WHERE id $in", $inparams);
        }
        // Marcar ajustes anteriores como deshechos.
        $DB->execute(
            "UPDATE {local_addtimer_adjustments} SET undone = 1, timeundone = :now
              WHERE courseid = :c AND userid = :u AND undone = 0",
            ['now' => time(), 'c' => $courseid, 'u' => $userid]
        );

        // Calcular baseline (sin sintéticos) y target redondeado al minuto.
        // Así el loop de reintentos sabe exactamente cuándo parar.
        $baseline_map     = self::get_day_time_map($courseid, $userid);
        $baseline_seconds = (int)array_sum($baseline_map);
        $target_seconds   = (int)ceil(($baseline_seconds + $seconds_to_add) / 60) * 60;

        $log_ids     = [];
        $max_retries = 3;

        // Módulos se resuelven una sola vez fuera del loop (son constantes del curso).
        $any_module   = self::find_course_module($courseid, 'scorm')
                     ?? self::find_course_module($courseid, 'resource')
                     ?? self::find_course_module($courseid, 'url')
                     ?? self::find_course_module($courseid, 'page')
                     ?? self::find_course_module($courseid, 'forum')
                     ?? self::find_course_module($courseid);
        $scorm_module = self::find_course_module($courseid, 'scorm');
        $other_module = self::find_course_module($courseid, 'page')
                     ?? self::find_course_module($courseid, 'resource')
                     ?? self::find_course_module($courseid, 'forum')
                     ?? self::find_course_module($courseid, 'lesson')
                     ?? self::find_course_module($courseid, 'quiz');

        for ($retry = 0; $retry <= $max_retries; $retry++) {
            // Recalcular tiempo real acumulado (incluye sintéticos ya insertados).
            $current_map   = self::get_day_time_map($courseid, $userid);
            $current_total = (int)array_sum($current_map);
            $remaining     = max(0, $target_seconds - (int)ceil($current_total / 60) * 60);

            if ($remaining <= 0) {
                break; // ¡Target alcanzado!
            }

            // Map de días con actividad, orden descendente.
            $day_map = $current_map;
            krsort($day_map);

            $ids_before = count($log_ids);

            // Todos los timestamps de eventos reales por día (sin sintéticos).
            // Se usa para garantizar que ningún slot sintético solape con
            // CUALQUIER evento real, no solo el primero/último.
            $real_ts_per_day = self::get_real_event_timestamps_per_day($courseid, $userid);

            // ------------------------------------------------------------------
            // PASS 1 — Ampliar ventanas existentes.
            // Inserta justo después del último evento real de cada día activo.
            // El algoritmo de sesión lo contará como continuación natural.
            // ------------------------------------------------------------------
            foreach ($day_map as $daybucket => $current_secs) {
                if ($remaining <= 0) break;
                $available   = self::MAX_SECONDS_PER_DAY - $current_secs;
                if ($available <= 0) continue;
                $day_ts = $real_ts_per_day[$daybucket] ?? [];
                if (empty($day_ts)) continue; // sin eventos reales, no hay ventana que ampliar
                $last_real  = max($day_ts);
                $slot_start = $last_real + 30;
                // No cruzar medianoche (siguiente daybucket).
                $day_end        = ($daybucket + 1) * 86400;
                $max_before_eod = max(0, $day_end - $slot_start - 1);
                if ($max_before_eod <= 0) continue;
                $to_add  = min($remaining, $available, $max_before_eod);
                $ids     = self::insert_events_for_duration($courseid, $userid, $contextid, $slot_start, $to_add);
                $log_ids = array_merge($log_ids, $ids);
                $remaining -= $to_add;
            }

            // ------------------------------------------------------------------
            // PASS 2 — Nueva actividad en día activo (slot seguro dinámico).
            // Prueba candidatos UTC y toma el primero que esté a más de
            // SESSION_LIMIT de TODOS los eventos reales del día.
            // ------------------------------------------------------------------
            if ($remaining > 0 && $any_module) {
                $candidate_offsets = [1800, 3600, 7200, 10800, 14400, 18000, 79200, 82800, 75600, 25200];
                foreach ($day_map as $daybucket => $current_secs) {
                    if ($remaining <= 0) break;
                    $day_ts  = $real_ts_per_day[$daybucket] ?? [];
                    $day_end = ($daybucket + 1) * 86400;
                    $slot_start = null;
                    $to_add     = 0;
                    foreach ($candidate_offsets as $offset) {
                        $candidate      = ($daybucket * 86400) + $offset;
                        $max_before_eod = max(0, $day_end - $candidate - 1);
                        if ($max_before_eod <= 0) continue;
                        $candidate_add = min($remaining, self::MAX_SECONDS_PER_DAY, $max_before_eod);
                        if (self::is_safe_synthetic_slot($candidate, $candidate_add, $day_ts)) {
                            $slot_start = $candidate;
                            $to_add     = $candidate_add;
                            break;
                        }
                    }
                    if ($slot_start === null || $to_add <= 0) continue;
                    $ids       = self::insert_events_for_duration($courseid, $userid, $any_module->contextid, $slot_start, $to_add, $any_module->modname, (int)$any_module->cmid, (int)$any_module->instance);
                    $log_ids   = array_merge($log_ids, $ids);
                    $remaining -= $to_add;
                }
            }

            // Idle days para passes 3-5 (días sin ninguna actividad real).
            $idle_days = $remaining > 0 ? self::get_available_days($courseid, $userid, 120) : [];

            // ------------------------------------------------------------------
            // PASS 3 — SCORM en día idle (01:00 UTC).
            // Día sin actividad real → no hay riesgo de solapamiento.
            // ------------------------------------------------------------------
            if ($remaining > 0 && $scorm_module) {
                foreach ($idle_days as $daybucket) {
                    if ($remaining <= 0) break;
                    $to_add  = min($remaining, self::MAX_SECONDS_PER_DAY);
                    $ids     = self::insert_events_for_duration($courseid, $userid, $scorm_module->contextid, ($daybucket * 86400) + 3600, $to_add, 'scorm', (int)$scorm_module->cmid, (int)$scorm_module->instance);
                    $log_ids = array_merge($log_ids, $ids);
                    $remaining -= $to_add;
                }
            }

            // ------------------------------------------------------------------
            // PASS 4 — Otro tipo de módulo en día idle (03:00 UTC).
            // ------------------------------------------------------------------
            if ($remaining > 0 && $other_module) {
                foreach ($idle_days as $daybucket) {
                    if ($remaining <= 0) break;
                    $to_add  = min($remaining, self::MAX_SECONDS_PER_DAY);
                    $ids     = self::insert_events_for_duration($courseid, $userid, $other_module->contextid, ($daybucket * 86400) + 10800, $to_add, $other_module->modname, (int)$other_module->cmid, (int)$other_module->instance);
                    $log_ids = array_merge($log_ids, $ids);
                    $remaining -= $to_add;
                }
            }

            // ------------------------------------------------------------------
            // PASS 5 — Fallback: course_viewed en día idle (05:00 UTC).
            // ------------------------------------------------------------------
            if ($remaining > 0) {
                foreach ($idle_days as $daybucket) {
                    if ($remaining <= 0) break;
                    $to_add  = min($remaining, self::MAX_SECONDS_PER_DAY);
                    $ids     = self::insert_events_for_duration($courseid, $userid, $contextid, ($daybucket * 86400) + 18000, $to_add);
                    $log_ids = array_merge($log_ids, $ids);
                    $remaining -= $to_add;
                }
            }

            // Si ningún pass pudo insertar nada, no tiene sentido seguir.
            if (count($log_ids) === $ids_before) {
                break;
            }
        }

        // --- Record the adjustment ---
        $record = (object)[
            'courseid'      => $courseid,
            'userid'        => $userid,
            'seconds_added' => $seconds_to_add,
            'timecreated'   => time(),
            'createdby'     => $createdby,
            'log_ids'       => json_encode($log_ids),
            'undone'        => 0,
            'timeundone'    => null,
        ];

        return (int)$DB->insert_record('local_addtimer_adjustments', $record);
    }

    /**
     * Undo all active adjustments for a specific user in a course.
     *
     * Deletes the synthetic log events and marks the adjustment records as undone.
     *
     * @param int $courseid
     * @param int $userid
     * @return bool
     */
    public static function undo_user_adjustments(int $courseid, int $userid): bool {
        global $DB;

        $records = $DB->get_records('local_addtimer_adjustments', [
            'courseid' => $courseid,
            'userid'   => $userid,
            'undone'   => 0,
        ]);

        return self::undo_records($records);
    }

    /**
     * Undo all active adjustments for every user in a course.
     *
     * @param int $courseid
     * @return bool
     */
    public static function undo_all_adjustments(int $courseid): bool {
        global $DB;

        $records = $DB->get_records('local_addtimer_adjustments', [
            'courseid' => $courseid,
            'undone'   => 0,
        ]);

        return self::undo_records($records);
    }

    /**
     * Returns a map of [userid => total_seconds_added] for active (not undone) adjustments.
     *
     * @param int $courseid
     * @return array<int,int>  userid => total seconds added
     */
    public static function get_active_adjustments_map(int $courseid): array {
        global $DB;

        $sql = "SELECT userid, SUM(seconds_added) AS total_seconds
                  FROM {local_addtimer_adjustments}
                 WHERE courseid = :courseid
                   AND undone   = 0
              GROUP BY userid";

        $records = $DB->get_records_sql($sql, ['courseid' => $courseid]);

        $map = [];
        foreach ($records as $r) {
            $map[(int)$r->userid] = (int)$r->total_seconds;
        }
        return $map;
    }

    // -----------------------------------------------------------------------
    // PRIVATE HELPERS
    // -----------------------------------------------------------------------

    /**
     * Undo a set of adjustment records (delete log events, mark undone).
     *
     * @param array $records  Array of {local_addtimer_adjustments} record objects.
     * @return bool
     */
    private static function undo_records(array $records): bool {
        global $DB;

        $now = time();

        foreach ($records as $record) {
            // Decode log IDs and delete synthetic events.
            $ids = json_decode($record->log_ids ?? '[]', true);
            if (!empty($ids) && is_array($ids)) {
                // Filter to valid integers.
                $ids = array_filter(array_map('intval', $ids));
                if (!empty($ids)) {
                    $DB->delete_records_list('logstore_standard_log', 'id', $ids);
                }
            }

            // Mark adjustment as undone.
            $DB->update_record('local_addtimer_adjustments', (object)[
                'id'         => $record->id,
                'undone'     => 1,
                'timeundone' => $now,
            ]);
        }

        return true;
    }

    /**
     * Compute [daybucket => seconds_accumulated] for a user in a course.
     *
     * Uses the same SQL event filter as data_manager::compute_time_from_logstore()
     * so the numbers match what the report shows.
     *
     * @param int $courseid
     * @param int $userid
     * @return array<int,int>  daybucket => seconds
     */
    private static function get_day_time_map(int $courseid, int $userid): array {
        global $DB;

        $sql = "SELECT l.id,
                       l.timecreated,
                       FLOOR(l.timecreated / 86400) AS daybucket
                  FROM {logstore_standard_log} l
                 WHERE l.courseid = :courseid
                   AND l.userid   = :userid
                   AND (
                       (
                           l.contextlevel = :ctx_course
                           AND l.target   = :target_course
                           AND l.action   = :action_viewed_course
                       )
                       OR
                       (
                           l.contextlevel = :ctx_module
                           AND l.component LIKE :comp_mod
                           AND (
                               l.action = :action_viewed_mod
                               OR l.crud = :crud_r
                               OR l.crud = :crud_c
                               OR l.crud = :crud_u
                           )
                       )
                   )
              ORDER BY l.timecreated ASC, l.id ASC";

        $params = [
            'courseid'             => $courseid,
            'userid'               => $userid,
            'ctx_course'           => CONTEXT_COURSE,
            'ctx_module'           => CONTEXT_MODULE,
            'target_course'        => 'course',
            'action_viewed_course' => 'viewed',
            'action_viewed_mod'    => 'viewed',
            'comp_mod'             => 'mod\_%',
            'crud_r'               => 'r',
            'crud_c'               => 'c',
            'crud_u'               => 'u',
        ];

        // Sin filtro de fechas: coherente con data_manager::compute_time_from_logstore.
        $rs = $DB->get_recordset_sql($sql, $params);

        $day_map        = [];  // [daybucket => seconds]
        $prev_daybucket = null;
        $prev_time      = null;

        foreach ($rs as $log) {
            $daybucket = (int)$log->daybucket;
            $curtime   = (int)$log->timecreated;

            if (!isset($day_map[$daybucket])) {
                $day_map[$daybucket] = 0;
            }

            if ($prev_daybucket === $daybucket && $prev_time !== null) {
                $delta = $curtime - $prev_time;
                if ($delta > 0 && $delta <= self::SESSION_LIMIT) {
                    $day_map[$daybucket] += $delta;
                }
            }

            $prev_daybucket = $daybucket;
            $prev_time      = $curtime;
        }

        $rs->close();

        return $day_map;
    }

    /**
     * Return the last log event for a user on a given day bucket.
     *
     * @param int $courseid
     * @param int $userid
     * @param int $daybucket  FLOOR(timecreated / 86400)
     * @return object|null
     */
    private static function get_last_event_of_day(int $courseid, int $userid, int $daybucket): ?object {
        global $DB;

        $day_start = $daybucket * 86400;
        $day_end   = $day_start + 86400;

        $sql = "SELECT l.id, l.timecreated
                  FROM {logstore_standard_log} l
                 WHERE l.courseid    = :courseid
                   AND l.userid      = :userid
                   AND l.timecreated >= :day_start
                   AND l.timecreated <  :day_end
                   AND (
                       (
                           l.contextlevel = :ctx_course
                           AND l.target   = :target_course
                           AND l.action   = :action_viewed_course
                       )
                       OR
                       (
                           l.contextlevel = :ctx_module
                           AND l.component LIKE :comp_mod
                           AND (
                               l.action = :action_viewed_mod
                               OR l.crud = :crud_r
                               OR l.crud = :crud_c
                               OR l.crud = :crud_u
                           )
                       )
                   )
              ORDER BY l.timecreated DESC, l.id DESC
                 LIMIT 1";

        $params = [
            'courseid'             => $courseid,
            'userid'               => $userid,
            'day_start'            => $day_start,
            'day_end'              => $day_end,
            'ctx_course'           => CONTEXT_COURSE,
            'ctx_module'           => CONTEXT_MODULE,
            'target_course'        => 'course',
            'action_viewed_course' => 'viewed',
            'action_viewed_mod'    => 'viewed',
            'comp_mod'             => 'mod\_%',
            'crud_r'               => 'r',
            'crud_c'               => 'c',
            'crud_u'               => 'u',
        ];

        $record = $DB->get_record_sql($sql, $params, IGNORE_MISSING);
        return $record ?: null;
    }

    /**
     * Return the first and last REAL (non-synthetic) event timestamp per day bucket.
     *
     * Used to validate that a proposed synthetic insertion slot does not fall
     * within SESSION_LIMIT seconds of any real student activity.
     *
     * @param int $courseid
     * @param int $userid
     * @return array  [daybucket => ['first' => int, 'last' => int]]
     */
    /**
     * Return all REAL (non-synthetic) event timestamps per day bucket.
     *
     * Unlike get_real_event_bounds_per_day (which only returned MIN/MAX),
     * this returns every individual timestamp so that is_safe_synthetic_slot
     * can verify no candidate slot falls within SESSION_LIMIT of ANY real event,
     * not just the first and last.
     *
     * @param int $courseid
     * @param int $userid
     * @return array  [daybucket => int[]]  Each value is a sorted array of timestamps.
     */
    private static function get_real_event_timestamps_per_day(int $courseid, int $userid): array {
        global $DB;

        $sql = "SELECT l.timecreated,
                       FLOOR(l.timecreated / 86400) AS daybucket
                  FROM {logstore_standard_log} l
                 WHERE l.courseid = :courseid
                   AND l.userid   = :userid
                   AND (l.other IS NULL OR l.other != :synthetic_marker)
                   AND (
                       (l.contextlevel = :ctx_course AND l.target = :target_course AND l.action = :action_viewed)
                       OR
                       (l.contextlevel = :ctx_module AND l.component LIKE :comp_mod
                        AND (l.action = :action_viewed_mod OR l.crud IN (:crud_r, :crud_c, :crud_u)))
                   )
              ORDER BY l.timecreated ASC";

        $params = [
            'courseid'          => $courseid,
            'userid'            => $userid,
            'synthetic_marker'  => '{"synthetic":1}',
            'ctx_course'        => CONTEXT_COURSE,
            'ctx_module'        => CONTEXT_MODULE,
            'target_course'     => 'course',
            'action_viewed'     => 'viewed',
            'action_viewed_mod' => 'viewed',
            'comp_mod'          => 'mod\_%',
            'crud_r'            => 'r',
            'crud_c'            => 'c',
            'crud_u'            => 'u',
        ];

        $rs   = $DB->get_recordset_sql($sql, $params);
        $days = [];
        foreach ($rs as $row) {
            $days[(int)$row->daybucket][] = (int)$row->timecreated;
        }
        $rs->close();
        return $days;
    }

    /**
     * Check if a synthetic slot [slot_start, slot_start + duration] is safe to insert.
     *
     * A slot is safe only if it is more than SESSION_LIMIT seconds away from EVERY
     * real event on the day — not just the first and last.  This prevents the session-gap
     * algorithm from mixing synthetic deltas with real activity (e.g. an evaluation that
     * happened at an unexpected hour).
     *
     * @param int   $slot_start   Unix timestamp of the first synthetic event.
     * @param int   $duration     Duration in seconds of the synthetic session.
     * @param int[] $timestamps   All real event timestamps on this day (sorted or unsorted).
     * @return bool
     */
    private static function is_safe_synthetic_slot(int $slot_start, int $duration, array $timestamps): bool {
        if (empty($timestamps)) {
            return true; // Idle day — always safe.
        }
        $slot_end = $slot_start + $duration;
        foreach ($timestamps as $ts) {
            // Unsafe if any real event falls within SESSION_LIMIT of the synthetic slot.
            if ($ts >= ($slot_start - self::SESSION_LIMIT) && $ts <= ($slot_end + self::SESSION_LIMIT)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Return daybuckets that have no user activity, sorted DESC (most recent first).
     *
     * Looks from course startdate (or 90 days ago) up to yesterday.
     *
     * @param int $courseid
     * @param int $userid
     * @param int $count  Maximum number of available days to return.
     * @return int[]  Array of daybucket integers, sorted DESC.
     */
    private static function get_available_days(int $courseid, int $userid, int $count = 60): array {
        global $DB;

        // Determine the scan range start.
        $course    = get_course($courseid);
        $startdate = (!empty($course->startdate) && $course->startdate > 0)
            ? (int)$course->startdate
            : (time() - 90 * 86400);

        $from_bucket = (int)floor($startdate / 86400);
        // Cap to_bucket at course enddate (if set) so synthetic events land within the
        // date filter used by compute_time_from_logstore.
        $yesterday   = (int)floor((time() - 86400) / 86400);
        $to_bucket   = (!empty($course->enddate) && $course->enddate > 0)
            ? min($yesterday, (int)floor($course->enddate / 86400))
            : $yesterday;

        if ($from_bucket > $to_bucket) {
            return [];
        }

        // Get all daybuckets that already have activity for this user+course.
        $sql = "SELECT DISTINCT FLOOR(l.timecreated / 86400) AS daybucket
                  FROM {logstore_standard_log} l
                 WHERE l.courseid = :courseid
                   AND l.userid   = :userid
                   AND l.timecreated >= :since";

        $records = $DB->get_records_sql($sql, [
            'courseid' => $courseid,
            'userid'   => $userid,
            'since'    => $from_bucket * 86400,
        ]);

        $existing = [];
        foreach ($records as $r) {
            $existing[(int)$r->daybucket] = true;
        }

        // Build list of idle daybuckets from most recent to oldest.
        $available = [];
        for ($b = $to_bucket; $b >= $from_bucket; $b--) {
            if (!isset($existing[$b])) {
                $available[] = $b;
                if (count($available) >= $count) {
                    break;
                }
            }
        }

        // Already sorted DESC (we iterated from $to_bucket down).
        return $available;
    }

    /**
     * Find the first course module matching $modname in a course, returning context info.
     *
     * Returns null if no matching module is found (pass should be skipped).
     *
     * @param int    $courseid
     * @param string $modname  Empty string = any module type; non-empty = specific type.
     * @return object|null  Object with cmid, instance, modname, contextid fields.
     */
    /**
     * Find the first visible course module matching $modname in a course.
     *
     * Returns null if no matching module is found (pass should be skipped).
     *
     * @param int    $courseid
     * @param string $modname  Empty string = any module type; non-empty = specific type.
     * @return object|null  Object with cmid, instance, modname, contextid fields.
     */
    private static function find_course_module(int $courseid, string $modname = ''): ?object {
        global $DB;

        $params = ['courseid' => $courseid, 'ctxmod' => CONTEXT_MODULE];
        $mod_filter = '';
        if ($modname !== '') {
            $mod_filter = 'AND m.name = :modname';
            $params['modname'] = $modname;
        }

        $sql = "SELECT cm.id AS cmid, cm.instance, m.name AS modname,
                       ctx.id AS contextid
                  FROM {course_modules} cm
                  JOIN {modules} m   ON m.id  = cm.module
                  JOIN {context} ctx ON ctx.instanceid = cm.id
                                    AND ctx.contextlevel = :ctxmod
                 WHERE cm.course  = :courseid
                   AND cm.visible = 1
                   $mod_filter
              ORDER BY cm.id ASC
                 LIMIT 1";

        $record = $DB->get_record_sql($sql, $params, IGNORE_MISSING);
        return $record ?: null;
    }

    /**
     * Insert a chain of synthetic log events covering $seconds of session time.
     *
     * The algorithm inserts events at $start_ts, then advances by min($remaining, SESSION_LIMIT)
     * until all seconds are covered.  Each consecutive pair of events inside the same daybucket
     * and within SESSION_LIMIT produces exactly delta = gap seconds in the session-gap algorithm.
     *
     * @param int    $courseid
     * @param int    $userid
     * @param int    $contextid   Context of course or module.
     * @param int    $start_ts    Unix timestamp for the FIRST event in the chain.
     * @param int    $seconds     How many seconds of session time to produce.
     * @param string $modname     Module name ('scorm', 'resource', etc.); empty = course_viewed.
     * @param int    $cmid        Course-module ID (required when $modname non-empty).
     * @param int    $instance    Module instance ID (required when $modname non-empty).
     * @return int[]  Array of inserted log IDs.
     */
    private static function insert_events_for_duration(
        int    $courseid,
        int    $userid,
        int    $contextid,
        int    $start_ts,
        int    $seconds,
        string $modname   = '',
        int    $cmid      = 0,
        int    $instance  = 0
    ): array {
        $ids       = [];
        $cursor_ts = $start_ts;
        $remaining = $seconds;

        // Insert anchor event at start.
        $ids[] = self::insert_synthetic_log($courseid, $userid, $contextid, $cursor_ts, $modname, $cmid, $instance);

        // Chain subsequent events until all seconds are covered.
        while ($remaining > 0) {
            $step      = min($remaining, self::SESSION_LIMIT - 1); // stay inside cap
            $cursor_ts += $step;
            $ids[]      = self::insert_synthetic_log($courseid, $userid, $contextid, $cursor_ts, $modname, $cmid, $instance);
            $remaining -= $step;
        }

        return array_filter($ids); // drop any 0s from failed inserts
    }

    /**
     * Insert a single synthetic log event.
     *
     * @param int    $courseid
     * @param int    $userid
     * @param int    $contextid
     * @param int    $timecreated
     * @param string $modname      Empty = course_viewed event.
     * @param int    $cmid
     * @param int    $instance
     * @return int  Inserted record ID, or 0 on failure.
     */
    private static function insert_synthetic_log(
        int    $courseid,
        int    $userid,
        int    $contextid,
        int    $timecreated,
        string $modname  = '',
        int    $cmid     = 0,
        int    $instance = 0
    ): int {
        global $DB;

        if ($modname !== '' && $cmid > 0) {
            // Module-level event (e.g. scorm viewed, resource viewed).
            $eventname  = "\\mod_{$modname}\\event\\course_module_viewed";
            $component  = "mod_{$modname}";
            $target     = 'course_module';
            $objecttable = $modname;
            $objectid    = $instance;
            $contextlevel = CONTEXT_MODULE;
            $contextinstanceid = $cmid;
        } else {
            // Course-level event.
            $eventname  = '\\core\\event\\course_viewed';
            $component  = 'core';
            $target     = 'course';
            $objecttable = null;
            $objectid    = null;
            $contextlevel = CONTEXT_COURSE;
            $contextinstanceid = $courseid;
        }

        $record = (object)[
            'eventname'         => $eventname,
            'component'         => $component,
            'action'            => 'viewed',
            'target'            => $target,
            'objecttable'       => $objecttable,
            'objectid'          => $objectid,
            'crud'              => 'r',
            'edulevel'          => 0,
            'contextid'         => $contextid,
            'contextlevel'      => $contextlevel,
            'contextinstanceid' => $contextinstanceid,
                        'userid'            => $userid,
            'courseid'          => $courseid,
            'relateduserid'     => null,
            'anonymous'         => 0,
            'other'             => '{"synthetic":1}',
            'timecreated'       => $timecreated,
            'origin'            => 'web',  // 'web' para que el informe global lo incluya en su cálculo
            'ip'                => '127.0.0.1',
            'realuserid'        => null,
        ];

        try {
            return (int)$DB->insert_record('logstore_standard_log', $record);
        } catch (\Exception $e) {
                   return 0;
        }
    }
}
