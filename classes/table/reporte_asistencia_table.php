<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Tabla de reporte de asistencia y tiempo con flexible_table de Moodle.
 *
 * Columnas:
 *   - Nombre
 *   - Apellido
 *   - Asistencia (sesiones asistidas / total)
 *   - Tiempo acumulado
 *   - Tiempo de duración del curso
 *   - Tiempo faltante para completar el 75%
 *
 * @package    local_addtimer
 * @copyright  2026 Awakelab
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_addtimer\table;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/tablelib.php');

use local_addtimer\local\data_manager;
use html_writer;
use moodle_url;

/**
 * Tabla de asistencia y tiempo de usuarios de un curso.
 */
class reporte_asistencia_table extends \flexible_table {

    /** @var int ID del curso. */
    protected int $courseid;

    /** @var array Filas de datos precargadas. */
    protected array $data = [];

    /** @var array Mapa de ajustes activos [userid => total_seconds]. */
    protected array $adjustments_map = [];

    /** @var int Días mínimos para asistencia verde (días mode). Calculado desde horasx. */
    protected int $green_days = 4;

    /** @var int Días mínimos para asistencia amarilla (días mode). */
    protected int $yellow_days = 2;

    /**
     * Constructor.
     *
     * @param int    $courseid ID del curso.
     * @param string $uniqueid Identificador único de la tabla.
     */
    public function __construct(int $courseid, string $uniqueid = 'local_addtimer_report', array $adjustments_map = []) {
        parent::__construct($uniqueid);

        $this->courseid = $courseid;
        $this->adjustments_map = $adjustments_map;

        // Calcular umbrales de días según duración del curso (horasx).
        // Verde  = ceil(horas / 8h por día)
        // Amarillo = ceil(verde / 2)
        $course_secs = data_manager::get_course_duration($courseid);
        if ($course_secs > 0) {
            $course_hours = $course_secs / 3600.0;
            $this->green_days  = max(1, (int)ceil($course_hours / 8.0));
            $this->yellow_days = max(1, (int)ceil($this->green_days / 2.0));
        }

        $this->define_columns([
            'firstname',
            'lastname',
            'attendance_real',
            'attendance_corrected',
            'accumulated_time_real',
            'accumulated_time_corrected',
            'remaining_time',
            'add_time',
            'undo_btn',
        ]);

        $this->define_headers([
            get_string('col_firstname',                  'local_addtimer'),
            get_string('col_lastname',                   'local_addtimer'),
            get_string('col_attendance_real',            'local_addtimer'),
            get_string('col_attendance_corrected',       'local_addtimer'),
            get_string('col_accumulated_time_real',      'local_addtimer'),
            get_string('col_accumulated_time_corrected', 'local_addtimer'),
            get_string('col_remaining_time',             'local_addtimer'),
            get_string('col_add_time',                   'local_addtimer'),
            get_string('col_undo_btn',                   'local_addtimer'),
        ]);

        // Columnas que permiten ordenar.
        $this->sortable(true, 'lastname', SORT_ASC);
        $this->no_sorting('attendance_real');
        $this->no_sorting('attendance_corrected');
        $this->no_sorting('accumulated_time_real');
        $this->no_sorting('accumulated_time_corrected');
        $this->no_sorting('remaining_time');
        $this->no_sorting('add_time');
        $this->no_sorting('undo_btn');

        // Diseño.
        $this->set_attribute('class', 'generaltable fullwidth');
        $this->column_class('attendance_real',            'text-center');
        $this->column_class('attendance_corrected',       'text-center');
        $this->column_class('accumulated_time_real',      'text-center');
        $this->column_class('accumulated_time_corrected', 'text-center');
        $this->column_class('remaining_time',             'text-center');
        $this->column_class('add_time',                   'text-center');
        $this->column_class('undo_btn',                   'text-center');

        $this->collapsible(false);
    }

    /**
     * Carga los datos desde el data_manager y renderiza la tabla.
     *
     * @param moodle_url $pageurl URL de la página actual.
     */
    public function build_table(moodle_url $pageurl): void {
        $this->define_baseurl($pageurl);
        $this->setup();

        $this->data = data_manager::get_users_report_data($this->courseid);

        if (empty($this->data)) {
            echo html_writer::tag('p',
                get_string('noenrolled', 'local_addtimer'),
                ['class' => 'alert alert-info']
            );
            return;
        }

        foreach ($this->data as $row) {
            $formatted = $this->format_row($row);
            // flexible_table::add_data() espera array indexado en el orden de las columnas.
            $this->add_data([
                $formatted['firstname'],
                $formatted['lastname'],
                $formatted['attendance_real'],
                $formatted['attendance_corrected'],
                $formatted['accumulated_time_real'],
                $formatted['accumulated_time_corrected'],
                $formatted['remaining_time'],
                $formatted['add_time'],
                $formatted['undo_btn'],
            ]);
        }

        $this->finish_output();
    }

    /**
     * Formatea una fila de datos para la tabla.
     *
     * @param object $row Datos del usuario.
     * @return array Fila formateada.
     */
    public function format_row($row) {
        return [
            'firstname'                  => s($row->firstname),
            'lastname'                   => s($row->lastname),
            'attendance_real'            => $this->col_attendance($row, false),
            'attendance_corrected'       => $this->col_attendance($row, true),
            'accumulated_time_real'      => data_manager::format_time((int)$row->time_accumulated_real),
            'accumulated_time_corrected' => data_manager::format_time((int)$row->time_accumulated),
            'remaining_time'             => $this->col_remaining_time($row),
            'add_time'                   => $this->col_add_time($row),
            'undo_btn'                   => $this->col_undo_btn($row),
        ];
    }

    /**
     * Celda de asistencia.
     *
     * - Si mod_attendance está instalado: muestra "X / Y sesiones (Z%)" con badge
     *   verde ≥75%, amarillo ≥50%, rojo <50%.
     * - Si no está instalado: muestra días únicos de conexión (logstore) como fallback.
     * - Si no hay sesiones definidas: muestra aviso neutral.
     *
     * @param object $row Datos del usuario.
     * @return string HTML de la celda.
     */
    protected function col_attendance($row, bool $corrected = false): string {
        $info = data_manager::format_attendance($row);

        switch ($info['mode']) {
            case 'sessions':
                if ($info['pct'] >= 75) {
                    $class = 'badge badge-success';
                } elseif ($info['pct'] >= 50) {
                    $class = 'badge badge-warning';
                } else {
                    $class = 'badge badge-danger';
                }
                return html_writer::tag('span', $info['text'], ['class' => $class]);

            case 'none':
                return html_writer::tag('span', $info['text'], ['class' => 'badge badge-secondary']);

            case 'days':
            default:
                $days = $corrected ? (int)$row->dias_conexion : (int)$row->dias_conexion_real;
                if ($days >= $this->green_days) {
                    $class = 'badge badge-success';
                } elseif ($days >= $this->yellow_days) {
                    $class = 'badge badge-warning';
                } else {
                    $class = 'badge badge-danger';
                }
                $text = $days . ' ' . get_string('days', 'local_addtimer');
                return html_writer::tag('span', $text, ['class' => $class]);
        }
    }

    /**
     * Celda de tiempo faltante con indicador de estado.
     *
     * @param object $row Datos del usuario.
     * @return string HTML de la celda.
     */
    protected function col_remaining_time($row): string {
        $remaining = (int)$row->remaining_time;

        if ($remaining <= 0) {
            // Ya completó el 75%.
            $label = get_string('completed', 'local_addtimer');
            return html_writer::tag('span', '✓ ' . $label, ['class' => 'badge badge-success']);
        }

        $formatted = data_manager::format_time($remaining);
        return html_writer::tag('span', $formatted, ['class' => 'badge badge-warning']);
    }

    /**
     * Celda "Adicionar tiempo".
     *
     * Renders an input[type=text] pre-filled with the user's remaining time in "Xh Ym" format.
     * The name attribute is add_time[userid] so the form POST sends one value per user.
     *
     * @param object $row Datos del usuario.
     * @return string HTML de la celda.
     */
    protected function col_add_time($row): string {
        $info = data_manager::format_attendance($row);

        // Determinar si asistencia es verde.
        $is_green = false;
        if ($info['mode'] === 'sessions') {
            $is_green = $info['pct'] >= 75;
        } elseif ($info['mode'] === 'days') {
            $is_green = (int)$row->dias_conexion_real >= $this->green_days;
        }

        // Rojo o naranja → 0h 0m
        // Verde + completado → 0h 0m
        // Verde + pendiente  → tiempo faltante
        if (!$is_green || (int)$row->remaining_time <= 0) {
            $default = '0h 0m';
        } else {
            // Redondear hacia arriba al minuto más cercano para cubrir los segundos
            // sueltos que se pierden al mostrar en formato "Xh Ym".
            $secs    = (int)ceil((int)$row->remaining_time / 60) * 60;
            $hours   = (int)floor($secs / 3600);
            $minutes = (int)floor(($secs % 3600) / 60);
            $default = "{$hours}h {$minutes}m";
        }

        return html_writer::empty_tag('input', [
            'type'        => 'text',
            'name'        => 'add_time[' . (int)$row->id . ']',
            'value'       => $default,
            'class'       => 'form-control form-control-sm text-center',
            'style'       => 'width:90px; display:inline-block',
            'placeholder' => '0h 0m',
        ]);
    }

    /**
     * Celda "Deshacer" — muestra botón de undo sólo si el usuario tiene ajustes activos.
     *
     * @param object $row Datos del usuario.
     * @return string HTML de la celda.
     */
    protected function col_undo_btn($row): string {
        if (empty($this->adjustments_map[(int)$row->id])) {
            return '';
        }

        // Use a GET link — avoids nested-form issues (HTML forbids forms inside forms).
        // require_sesskey() in Moodle accepts the sesskey from GET as well as POST.
        $url = new moodle_url('/local/addtimer/process.php', [
            'courseid' => $this->courseid,
            'action'   => 'undo_user',
            'userid'   => (int)$row->id,
            'sesskey'  => sesskey(),
        ]);

        $html = html_writer::link(
            $url,
            get_string('undo_user', 'local_addtimer'),
            ['class' => 'btn btn-sm btn-danger']
        );
        return $html;
    }
}
