<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Página principal: selector de curso para el reporte de asistencia y tiempo.
 *
 * URL: /local/addtimer/index.php
 *
 * @package    local_addtimer
 * @copyright  2026 Awakelab
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_addtimer\local\data_manager;

// Verificar que el usuario esté autenticado.
require_login();

$syscontext = context_system::instance();
$PAGE->set_context($syscontext);
$PAGE->set_url(new moodle_url('/local/addtimer/index.php'));
$PAGE->set_title(get_string('pluginname', 'local_addtimer'));
$PAGE->set_heading(get_string('pluginname', 'local_addtimer'));
$PAGE->set_pagelayout('standard');

// Verificar que el plugin dependencia esté disponible.

// Obtener cursos accesibles.
$courses = data_manager::get_accessible_courses();

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('selectcourse', 'local_addtimer'));

if (empty($courses)) {
    echo $OUTPUT->notification(get_string('nocourses', 'local_addtimer'), 'info');
} else {
    // Formulario de selección de curso.
    $form_url = new moodle_url('/local/addtimer/view.php');
    echo html_writer::start_tag('form', [
        'method' => 'get',
        'action' => $form_url->out(false),
        'class'  => 'form-inline mb-4',
    ]);

    echo html_writer::start_div('form-group mr-3');
    echo html_writer::label(
        get_string('selectcourse', 'local_addtimer'),
        'courseid',
        true,
        ['class' => 'mr-2']
    );
    echo html_writer::select(
        $courses,
        'courseid',
        '',
        ['' => get_string('selectcourse', 'local_addtimer') . '...'],
        ['id' => 'courseid', 'class' => 'custom-select']
    );
    echo html_writer::end_div();

    echo html_writer::empty_tag('input', [
        'type'  => 'submit',
        'value' => get_string('viewreport', 'local_addtimer'),
        'class' => 'btn btn-primary',
    ]);

    echo html_writer::end_tag('form');
}

echo $OUTPUT->footer();
