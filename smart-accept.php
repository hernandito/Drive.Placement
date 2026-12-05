<?php
// Drive Placement - "Accept current counts" for a SMART alert (Edit panel).
// Stores the drive's CURRENT SMART counts as its new starting point in smart-watch.json, so an
// alert caused by counts going UP clears until they rise again. POST only; unRAID checks
// csrf_token on every POST before this runs. Reads only unRAID's cached SMART report.
header('Content-Type: application/json');
function out($a) { echo json_encode($a); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['status' => 'error', 'message' => 'POST only']);
$name   = (string)($_POST['name'] ?? '');
$serial = (string)($_POST['serial'] ?? '');
if (!preg_match('/^[\w.~-]{1,64}$/', $name) || $serial === '' || strlen($serial) > 128) out(['status' => 'error', 'message' => 'Bad request']);

define('DP_NO_BUILD', true);   // functions only; don't build the whole drive list
require_once '/usr/local/emhttp/plugins/driveplacement/DrivePlacementData.php';

$s = dp_smartRead($name);
if (!$s['ok']) out(['status' => 'error', 'message' => 'No SMART report for this drive yet']);
$w = dp_smartWatchLoad();
$w[$serial] = ['base' => $s['counts'], 'since' => date('Y-m-d')];
dp_smartWatchSave($w);
out(['status' => 'success']);
