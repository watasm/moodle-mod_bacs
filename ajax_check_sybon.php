<?php
define('AJAX_SCRIPT', true);
define('NO_MOODLE_COOKIES', true);

require_once(dirname(__DIR__, 2) . '/config.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/utils.php');
require_once(__DIR__ . '/submit_verdicts.php');

header('Content-Type: application/json; charset=utf-8');
$secret = get_config('mod_bacs', 'ws_secret');
if (!$secret || !hash_equals($secret, $_SERVER['HTTP_X_AUTH_SECRET'] ?? '')) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'msg' => 'Forbidden']);
    exit;
}

$data = json_decode(file_get_contents('php://input'));
$ids = $data->submit_ids ?? [];
if (!is_array($ids) || count($ids) > 100) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'msg' => 'Invalid submission IDs']);
    exit;
}

$ids = array_unique(array_filter($ids, static function ($id) {
    return is_int($id) && $id > 0;
}));
echo json_encode(['status' => 'ok', 'updated_submits' => bacs_get_finished_submit_updates($ids)]);
