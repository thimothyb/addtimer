<?php
/**
 * Admin-only: deletes all synthetic logstore events and marks adjustments as undone.
 * URL: http://localhost/local/addtimer/cleanup_synthetic.php
 */
require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('moodle/site:config', context_system::instance());

$deleted_logs = 0;
$marked       = 0;

$ids = $DB->get_fieldset_sql(
    "SELECT id FROM {logstore_standard_log} WHERE other = :other",
    ['other' => '{"synthetic":1}']
);
if ($ids) {
    list($in, $params) = $DB->get_in_or_equal($ids);
    $DB->execute("DELETE FROM {logstore_standard_log} WHERE id $in", $params);
    $deleted_logs = count($ids);
}

$marked = $DB->count_records('local_addtimer_adjustments', ['undone' => 0]);
$DB->execute(
    "UPDATE {local_addtimer_adjustments} SET undone = 1, timeundone = :now WHERE undone = 0",
    ['now' => time()]
);

echo '<pre>';
echo "✓ Eventos sintéticos eliminados: {$deleted_logs}\n";
echo "✓ Ajustes marcados como deshechos: {$marked}\n";
echo "\nListo. Ya puedes volver al plugin y procesar nuevamente.\n";
echo '</pre>';
