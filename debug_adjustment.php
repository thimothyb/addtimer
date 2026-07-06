<?php
/**
 * Debug: trace why process_user_adjustment may not add time.
 * URL: http://localhost/local/addtimer/debug_adjustment.php?courseid=X&userid=Y
 */
require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('moodle/site:config', context_system::instance());

$courseid = required_param('courseid', PARAM_INT);
$userid   = required_param('userid',   PARAM_INT);

$course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
$user   = $DB->get_record('user',   ['id' => $userid],   'id,firstname,lastname', MUST_EXIST);

echo '<pre style="font-family:monospace;font-size:13px">';
echo "=== courseid={$courseid} | userid={$userid} ({$user->firstname} {$user->lastname}) ===\n";
echo "    startdate=" . ($course->startdate ? date('Y-m-d', $course->startdate) : 'N/A');
echo " | enddate="   . ($course->enddate   ? date('Y-m-d', $course->enddate)   : 'N/A') . "\n\n";

$SESSION_LIMIT      = 14400;
$MAX_PER_DAY        = 28800;
$startbucket = $course->startdate > 0 ? (int)floor($course->startdate / 86400) : 0;
$endbucket   = $course->enddate   > 0 ? (int)floor($course->enddate   / 86400) : PHP_INT_MAX;
$yesterday   = (int)floor((time() - 86400) / 86400);
$to_bucket   = min($yesterday, $endbucket);

// --- Reproducir get_day_time_map ---
$filter_sql = "(
    (l.contextlevel = :ctx_course AND l.target = :target AND l.action = :action)
    OR
    (l.contextlevel = :ctx_mod AND l.component LIKE :comp
     AND (l.action = :action_mod OR l.crud = :cr OR l.crud = :cc OR l.crud = :cu))
)";
$base_params = [
    'courseid'   => $courseid,
    'userid'     => $userid,
    'ctx_course' => CONTEXT_COURSE,
    'target'     => 'course',
    'action'     => 'viewed',
    'ctx_mod'    => CONTEXT_MODULE,
    'comp'       => 'mod\_%',
    'action_mod' => 'viewed',
    'cr' => 'r', 'cc' => 'c', 'cu' => 'u',
];

$rows = $DB->get_records_sql(
    "SELECT l.id, l.timecreated, FLOOR(l.timecreated/86400) AS daybucket
       FROM {logstore_standard_log} l
      WHERE l.courseid=:courseid AND l.userid=:userid AND $filter_sql
      ORDER BY l.timecreated ASC, l.id ASC",
    $base_params
);

$day_map = [];
$prev_bucket = null; $prev_time = null;
foreach ($rows as $r) {
    $b = (int)$r->daybucket;
    if (!isset($day_map[$b])) $day_map[$b] = 0;
    if ($prev_bucket === $b && $prev_time !== null) {
        $d = $r->timecreated - $prev_time;
        if ($d > 0 && $d <= $SESSION_LIMIT) $day_map[$b] += $d;
    }
    $prev_bucket = $b; $prev_time = $r->timecreated;
}

echo "=== DAY MAP (sin filtro de fechas) ===\n";
echo sprintf("%-5s %-12s %-10s %-10s %s\n", "n°", "Fecha", "Acum (s)", "Acum", "Dentro rango?");
echo str_repeat("-",65)."\n";
$n=0;
krsort($day_map);
foreach ($day_map as $b => $secs) {
    $n++;
    $inside = ($b >= $startbucket && $b <= $endbucket) ? "SI" : "<<< FUERA";
    $avail  = $MAX_PER_DAY - $secs;
    // Last event of day
    $day_start_ts = $b * 86400;
    $last = $DB->get_record_sql(
        "SELECT l.id, l.timecreated FROM {logstore_standard_log} l
          WHERE l.courseid=:courseid AND l.userid=:userid
            AND l.timecreated >= :ds AND l.timecreated < :de
            AND $filter_sql
          ORDER BY l.timecreated DESC, l.id DESC LIMIT 1",
        array_merge($base_params, ['ds'=>$day_start_ts, 'de'=>$day_start_ts+86400])
    );
    $last_ts   = $last ? (int)$last->timecreated : 0;
    $day_end   = ($b+1)*86400 - 1;
    $room_left = $last_ts > 0 ? ($day_end - $last_ts) : 0;
    $synthetic_start = $last_ts + 1;
    $max_fits = min($avail, $room_left);  // max seconds insertable without crossing midnight

    echo sprintf("%-5s %-12s acum=%-8s avail=%-8s last=%s room=%ds max_fits=%ds %s\n",
        $n, date('Y-m-d', $b*86400),
        floor($secs/3600)."h".floor(($secs%3600)/60)."m",
        floor($avail/3600)."h".floor(($avail%3600)/60)."m",
        $last_ts ? date('H:i', $last_ts) : 'N/A',
        $room_left, $max_fits, $inside
    );
}

echo "\n=== AVAILABLE IDLE DAYS (Pass 2, after enddate fix) ===\n";
echo "from_bucket=".date('Y-m-d', $startbucket*86400)." to_bucket=".date('Y-m-d', $to_bucket*86400)."\n";

$existing_sql = "SELECT DISTINCT FLOOR(l.timecreated/86400) AS daybucket
  FROM {logstore_standard_log} l
 WHERE l.courseid=:courseid AND l.userid=:userid AND l.timecreated >= :since";
$existing_recs = $DB->get_records_sql($existing_sql, [
    'courseid' => $courseid, 'userid' => $userid, 'since' => $startbucket*86400,
]);
$existing = [];
foreach ($existing_recs as $r) $existing[(int)$r->daybucket] = true;

$available = [];
for ($b = $to_bucket; $b >= $startbucket && count($available)<10; $b--) {
    if (!isset($existing[$b])) $available[] = $b;
}
if ($available) {
    foreach ($available as $b) {
        echo "  idle day: " . date('Y-m-d', $b*86400) . "\n";
    }
} else {
    echo "  *** NO IDLE DAYS AVAILABLE ***\n";
}

// Synthetic events already in logstore
$synthetic_count = $DB->count_records_sql(
    "SELECT COUNT(*) FROM {logstore_standard_log} WHERE courseid=:c AND userid=:u AND other=:o",
    ['c'=>$courseid,'u'=>$userid,'o'=>'{"synthetic":1}']
);
echo "\n=== SYNTHETIC EVENTS already in logstore: {$synthetic_count} ===\n";

echo '</pre>';
