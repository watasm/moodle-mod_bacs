<?php
define('AJAX_SCRIPT', true);

require_once(dirname(__DIR__, 2) . '/config.php');
require_once(__DIR__ . '/lib.php');

$cmid = required_param('id', PARAM_INT);
$cm = get_coursemodule_from_id('bacs', $cmid, 0, false, MUST_EXIST);
require_login($cm->course, false, $cm);
require_capability('mod/bacs:view', context_module::instance($cmid));
require_sesskey();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$config = bacs_submit_ws_config();
echo json_encode(['token' => $config['ws_jwt'] ?? null]);
