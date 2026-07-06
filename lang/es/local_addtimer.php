<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Cadenas de idioma en español para local_addtimer.
 *
 * @package    local_addtimer
 * @copyright  2026 Awakelab
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Plugin.
$string['pluginname']           = 'Seguimiento de Estudiantes';

// Página principal.
$string['selectcourse']         = 'Seleccionar curso';
$string['selectcourse_help']    = 'Selecciona el curso para ver el reporte de asistencia y tiempo de los participantes.';
$string['viewreport']           = 'Ver reporte';
$string['nocourses']            = 'No hay cursos disponibles.';

// Tabla.
$string['reporttitle']          = 'Seguimiento de Estudiantes';
$string['col_firstname']        = 'Nombre';
$string['col_lastname']         = 'Apellido';
$string['col_attendance']       = 'Asistencia';
$string['col_accumulated_time'] = 'Tiempo acumulado';
$string['col_course_duration']  = 'Duración del curso';
$string['col_remaining_time']   = 'Tiempo faltante (75%)';
$string['col_add_time']         = 'Adicionar tiempo';
$string['noenrolled']           = 'No hay participantes inscritos en este curso.';
$string['attendance_days']      = '{$a} días';
$string['time_hours']           = '{$a}h';
$string['time_format']          = '{$a->hours}h {$a->minutes}m';
$string['completed']            = 'Completado';
$string['exceeded']             = 'Superado';

// Navegación.
$string['backtocourses']        = '← Volver a cursos';

// Capabilities.
$string['addtimer:viewreport']  = 'Ver reporte de asistencia y tiempo';
$string['addtimer:viewall']     = 'Ver reporte de todos los cursos';

// Errores.
$string['error_nocourse']       = 'Curso no encontrado.';
$string['error_nopermission']   = 'No tienes permiso para ver este reporte.';
$string['error_nodependency']   = 'El plugin block_configurable_reports no está instalado o no está activo.';

// Acciones de ajuste.
$string['process_adjustment']  = 'Procesar Ajuste';
$string['undo_user']           = 'Deshacer';
$string['undo_all']            = 'Deshacer todo';
$string['adjustment_processed'] = 'Ajuste procesado correctamente.';
$string['adjustment_undone']   = 'Ajuste revertido correctamente.';
$string['col_undo_btn']        = 'Deshacer';

// Fallback asistencia.
$string['no_sessions_defined'] = 'Sin sesiones definidas';

// Columnas split real/corregido.
$string['col_attendance_real']           = 'Asistencia real';
$string['col_attendance_corrected']      = 'Asistencia corregida';
$string['col_accumulated_time_real']     = 'Tiempo acumulado real';
$string['col_accumulated_time_corrected'] = 'Tiempo acumulado corregido';
$string['days']                          = 'días';

// Etiquetas de duración y limpieza.
$string['course_duration_label']         = 'Duración del curso: ';
$string['required_75_label']             = '75% requerido: ';
$string['no_duration_warning']           = 'Este curso no tiene duración configurada. Complete el campo "Horas" en la configuración del curso.';
$string['cleanup_complete']              = 'Limpieza completa: {$a} eventos sintéticos eliminados.';
$string['logstore_fallback_warning']    = 'El informe global (block_configurable_reports) no tiene datos para este curso. El tiempo acumulado se está calculando directamente desde el logstore de Moodle. Los valores pueden diferir del informe global hasta que éste procese el curso.';
