<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Data manager: obtiene datos desde block_configurable_reports, mod_attendance
 * y el core de Moodle.
 *
 * Algoritmo de tiempo acumulado:
 *   Replica exactamente el session-gap de block_configurable_reports/userstatsadvanced:
 *   - Suma deltas entre eventos consecutivos del mismo día (bucket = FLOOR(ts/86400))
 *   - Delta máximo por salto: 14400 s (4 horas, DEFAULT_SESSION_LIMIT)
 *   - Excluye eventos de login (\core\event\user_loggedin)
 *   - Fuente primaria: {configurable_reports_diario} (tabla cache, si existe)
 *   - Fuente fallback: {logstore_standard_log} con filtro de eventos de módulo/curso
 *
 * @package    local_addtimer
 * @copyright  2026 Awakelab
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_addtimer\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Gestiona la obtención y cálculo de datos de asistencia y tiempo.
 */
class data_manager {

    /** Porcentaje de duración requerido (75%). */
    const REQUIRED_PERCENTAGE = 0.75;

    /** Límite de sesión en segundos (4 horas), igual que block_configurable_reports. */
    const SESSION_LIMIT = 14400;

    /** Nombre del evento de login excluido del cálculo. */
    const EVENT_LOGGEDIN = '\core\event\user_loggedin';

    // -----------------------------------------------------------------------
    // DURACIÓN DEL CURSO
    // -----------------------------------------------------------------------

    /**
     * Nombre corto del campo personalizado de duración del curso (en horas).
     * Coincide con el campo configurado en Administración del sitio → Campos de curso.
     */
    const DURATION_FIELD_SHORTNAME = 'horas';

    /**
     * Retorna la duración del curso en segundos.
     *
     * Fuente primaria: campo personalizado '{DURATION_FIELD_SHORTNAME}' (horas × 3600).
     * Fuente fallback: enddate − startdate del curso estándar de Moodle.
     *
     * @param int $courseid
     * @return int Duración en segundos; 0 si no hay ningún valor configurado.
     */
    public static function get_course_duration(int $courseid): int {
        global $DB;

        // --- Campo personalizado 'horas' ---
        // Busca por shortname O por nombre visible, sin distinguir mayúsculas.
        // Lee las tres columnas de valor para cubrir todos los tipos de campo de Moodle.
        $sql = "SELECT cfd.value, cfd.intvalue, cfd.decvalue
                  FROM {customfield_data} cfd
                  JOIN {customfield_field} cff ON cff.id = cfd.fieldid
                 WHERE cfd.instanceid = :courseid
                   AND (
                       " . $DB->sql_equal('cff.shortname', ':shortname', false) . "
                       OR " . $DB->sql_equal('cff.name', ':fieldname', false) . "
                   )";

        $record = $DB->get_record_sql($sql, [
            'courseid'  => $courseid,
            'shortname' => self::DURATION_FIELD_SHORTNAME,
            'fieldname' => self::DURATION_FIELD_SHORTNAME,
        ], IGNORE_MISSING);

        if ($record) {
            // Prioridad: decvalue → intvalue → value (texto).
            if (isset($record->decvalue) && (float)$record->decvalue > 0) {
                $hours = (float)$record->decvalue;
            } elseif (isset($record->intvalue) && (int)$record->intvalue > 0) {
                $hours = (int)$record->intvalue;
            } elseif (isset($record->value) && trim((string)$record->value) !== '' && (float)$record->value > 0) {
                $hours = (float)$record->value;
            } else {
                $hours = 0;
            }

            if ($hours > 0) {
                return (int)round($hours * 3600);
            }
        }

        // --- Fallback: enddate − startdate ---
        $course = $DB->get_record('course', ['id' => $courseid], 'id,startdate,enddate', IGNORE_MISSING);
        if ($course && !empty($course->enddate) && $course->enddate > $course->startdate) {
            return (int)$course->enddate - (int)$course->startdate;
        }

        return 0;
    }

    // -----------------------------------------------------------------------
    // TIEMPO ACUMULADO
    // -----------------------------------------------------------------------

    /**
     * Retorna un mapa [userid => seconds] con el tiempo acumulado de cada usuario.
     *
     * Estrategia:
     *   1. Si {configurable_reports_diario} existe y tiene datos para el curso → úsala.
     *   2. Si no, calcula con el algoritmo session-gap sobre {logstore_standard_log}.
     *
     * @param int $courseid
     * @return array<int,int> userid => segundos totales
     */
    /**
     * Indica la fuente usada para el tiempo real del curso.
     *
     * @param int $courseid
     * @return string  'cache' si se usa {configurable_reports_diario}, 'logstore' si no.
     */
    public static function get_time_source(int $courseid): string {
        global $DB;
        if (!$DB->get_manager()->table_exists('configurable_reports_diario')) {
            return 'logstore';
        }
        $exists = $DB->record_exists('configurable_reports_diario', ['courseid' => $courseid]);
        return $exists ? 'cache' : 'logstore';
    }

    public static function get_accumulated_time_map(int $courseid, bool $exclude_synthetic = false): array {
        global $DB;

        // ── Tiempo CORREGIDO (exclude_synthetic=false) ──────────────────────────
        // Siempre calculamos desde logstore para garantizar que cualquier evento
        // sintético — independientemente de cómo o cuándo fue insertado — quede
        // incluido. La caché ({configurable_reports_diario}) puede estar desactualizada
        // si el informe global se regeneró antes de aplicar los ajustes, o si los
        // sintéticos los insertó un script externo con distinto marcador.
        if (!$exclude_synthetic) {
            return self::compute_time_from_logstore($courseid, false);
        }

        // ── Tiempo REAL (exclude_synthetic=true) ────────────────────────────────
        // Muestra exactamente lo que el informe global (block_configurable_reports)
        // tiene en su caché. Si la tabla existe y tiene datos para el curso, esos
        // son los valores "oficiales" — incluso si el curso fue manipulado antes.
        // Fallback a logstore (excluyendo sintéticos) solo si la tabla no existe
        // o no tiene datos para este curso.
        if ($DB->get_manager()->table_exists('configurable_reports_diario')) {
            $sql = "SELECT userid, SUM(tiempo_diario) AS total_seconds
                      FROM {configurable_reports_diario}
                     WHERE courseid = :courseid
                  GROUP BY userid";
            $records = $DB->get_records_sql($sql, ['courseid' => $courseid]);
            if (!empty($records)) {
                $map = [];
                foreach ($records as $r) {
                    $map[(int)$r->userid] = (int)$r->total_seconds;
                }
                return $map;
            }
        }

        // Fallback: calcular tiempo real desde logstore excluyendo sintéticos.
        return self::compute_time_from_logstore($courseid, true);
    }

    /**
     * Calcula tiempo acumulado para TODOS los usuarios del curso desde logstore.
     *
     * Replica el algoritmo de block_configurable_reports/userstatsadvanced:
     *   - Filtra los mismos eventos (curso visto, módulos accedidos)
     *   - Excluye login events
     *   - Suma deltas entre eventos consecutivos del mismo día
     *   - Cap de 4 horas (14400 s) por delta
     *
     * Procesa con recordset (streaming) para no cargar todo en memoria.
     *
     * @param int $courseid
     * @return array<int,int> userid => segundos totales
     */
    protected static function compute_time_from_logstore(int $courseid, bool $exclude_synthetic = false): array {
        global $DB;

        // Filtro de eventos idéntico al de block_configurable_reports:
        //   - Contexto CURSO: target='course' AND action='viewed'
        //   - Contexto MÓDULO: component LIKE 'mod_%' AND (action='viewed' OR crud IN r,c,u)
        $sql = "SELECT l.userid,
                       l.timecreated,
                       l.eventname,
                       FLOOR(l.timecreated / 86400) AS daybucket
                  FROM {logstore_standard_log} l
                 WHERE l.courseid = :courseid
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
              ORDER BY l.userid ASC, l.timecreated ASC, l.id ASC";

        $params = [
            'courseid'           => $courseid,
            'ctx_course'         => CONTEXT_COURSE,
            'ctx_module'         => CONTEXT_MODULE,
            'target_course'      => 'course',
            'action_viewed_course' => 'viewed',
            'action_viewed_mod'  => 'viewed',
            'comp_mod'           => 'mod\_%',   // LIKE 'mod_%'
            'crud_r'             => 'r',
            'crud_c'             => 'c',
            'crud_u'             => 'u',
        ];

        // NO filtramos por startdate/enddate del curso: configurable_reports_diario
        // almacena todos los eventos del curso sin restricción de fechas. Si filtramos
        // aquí pero la tabla caché no, las cifras divergirían. Los eventos previos al
        // inicio oficial son válidos para el cálculo de tiempo acumulado.
        if ($exclude_synthetic) {
            $sql = str_replace('ORDER BY l.userid', "AND (l.other IS NULL OR l.other != :synthetic_marker) ORDER BY l.userid", $sql);
            $params['synthetic_marker'] = '{"synthetic":1}';
        }

        $rs = $DB->get_recordset_sql($sql, $params);

        $totals        = [];   // userid => total seconds
        $prev_userid   = null;
        $prev_daybucket = null;
        $prev_time     = null;

        foreach ($rs as $log) {
            $uid       = (int)$log->userid;
            $daybucket = (int)$log->daybucket;
            $curtime   = (int)$log->timecreated;
            $islogin   = ((string)$log->eventname === self::EVENT_LOGGEDIN);

            if (!isset($totals[$uid])) {
                $totals[$uid] = 0;
            }

            // Solo sumar delta si es el mismo usuario, mismo día, y no es login.
            if (
                $prev_userid   === $uid
                && $prev_daybucket === $daybucket
                && $prev_time  !== null
                && !$islogin
            ) {
                $delta = $curtime - $prev_time;
                if ($delta > 0 && $delta <= self::SESSION_LIMIT) {
                    $totals[$uid] += $delta;
                }
            }

            $prev_userid    = $uid;
            $prev_daybucket = $daybucket;
            $prev_time      = $curtime;
        }

        $rs->close();

        return $totals;
    }

    // -----------------------------------------------------------------------
    // ASISTENCIA (mod_attendance)
    // -----------------------------------------------------------------------

    /**
     * Indica si mod_attendance está instalado.
     *
     * @return bool
     */
    public static function has_attendance_module(): bool {
        global $DB;
        static $checked = null;

        if ($checked === null) {
            $checked = $DB->get_manager()->table_exists('attendance')
                    && $DB->get_manager()->table_exists('attendance_sessions')
                    && $DB->get_manager()->table_exists('attendance_log')
                    && $DB->get_manager()->table_exists('attendance_statuses');
        }

        return $checked;
    }

    /**
     * Total de sesiones pasadas definidas para el curso en mod_attendance.
     *
     * @param int $courseid
     * @return int
     */
    public static function get_total_sessions(int $courseid): int {
        global $DB;

        if (!self::has_attendance_module()) {
            return 0;
        }

        $sql = "SELECT COUNT(ats.id)
                  FROM {attendance_sessions} ats
                  JOIN {attendance} at ON at.id = ats.attendanceid
                 WHERE at.course    = :courseid
                   AND ats.sessdate <= :now";

        return (int)$DB->get_field_sql($sql, ['courseid' => $courseid, 'now' => time()]);
    }

    /**
     * Mapa [userid => sessions_attended] para el curso.
     *
     * Cuenta como asistida toda sesión con estado grade > 0 (Presente o Tarde).
     *
     * @param int $courseid
     * @param int $total_sessions
     * @return array<int,int>
     */
    public static function get_attendance_per_user(int $courseid, int $total_sessions): array {
        global $DB;

        if (!self::has_attendance_module() || $total_sessions === 0) {
            return [];
        }

        $sql = "SELECT al.studentid,
                       COUNT(al.id) AS sessions_attended
                  FROM {attendance_log} al
                  JOIN {attendance_sessions} ats ON ats.id = al.sessionid
                  JOIN {attendance} at           ON at.id  = ats.attendanceid
                  JOIN {attendance_statuses} ast ON ast.id = al.statusid
                 WHERE at.course     = :courseid
                   AND ats.sessdate <= :now
                   AND ast.grade     > 0
              GROUP BY al.studentid";

        $records = $DB->get_records_sql($sql, ['courseid' => $courseid, 'now' => time()]);

        $result = [];
        foreach ($records as $rec) {
            $result[(int)$rec->studentid] = (int)$rec->sessions_attended;
        }
        return $result;
    }


    // -----------------------------------------------------------------------
    // QUERY PRINCIPAL
    // -----------------------------------------------------------------------

    /**
     * Retorna los datos de todos los usuarios inscritos en el curso.
     *
     * @param int $courseid
     * @return array Lista de objetos enriquecidos con datos de tiempo y asistencia.
     */
    public static function get_users_report_data(int $courseid): array {
        global $DB;

        // Enrolled users (role student or above, excluding suspended).
        $context = \context_course::instance($courseid);

        $sql = "SELECT DISTINCT u.id, u.firstname, u.lastname, u.email
                  FROM {user} u
                  JOIN {user_enrolments} ue ON ue.userid = u.id
                  JOIN {enrol} e ON e.id = ue.enrolid AND e.courseid = :courseid
                  JOIN {role_assignments} ra ON ra.userid = u.id AND ra.contextid = :contextid
                  JOIN {role} r ON r.id = ra.roleid AND r.shortname = 'student'
                 WHERE u.deleted   = 0
                   AND u.suspended = 0
                   AND ue.status   = 0
              ORDER BY u.lastname ASC, u.firstname ASC";

        $users = $DB->get_records_sql($sql, [
            'courseid'  => $courseid,
            'contextid' => $context->id,
        ]);

        if (empty($users)) {
            return [];
        }

        // --- Time data ---
        $time_map = self::get_accumulated_time_map($courseid);
        $time_map_real = self::get_accumulated_time_map($courseid, true);

        // --- Attendance data ---
        $total_sessions  = self::get_total_sessions($courseid);
        $attendance_map  = self::get_attendance_per_user($courseid, $total_sessions);

        // --- Course duration for remaining time calculation ---
        $duration      = self::get_course_duration($courseid);
        $required_time = (int)($duration * self::REQUIRED_PERCENTAGE);

        // --- Days-of-connection fallback (used when mod_attendance absent) ---
        // Uses the same event filter + course date range as configurable_reports.
        $days_map = [];
        $days_map_real = [];
        // Siempre calculamos días de conexión: se usa como fallback si mod_attendance
        // está instalado pero sin sesiones configuradas para este curso.
        {
            $course_rec = get_course($courseid);

            $date_filter = '';
            $days_params = [
                'courseid'          => $courseid,
                'ctx_course'        => CONTEXT_COURSE,
                'target_course'     => 'course',
                'action_viewed'     => 'viewed',
                'ctx_module'        => CONTEXT_MODULE,
                'comp_mod'          => 'mod\\_%',
                'action_viewed_mod' => 'viewed',
                'crud_r'            => 'r',
                'crud_c'            => 'c',
                'crud_u'            => 'u',
            ];

            if (!empty($course_rec->startdate) && $course_rec->startdate > 0) {
                $date_filter .= ' AND timecreated >= :startdate';
                $days_params['startdate'] = (int)$course_rec->startdate;
            }
            if (!empty($course_rec->enddate) && $course_rec->enddate > 0) {
                $date_filter .= ' AND timecreated <= :enddate';
                $days_params['enddate'] = (int)$course_rec->enddate;
            }

            $sql_days = "SELECT userid, COUNT(DISTINCT FLOOR(timecreated / 86400)) AS days
                           FROM {logstore_standard_log}
                          WHERE courseid = :courseid
                            {$date_filter}
                            AND (
                                (contextlevel = :ctx_course AND target = :target_course AND action = :action_viewed)
                                OR
                                (contextlevel = :ctx_module AND component LIKE :comp_mod
                                 AND (action = :action_viewed_mod OR crud = :crud_r OR crud = :crud_c OR crud = :crud_u))
                            )
                       GROUP BY userid";

            $day_records = $DB->get_records_sql($sql_days, $days_params);
            foreach ($day_records as $dr) {
                $days_map[(int)$dr->userid] = (int)$dr->days;
            }

            $sql_days_real = "SELECT userid, COUNT(DISTINCT FLOOR(timecreated / 86400)) AS days
                               FROM {logstore_standard_log}
                              WHERE courseid = :courseid
                                {$date_filter}
                                AND (other IS NULL OR other != :synthetic_marker)
                                AND (
                                    (contextlevel = :ctx_course AND target = :target_course AND action = :action_viewed)
                                    OR
                                    (contextlevel = :ctx_module AND component LIKE :comp_mod
                                     AND (action = :action_viewed_mod OR crud = :crud_r OR crud = :crud_c OR crud = :crud_u))
                                )
                           GROUP BY userid";
            $days_params_real = array_merge($days_params, ['synthetic_marker' => '{"synthetic":1}']);
            $day_records_real = $DB->get_records_sql($sql_days_real, $days_params_real);
            $days_map_real = [];
            foreach ($day_records_real as $dr) {
                $days_map_real[(int)$dr->userid] = (int)$dr->days;
            }
        }

        // --- Build result rows ---
        $rows = [];
        foreach ($users as $user) {
            $uid              = (int)$user->id;
            $time_accumulated = $time_map[$uid] ?? 0;
            // Redondear al minuto más cercano (igual que format_time) para que
            // el faltante no muestre "1 min" cuando sólo faltan unos segundos.
            $time_accumulated_rounded = (int)ceil($time_accumulated / 60) * 60;
            $remaining_time   = max(0, $required_time - $time_accumulated_rounded);

            $row                         = clone $user;
            $row->time_accumulated       = $time_accumulated;
            $row->time_accumulated_real  = $time_map_real[$uid] ?? 0;
            $row->remaining_time         = $remaining_time;
            $row->sessions_attended      = $attendance_map[$uid] ?? 0;
            $row->total_sessions         = $total_sessions;
            $row->dias_conexion          = $days_map[$uid] ?? 0;
            $row->dias_conexion_real     = $days_map_real[$uid] ?? ($days_map[$uid] ?? 0);

            $rows[] = $row;
        }

        return $rows;
    }

    // -----------------------------------------------------------------------
    // FORMATEO
    // -----------------------------------------------------------------------

    /**
     * Convierte segundos a formato legible "Xh Ym", redondeando ARRIBA al minuto.
     *
     * Siempre redondea hacia arriba para que el estudiante nunca aparezca
     * con menos tiempo del real (ej: 22h 29m 45s → 22h 30m).
     *
     * @param int $seconds
     * @return string  Ejemplo: "3h 5m" o "0h 0m"
     */
    public static function format_time(int $seconds): string {
        if ($seconds <= 0) {
            return '0h 0m';
        }
        $seconds = (int)ceil($seconds / 60) * 60;
        $hours   = (int)floor($seconds / 3600);
        $minutes = (int)floor(($seconds % 3600) / 60);
        return "{$hours}h {$minutes}m";
    }

    /**
     * Retorna información de asistencia del estudiante en un array normalizado.
     *
     * Detecta el modo disponible y devuelve:
     *   ['mode' => 'sessions', 'pct' => float, 'text' => string]  si mod_attendance está instalado
     *   ['mode' => 'days',     'pct' => 0,     'text' => '']      si solo hay días de conexión
     *   ['mode' => 'none',     'pct' => 0,     'text' => string]  si no hay datos de asistencia
     *
     * @param object $row  Fila devuelta por get_users_report_data().
     * @return array{mode:string,pct:float,text:string}
     */
    public static function format_attendance(object $row): array {
        $total    = (int)($row->total_sessions ?? 0);
        $attended = (int)($row->sessions_attended ?? 0);
        if ($total > 0) {
            $pct  = round($attended / $total * 100, 1);
            $text = "{$attended} / {$total} ({$pct}%)";
            return ['mode' => 'sessions', 'pct' => $pct, 'text' => $text];
        }
        $dias = (int)($row->dias_conexion ?? 0);
        if ($dias > 0 || isset($row->dias_conexion)) {
            return ['mode' => 'days', 'pct' => 0, 'text' => ''];
        }
        return ['mode' => 'none', 'pct' => 0, 'text' => get_string('no_sessions_defined', 'local_addtimer')];
    }
    /**
     * Escribe los tiempos calculados de un usuario en {configurable_reports_diario}
     * para que el informe global los pueda leer inmediatamente.
     *
     * Descubre el schema de la tabla en runtime para ser compatible con
     * distintas versiones de block_configurable_reports.
     * Falla silenciosamente si la tabla no existe o tiene schema incompatible.
     *
     * @param int $courseid
     * @param int $userid    0 = actualizar todos los usuarios del curso
     */
    public static function sync_to_cache(int $courseid, int $userid = 0): void {
        global $DB;

        if (!$DB->get_manager()->table_exists('configurable_reports_diario')) {
            return;
        }

        // Descubrir columnas disponibles.
        $columns = array_keys($DB->get_columns('configurable_reports_diario'));

        // Necesitamos al menos userid, courseid y tiempo_diario.
        if (!in_array('userid', $columns) || !in_array('courseid', $columns) || !in_array('tiempo_diario', $columns)) {
            return; // Schema incompatible, no tocar.
        }

        // Calcular tiempos diarios desde logstore (incluyendo sintéticos).
        // Usamos get_accumulated_time_map que ya calcula desde logstore para tiempo corregido.
        if ($userid > 0) {
            $users = [$userid];
        } else {
            $map = self::get_accumulated_time_map($courseid, false);
            $users = array_keys($map);
        }

        foreach ($users as $uid) {
            $uid = (int)$uid;

            // Obtener desglose por día para este usuario.
            $sql = "SELECT FLOOR(l.timecreated / 86400) AS daybucket,
                           MIN(l.timecreated) AS day_start,
                           COUNT(*) AS nevents
                      FROM {logstore_standard_log} l
                     WHERE l.courseid = :courseid
                       AND l.userid   = :userid
                       AND (
                           (l.contextlevel = :ctx_course AND l.target = :target_course AND l.action = :action_viewed)
                           OR
                           (l.contextlevel = :ctx_module AND l.component LIKE :comp_mod
                            AND (l.action = :action_mod OR l.crud = :crud_r OR l.crud = :crud_c OR l.crud = :crud_u))
                       )
                  GROUP BY FLOOR(l.timecreated / 86400)
                  ORDER BY daybucket ASC";
            $day_records = $DB->get_records_sql($sql, [
                'courseid'     => $courseid,
                'userid'       => $uid,
                'ctx_course'   => CONTEXT_COURSE,
                'ctx_module'   => CONTEXT_MODULE,
                'target_course'=> 'course',
                'action_viewed'=> 'viewed',
                'action_mod'   => 'viewed',
                'comp_mod'     => 'mod\_%',
                'crud_r'       => 'r',
                'crud_c'       => 'c',
                'crud_u'       => 'u',
            ]);

            if (empty($day_records)) {
                continue;
            }

            // Calcular segundos por día con session-gap.
            $day_seconds = [];
            $prev_time   = null;
            $prev_bucket = null;

            $sql2 = "SELECT l.timecreated, FLOOR(l.timecreated / 86400) AS daybucket
                       FROM {logstore_standard_log} l
                      WHERE l.courseid = :courseid AND l.userid = :userid
                        AND (
                            (l.contextlevel = :ctx_course AND l.target = :target_course AND l.action = :action_viewed)
                            OR
                            (l.contextlevel = :ctx_module AND l.component LIKE :comp_mod
                             AND (l.action = :action_mod OR l.crud = :crud_r OR l.crud = :crud_c OR l.crud = :crud_u))
                        )
                   ORDER BY l.timecreated ASC, l.id ASC";
            $rs2 = $DB->get_recordset_sql($sql2, [
                'courseid'     => $courseid, 'userid' => $uid,
                'ctx_course'   => CONTEXT_COURSE, 'ctx_module' => CONTEXT_MODULE,
                'target_course'=> 'course', 'action_viewed' => 'viewed',
                'action_mod'   => 'viewed', 'comp_mod' => 'mod\_%',
                'crud_r' => 'r', 'crud_c' => 'c', 'crud_u' => 'u',
            ]);
            foreach ($rs2 as $row) {
                $bucket  = (int)$row->daybucket;
                $curtime = (int)$row->timecreated;
                if (!isset($day_seconds[$bucket])) {
                    $day_seconds[$bucket] = 0;
                }
                if ($prev_bucket === $bucket && $prev_time !== null) {
                    $delta = $curtime - $prev_time;
                    if ($delta > 0 && $delta <= self::SESSION_LIMIT) {
                        $day_seconds[$bucket] += $delta;
                    }
                }
                $prev_bucket = $bucket;
                $prev_time   = $curtime;
            }
            $rs2->close();

            // Borrar filas existentes para este usuario+curso y reescribir.
            $DB->delete_records('configurable_reports_diario', ['userid' => $uid, 'courseid' => $courseid]);

            foreach ($day_seconds as $bucket => $secs) {
                if ($secs <= 0) {
                    continue;
                }
                $day_ts = $bucket * 86400; // timestamp inicio del día (UTC)
                $record = ['userid' => $uid, 'courseid' => $courseid, 'tiempo_diario' => $secs];
                // Añadir columnas opcionales si existen en la tabla.
                if (in_array('fecha', $columns))       { $record['fecha']       = $day_ts; }
                if (in_array('date', $columns))        { $record['date']        = $day_ts; }
                if (in_array('timecreated', $columns)) { $record['timecreated'] = time();  }
                if (in_array('timemodified', $columns)){ $record['timemodified']= time();  }
                try {
                    $DB->insert_record('configurable_reports_diario', (object)$record);
                } catch (\Exception $e) {
                    // Schema incompatible en esta columna, abortar silenciosamente.
                    return;
                }
            }
        }
    }

    // -----------------------------------------------------------------------
    // CURSOS ACCESIBLES
    // -----------------------------------------------------------------------

    /**
     * Retorna los cursos donde el usuario actual puede ver el reporte.
     *
     * @return array  [courseid => fullname] para usar en html_writer::select().
     */
    public static function get_accessible_courses(): array {
        global $DB;

        $syscontext = \context_system::instance();
        $view_all   = has_capability('local/addtimer:viewall', $syscontext);

        if ($view_all) {
            $courses = $DB->get_records('course', ['visible' => 1], 'fullname ASC', 'id, fullname');
        } else {
            $courses = enrol_get_my_courses('id, fullname', 'fullname ASC');
        }

        $result = [];
        foreach ($courses as $course) {
            if ((int)$course->id === SITEID) {
                continue;
            }
            if ($view_all) {
                $result[$course->id] = $course->fullname;
                continue;
            }
            $ctx = \context_course::instance($course->id, IGNORE_MISSING);
            if ($ctx && has_capability('local/addtimer:viewreport', $ctx)) {
                $result[$course->id] = $course->fullname;
            }
        }

        return $result;
    }
}