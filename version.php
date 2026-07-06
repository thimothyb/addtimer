<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Plugin version information.
 *
 * @package    local_addtimer
 * @copyright  2026 Awakelab
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_addtimer';
$plugin->version   = 2026070201;
$plugin->requires  = 2022041900; // Moodle 4.0+
$plugin->maturity  = MATURITY_STABLE;
$plugin->release   = '3.1.0';

// Sin dependencias obligatorias: block_configurable_reports se usa si está presente,
// pero el plugin funciona sin él (fallback a logstore directo).
