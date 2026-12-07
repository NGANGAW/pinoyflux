<?php
// Called by the ESP-01S to save one 3-minute reading in the readings table.
require __DIR__ . '/db.php';

if (($_POST['key'] ?? '') !== $API_KEY) {
  http_response_code(403);
  exit("forbidden");
}

function n($k) {
  return (isset($_POST[$k]) && is_numeric($_POST[$k])) ? (float)$_POST[$k] : null;
}

// Device timestamp "YYYY-MM-DDTHH:MM:SS"; fall back to server time if invalid
$ts  = $_POST['ts'] ?? '';
$dt  = DateTime::createFromFormat('Y-m-d\TH:i:s', $ts);
$rec = ($dt && $dt->format('Y-m-d\TH:i:s') === $ts)
       ? $dt->format('Y-m-d H:i:s')
       : date('Y-m-d H:i:s');

$conn = db();

$stmt = $conn->prepare(
  "INSERT INTO readings (recorded_at, pm1, pm25, pm10, eco2, tvoc, temperature, humidity)
   VALUES (?,?,?,?,?,?,?,?)
   ON DUPLICATE KEY UPDATE id = id"
);
$pm1 = n('pm1'); $pm25 = n('pm25'); $pm10 = n('pm10');
$eco2 = n('eco2'); $tvoc = n('tvoc'); $t = n('temp'); $h = n('hum');
$stmt->bind_param("sddddddd", $rec, $pm1, $pm25, $pm10, $eco2, $tvoc, $t, $h);
if (!$stmt->execute()) { http_response_code(500); exit("db error"); }
echo "OK";
