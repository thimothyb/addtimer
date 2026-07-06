<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Vista del reporte de asistencia y tiempo de un curso.
 *
 * URL: /local/addtimer/view.php?courseid=X
 *
 * @package    local_addtimer
 * @copyright  2026 Awakelab
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_addtimer\table\reporte_asistencia_table;
use local_addtimer\local\data_manager;
use local_addtimer\local\adjustment_manager;

// Parámetros de entrada.
$courseid = required_param('courseid', PARAM_INT);

// Cargar curso y verificar que existe.
$course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);

// Contexto del curso.
$context = context_course::instance($course->id);

require_login($course);

// Verificar permisos: docente del curso o manager global.
$syscontext = context_system::instance();
if (!has_capability('local/addtimer:viewreport', $context) &&
    !has_capability('local/addtimer:viewall', $syscontext)) {
    throw new moodle_exception('error_nopermission', 'local_addtimer');
}

// Verificar que el plugin dependencia esté disponible.

// Configurar página.
$pageurl = new moodle_url('/local/addtimer/view.php', ['courseid' => $courseid]);
$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_course($course);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('reporttitle', 'local_addtimer'));
$PAGE->set_heading($course->fullname);

// Breadcrumb.
$PAGE->navbar->add(
    get_string('pluginname', 'local_addtimer'),
    new moodle_url('/local/addtimer/index.php')
);
$PAGE->navbar->add(get_string('reporttitle', 'local_addtimer'));

// -----------------------------------------------------------------------
// Renderizado.
// -----------------------------------------------------------------------
echo $OUTPUT->header();

// Encabezado del reporte.
echo $OUTPUT->heading(
    get_string('reporttitle', 'local_addtimer'),
    2
);

// Información de duración del curso.
$duration = data_manager::get_course_duration($courseid);
if ($duration > 0) {
    $required_time = (int)($duration * data_manager::REQUIRED_PERCENTAGE);
    echo html_writer::start_div('alert alert-info d-flex justify-content-between align-items-center mb-4');
    echo html_writer::start_div();
    echo html_writer::tag('strong', get_string('course_duration_label', 'local_addtimer')) . data_manager::format_time($duration);
    echo '&nbsp;&nbsp;|&nbsp;&nbsp;';
    echo html_writer::tag('strong', get_string('required_75_label', 'local_addtimer')) . data_manager::format_time($required_time);
    echo html_writer::end_div();
    echo html_writer::end_div();
} else {
    echo $OUTPUT->notification(
        get_string('no_duration_warning', 'local_addtimer'),
        'warning'
    );
}

// Alerta fuente de datos: logstore vs caché del informe global.
$time_source = data_manager::get_time_source($courseid);
if ($time_source === 'logstore') {
    echo $OUTPUT->notification(
        get_string('logstore_fallback_warning', 'local_addtimer'),
        'warning'
    );
}

// Active adjustments map [userid => total_seconds].
$adjustments_map = adjustment_manager::get_active_adjustments_map($courseid);

// -----------------------------------------------------------------------
// Main form — table + process button.
// -----------------------------------------------------------------------
echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => new moodle_url('/local/addtimer/process.php'),
]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action',   'value' => 'process']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey',  'value' => sesskey()]);

$table = new reporte_asistencia_table($courseid, 'addtimer_report_' . $courseid, $adjustments_map);
$table->build_table($pageurl);

echo html_writer::tag('button',
    get_string('process_adjustment', 'local_addtimer'),
    ['type' => 'submit', 'class' => 'btn btn-primary mt-3']
);
echo html_writer::end_tag('form');

// -----------------------------------------------------------------------
// Undo-all form — only shown when there are active adjustments.
// -----------------------------------------------------------------------
if (!empty($adjustments_map)) {
    echo html_writer::start_tag('form', [
        'method' => 'post',
        'action' => new moodle_url('/local/addtimer/process.php'),
    ]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action',   'value' => 'undo_all']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey',  'value' => sesskey()]);
    echo html_writer::tag('button',
        get_string('undo_all', 'local_addtimer'),
        ['type' => 'submit', 'class' => 'btn btn-danger mt-2']
    );
    echo html_writer::end_tag('form');
}

// Botón volver.
echo html_writer::div(
    html_writer::link(
        new moodle_url('/local/addtimer/index.php'),
        get_string('backtocourses', 'local_addtimer'),
        ['class' => 'btn btn-secondary mt-3']
    ),
    'mt-2'
);

echo $OUTPUT->footer();
