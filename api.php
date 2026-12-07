<?php
// JSON API for the Pinoyflux dashboard (same actions as before, plus analytics, incidents and changepw).
require __DIR__ . '/db.php';
require __DIR__ . '/auth.php';
api_guard();                       // only logged-in users (401 otherwise)
header('Content-Type: application/json');
header('Cache-Control: no-store');

$db     = db();
server_heartbeat($db);             // closes the open AUTO / SLEEP log rows if the server was down
$action = $_REQUEST['action'] ?? 'status';

function out($d) { echo json_encode($d); exit; }
function rows($res) { $a = []; while ($r = $res->fetch_assoc()) $a[] = $r; return $a; }


// ============================================================
//  Extra helpers and actions added for the Pinoyflux dashboard
// ============================================================

// Limits: warn, danger, low. They MUST match the Arduino sketch (danger / warn) and LIMITS in script.js.
$LIMITS = [
  'pm1'         => ['PM1.0',       'µg/m³', 25,   35,   null],
  'pm25'        => ['PM2.5',       'µg/m³', 35,   55,   null],
  'pm10'        => ['PM10',        'µg/m³', 100,  150,  null],
  'eco2'        => ['eCO2',        'ppm',   1000, 2000, null],
  'tvoc'        => ['TVOC',        'ppb',   660,  2200, null],
  'temperature' => ['Temperature', '°C',    30,   35,   18],
  'humidity'    => ['Humidity',    '% RH',  70,   85,   30],
];
$SAMPLE_SEC = 180;                // same as SAMPLE_INTERVAL in the Arduino sketch

function lim_level($k, $v) {
  global $LIMITS;
  if ($v === null) return null;
  $L = $LIMITS[$k];
  if ($v >= $L[3]) return 'danger';
  if ($v >= $L[2]) return 'warn';
  if ($L[4] !== null && $v < $L[4]) return 'low';
  return 'ok';
}

// "2026-12-01", "2026-12-01T08:30" or "2026-12-01 08:30:15" -> "YYYY-MM-DD HH:MM:SS" (device local time), or null
function norm_dt($s, $end = false) {
  $s = trim(str_replace('T', ' ', (string)$s));
  if ($s === '') return null;
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return $s . ($end ? ' 23:59:59' : ' 00:00:00');
  if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $s)) return $s . ($end ? ':59' : ':00');
  if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $s)) return substr($s, 0, 19);
  return null;
}

function read_range($db, $from, $to, $cap = 50000) {
  $s = $db->prepare("SELECT COALESCE(recorded_at, created_at) AS t, pm1, pm25, pm10, eco2, tvoc, temperature, humidity
                     FROM readings WHERE COALESCE(recorded_at, created_at) BETWEEN ? AND ?
                     ORDER BY t ASC LIMIT $cap");
  $s->bind_param('ss', $from, $to);
  $s->execute();
  return rows($s->get_result());
}

function col_values($rows, $k) {
  $v = [];
  foreach ($rows as $r) if ($r[$k] !== null) $v[] = (float)$r[$k];
  return $v;
}

function col_summary($rows, $k) {
  $v = col_values($rows, $k);
  if (!$v) return ['avg' => null, 'min' => null, 'max' => null, 'count' => 0];
  return ['avg' => round(array_sum($v) / count($v), 1), 'min' => round(min($v), 1), 'max' => round(max($v), 1), 'count' => count($v)];
}

function pearson_r($rows, $a, $b) {
  $x = []; $y = [];
  foreach ($rows as $r) if ($r[$a] !== null && $r[$b] !== null) { $x[] = (float)$r[$a]; $y[] = (float)$r[$b]; }
  $n = count($x);
  if ($n < 3) return [$n, null];
  $mx = array_sum($x) / $n; $my = array_sum($y) / $n;
  $sxy = 0; $sxx = 0; $syy = 0;
  for ($i = 0; $i < $n; $i++) { $dx = $x[$i] - $mx; $dy = $y[$i] - $my; $sxy += $dx * $dy; $sxx += $dx * $dx; $syy += $dy * $dy; }
  if ($sxx <= 0 || $syy <= 0) return [$n, null];
  return [$n, round($sxy / sqrt($sxx * $syy), 3)];
}

function r_text($r) {
  if ($r === null) return 'Not enough data';
  $a = abs($r);
  $s = $a < 0.2 ? 'Negligible' : ($a < 0.4 ? 'Weak' : ($a < 0.6 ? 'Moderate' : ($a < 0.8 ? 'Strong' : 'Very strong')));
  return $a < 0.2 ? $s . ' relationship' : $s . ($r > 0 ? ' positive' : ' negative') . ' relationship';
}

// Analytics from the stored 3-minute readings
if ($action === 'analytics' && $_SERVER['REQUEST_METHOD'] === 'GET') {
  global $LIMITS, $SAMPLE_SEC;
  $now  = $db->query("SELECT NOW() AS n")->fetch_assoc()['n'];
  $gran = (($_GET['granularity'] ?? 'hourly') === 'daily') ? 'daily' : 'hourly';
  $to   = norm_dt($_GET['to'] ?? '', true) ?: $now;
  $from = norm_dt($_GET['from'] ?? '') ?: date('Y-m-d H:i:s', strtotime($to) - ($gran === 'daily' ? 30 * 86400 : 48 * 3600));
  $rows = read_range($db, $from, $to);
  $keys = array_keys($LIMITS);

  $summary = [];
  foreach ($keys as $k) $summary[$k] = col_summary($rows, $k);

  $buckets = [];
  foreach ($rows as $r) {
    $b = $gran === 'daily' ? substr($r['t'], 0, 10) : substr($r['t'], 0, 13) . ':00';
    if (!isset($buckets[$b])) $buckets[$b] = [];
    foreach ($keys as $k) if ($r[$k] !== null) $buckets[$b][$k][] = (float)$r[$k];
  }
  ksort($buckets);
  $series = [];
  foreach ($buckets as $b => $m) {
    $row = ['bucket' => $b];
    foreach ($keys as $k) $row[$k . 'Avg'] = isset($m[$k]) ? round(array_sum($m[$k]) / count($m[$k]), 1) : null;
    $series[] = $row;
  }

  $gaps = 0; $maxGap = 0; $prev = null;
  foreach ($rows as $r) {
    $ts = strtotime($r['t']);
    if ($prev !== null && ($ts - $prev) > 2.5 * $SAMPLE_SEC) { $gaps++; $maxGap = max($maxGap, $ts - $prev); }
    $prev = $ts;
  }

  $exceed = [];
  foreach ($keys as $k) {
    $w = 0; $d = 0;
    foreach ($rows as $r) {
      $lv = lim_level($k, $r[$k] === null ? null : (float)$r[$k]);
      if ($lv === 'danger') $d++; elseif ($lv === 'warn') $w++;
    }
    $exceed[$k] = ['label' => $LIMITS[$k][0], 'warnCount' => $w, 'dangerCount' => $d,
                   'warnMinutes' => (int)round($w * $SAMPLE_SEC / 60), 'dangerMinutes' => (int)round($d * $SAMPLE_SEC / 60)];
  }

  $corr = [];
  foreach ([['pm25', 'tvoc'], ['pm25', 'humidity'], ['pm25', 'temperature'], ['tvoc', 'eco2'], ['temperature', 'humidity']] as $p) {
    [$n, $r] = pearson_r($rows, $p[0], $p[1]);
    $corr[] = ['label' => $LIMITS[$p[0]][0] . ' vs ' . $LIMITS[$p[1]][0], 'pairs' => $n, 'r' => $r, 'text' => r_text($r)];
  }

  $cmp = null;
  $cf = norm_dt($_GET['compareFrom'] ?? ''); $ct = norm_dt($_GET['compareTo'] ?? '', true);
  if ($cf && $ct) {
    $crow = read_range($db, $cf, $ct);
    $cs = []; $delta = [];
    foreach ($keys as $k) {
      $cs[$k] = col_summary($crow, $k);
      $delta[$k] = ($summary[$k]['avg'] !== null && $cs[$k]['avg'] !== null) ? round($summary[$k]['avg'] - $cs[$k]['avg'], 1) : null;
    }
    $cmp = ['from' => $cf, 'to' => $ct, 'samples' => count($crow), 'summary' => $cs, 'delta' => $delta];
  }

  out(['granularity' => $gran, 'from' => $from, 'to' => $to, 'samples' => count($rows), 'summary' => $summary, 'series' => $series,
       'gaps' => ['count' => $gaps, 'maxSeconds' => (int)$maxGap], 'exceed' => $exceed, 'corr' => $corr, 'comparison' => $cmp]);
}

// Incidents: runs of consecutive readings at warning or danger level (worked out from the stored readings)
if ($action === 'incidents' && $_SERVER['REQUEST_METHOD'] === 'GET') {
  global $LIMITS, $SAMPLE_SEC;
  $days = max(1, min(90, (int)($_GET['days'] ?? 30)));
  $r0 = $db->query("SELECT NOW() AS n, DATE_SUB(NOW(), INTERVAL $days DAY) AS f")->fetch_assoc();
  $rows = read_range($db, $r0['f'], $r0['n'], 30000);
  $lastT = $rows ? strtotime($rows[count($rows) - 1]['t']) : null;
  $recent = $lastT !== null && (strtotime($r0['n']) - $lastT) <= 2 * $SAMPLE_SEC;
  $list = [];
  foreach ($LIMITS as $k => $L) {
    $run = null;
    $close = function () use (&$run, &$list, $k, $L, $lastT, $recent, $SAMPLE_SEC) {
      if (!$run) return;
      $dur = max($SAMPLE_SEC, strtotime($run['end']) - strtotime($run['start']) + $SAMPLE_SEC);
      $run['duration'] = $dur;
      $run['active'] = $recent && strtotime($run['end']) === $lastT;
      $run['key'] = $k; $run['label'] = $L[0]; $run['unit'] = $L[1];
      $list[] = $run;
      $run = null;
    };
    foreach ($rows as $r) {
      $v = $r[$k] === null ? null : (float)$r[$k];
      $lv = lim_level($k, $v);
      $bad = ($lv === 'warn' || $lv === 'danger');
      if ($bad && $run && (strtotime($r['t']) - strtotime($run['end'])) > 3 * $SAMPLE_SEC) $close();
      if ($bad) {
        if (!$run) $run = ['start' => $r['t'], 'end' => $r['t'], 'count' => 0, 'peak' => $v, 'severity' => 'warn'];
        $run['end'] = $r['t']; $run['count']++;
        $run['peak'] = max($run['peak'], $v);
        if ($lv === 'danger') $run['severity'] = 'danger';
      } else {
        $close();
      }
    }
    $close();
  }
  usort($list, fn($a, $b) => strcmp($b['start'], $a['start']));
  out(['incidents' => array_slice($list, 0, 300), 'days' => $days]);
}

// Change the password of the logged-in user
if ($action === 'changepw' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $uid  = (int)($_SESSION['uid'] ?? 0);
  $cur  = (string)($_POST['current'] ?? '');
  $new  = (string)($_POST['new'] ?? '');
  if (strlen($new) < 8 || strlen($new) > 72) { http_response_code(400); out(['error' => 'New password must be 8 to 72 characters.']); }
  $s = $db->prepare("SELECT password_hash FROM users WHERE id = ?");
  $s->bind_param('i', $uid);
  $s->execute();
  $u = $s->get_result()->fetch_assoc();
  if (!$u || !password_verify($cur, $u['password_hash'])) { usleep(400000); http_response_code(403); out(['error' => 'Current password is wrong.']); }
  $hash = password_hash($new, PASSWORD_DEFAULT);
  $s = $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
  $s->bind_param('si', $hash, $uid);
  $s->execute();
  out(['ok' => true]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {

  // Everything the dashboard needs in one call
  if ($action === 'status') {
    $d = $db->query("SELECT *, TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS seen_ago,
                            TIMESTAMPDIFF(SECOND, live_at, NOW()) AS live_age,
                            TIMESTAMPDIFF(SECOND, chk_at, NOW()) AS chk_age
                     FROM device WHERE id=1")->fetch_assoc();
    $s = [
      'desired_mode' => $d['desired_mode'], 'device_state' => $d['device_state'], 'state_changed_at' => $d['state_changed_at'],
      'seen_ago' => $d['seen_ago'], 'buzzer_on' => $d['buzzer_on'], 'buzzer_cmd' => $d['buzzer_cmd'],
      'pwr_on' => $d['pwr_on'], 'pwr_cmd' => $d['pwr_cmd'], 'alarm_mask' => $d['alarm_mask'],
      'fan_level' => $d['fan_level'], 'fan_pct' => $d['fan_pct'], 'fan_cmd' => $d['fan_cmd'],
      'led_state' => $d['led_state'], 'led_cmd' => $d['led_cmd'],
    ];
    $live = ['updated_at' => $d['live_at'], 'age' => $d['live_age'],
             'pm1' => $d['live_pm1'], 'pm25' => $d['live_pm25'], 'pm10' => $d['live_pm10'], 'eco2' => $d['live_eco2'],
             'tvoc' => $d['live_tvoc'], 'temperature' => $d['live_temperature'], 'humidity' => $d['live_humidity']];
    $chk  = ['updated_at' => $d['chk_at'], 'age' => $d['chk_age'], 'seq' => $d['chk_seq'],
             'pms_at' => $d['pms_at'], 'sgp_at' => $d['sgp_at'], 'dht_at' => $d['dht_at'],
             'pm1' => $d['chk_pm1'], 'pm25' => $d['chk_pm25'], 'pm10' => $d['chk_pm10'], 'eco2' => $d['chk_eco2'],
             'tvoc' => $d['chk_tvoc'], 'temperature' => $d['chk_temperature'], 'humidity' => $d['chk_humidity']];
    $st = $db->query("SELECT COUNT(*) AS total, MAX(COALESCE(recorded_at, created_at)) AS last_at,
                             TIMESTAMPDIFF(SECOND, MAX(COALESCE(recorded_at, created_at)), NOW()) AS last_ago
                      FROM readings")->fetch_assoc();
    out(['status' => $s, 'live' => $live, 'check' => $chk, 'stats' => $st]);
  }

  // Data log table (newest first). Optional from / to (YYYY-MM-DD or YYYY-MM-DDTHH:MM)
  if ($action === 'log') {
    $limit  = max(1, min(200, (int)($_GET['limit'] ?? 20)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    $where = []; $args = [];
    if ($f = norm_dt($_GET['from'] ?? '')) { $where[] = "COALESCE(recorded_at, created_at) >= ?"; $args[] = $f; }
    if ($t = norm_dt($_GET['to'] ?? '', true)) { $where[] = "COALESCE(recorded_at, created_at) <= ?"; $args[] = $t; }
    $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $types = str_repeat('s', count($args));

    $s = $db->prepare("SELECT COUNT(*) FROM readings $w");
    if ($args) $s->bind_param($types, ...$args);
    $s->execute();
    $total = (int)$s->get_result()->fetch_row()[0];

    $s = $db->prepare("SELECT id, COALESCE(recorded_at, created_at) AS t, pm1, pm25, pm10, eco2, tvoc,
                              temperature, humidity
                       FROM readings $w ORDER BY t DESC, id DESC LIMIT $limit OFFSET $offset");
    if ($args) $s->bind_param($types, ...$args);
    $s->execute();
    out(['total' => $total, 'rows' => rows($s->get_result())]);
  }

  // Sleep log table
  if ($action === 'sleeplog') {
    $r = $db->query("SELECT id, sleep_start, wake_time, duration_sec,
                            TIMESTAMPDIFF(SECOND, sleep_start, NOW()) AS ongoing
                     FROM sleep_log ORDER BY id DESC LIMIT 50");
    out(rows($r));
  }

  // AUTO mode log table
  if ($action === 'autolog') {
    $r = $db->query("SELECT id, start_time, end_time, duration_sec,
                            TIMESTAMPDIFF(SECOND, start_time, NOW()) AS ongoing
                     FROM auto_log ORDER BY id DESC LIMIT 50");
    out(rows($r));
  }

  // Readings for the PDF report: optional date range (YYYY-MM-DD, both ends included),
  // newest 5000 readings of that range, returned oldest first
  if ($action === 'export') {
    $cap   = 5000;
    $where = [];
    $args  = [];
    $from  = (string)($_GET['from'] ?? '');
    $to    = (string)($_GET['to'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $where[] = "COALESCE(recorded_at, created_at) >= ?"; $args[] = $from . ' 00:00:00'; }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   { $where[] = "COALESCE(recorded_at, created_at) <= ?"; $args[] = $to . ' 23:59:59'; }
    $w     = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $types = str_repeat('s', count($args));

    $s = $db->prepare("SELECT COUNT(*) FROM readings $w");
    if ($args) $s->bind_param($types, ...$args);
    $s->execute();
    $total = (int)$s->get_result()->fetch_row()[0];

    $s = $db->prepare("SELECT COALESCE(recorded_at, created_at) AS t, pm1, pm25, pm10, eco2, tvoc,
                              temperature, humidity
                       FROM readings $w ORDER BY t DESC, id DESC LIMIT $cap");
    if ($args) $s->bind_param($types, ...$args);
    $s->execute();
    out(['total' => $total, 'rows' => array_reverse(rows($s->get_result()))]);
  }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  // Request a mode: AUTO, MAINTENANCE or SLEEP (SLEEP -> AUTO is the wake command)
  if ($action === 'mode') {
    $m = $_POST['value'] ?? '';
    if (!in_array($m, ['AUTO', 'MAINTENANCE', 'SLEEP'], true)) { http_response_code(400); out(['error' => 'bad mode']); }
    $db->query("UPDATE device SET desired_mode='$m', buzzer_cmd=0, pwr_cmd=0, fan_cmd=0, led_cmd='O' WHERE id=1");
    out(['ok' => true]);
  }

  // Manual buzzer on/off (MAINTENANCE)
  if ($action === 'buzzer') {
    $v = ((int)($_POST['value'] ?? 0)) ? 1 : 0;
    $db->query("UPDATE device SET buzzer_cmd=$v WHERE id=1");
    out(['ok' => true]);
  }

  // Manual fan test (MAINTENANCE): 0 off, 1 slow, 2 medium, 3 fast
  if ($action === 'fan') {
    $v = max(0, min(3, (int)($_POST['value'] ?? 0)));
    $db->query("UPDATE device SET fan_cmd=$v WHERE id=1");
    out(['ok' => true]);
  }

  // Manual LED test (MAINTENANCE): O off, G green, Y yellow, R red
  if ($action === 'led') {
    $c = $_POST['value'] ?? 'O';
    if (!in_array($c, ['O', 'G', 'Y', 'R'], true)) { http_response_code(400); out(['error' => 'bad colour']); }
    $db->query("UPDATE device SET led_cmd='$c' WHERE id=1");
    out(['ok' => true]);
  }

  // Switch one sensor's power on/off (MAINTENANCE): sensor P / G / D, value 1 = on, 0 = off
  if ($action === 'power') {
    $bit = ['P' => 1, 'G' => 2, 'D' => 4][$_POST['sensor'] ?? ''] ?? 0;
    if (!$bit) { http_response_code(400); out(['error' => 'bad sensor']); }
    if ((int)($_POST['value'] ?? 0)) $db->query("UPDATE device SET pwr_cmd=(pwr_cmd | $bit) WHERE id=1");
    else                             $db->query("UPDATE device SET pwr_cmd=(pwr_cmd & " . (7 - $bit) . ") WHERE id=1");
    out(['ok' => true]);
  }

  // Ask for a fresh reading of one sensor (MAINTENANCE): A all, P PMS7003, G SGP30, D DHT22
  if ($action === 'read') {
    $sn = $_POST['sensor'] ?? 'A';
    if (!in_array($sn, ['A', 'P', 'G', 'D'], true)) $sn = 'A';
    $db->query("UPDATE device SET read_req=read_req+1, read_sensor='$sn', pwr_cmd=(pwr_cmd | " . ['A' => 7, 'P' => 1, 'G' => 2, 'D' => 4][$sn] . ") WHERE id=1");
    $seq = (int)$db->query("SELECT read_req FROM device WHERE id=1")->fetch_assoc()['read_req'];
    out(['seq' => $seq]);
  }
}

http_response_code(400);
out(['error' => 'unknown action']);
