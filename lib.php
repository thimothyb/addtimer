<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Funciones de biblioteca del plugin local_addtimer.
 *
 * @package    local_addtimer
 * @copyright  2026 Awakelab
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Extiende la navegación del curso para agregar enlace al reporte.
 *
 * @param navigation_node $navigation Nodo de navegación.
 * @param stdClass        $course     Objeto del curso.
 * @param context         $context    Contexto del curso.
 */
function local_addtimer_extend_navigation_course(
    navigation_node $navigation,
    stdClass $course,
    context $context
): void {
    if (has_capability('local/addtimer:viewreport', $context)) {
        $url  = new moodle_url('/local/addtimer/view.php', ['courseid' => $course->id]);
        $node = $navigation->add(
            get_string('pluginname', 'local_addtimer'),
            $url,
            navigation_node::TYPE_SETTING,
            null,
            'local_addtimer_report',
            new pix_icon('i/report', '')
        );
        $node->showinflatnavigation = true;
    }
}
