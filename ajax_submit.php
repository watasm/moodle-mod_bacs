<?php
define('AJAX_SCRIPT', true);

require_once(dirname(dirname(dirname(__FILE__))) . '/config.php');
require_once(dirname(__FILE__) . '/lib.php');
require_once(dirname(__FILE__) . '/classes/contest.php');

require_login();

$cmid = required_param('id', PARAM_INT);
$task_id = required_param('task_id', PARAM_INT);
$lang_id = required_param('lang_id', PARAM_INT);
$key = required_param('key', PARAM_ALPHANUM); 
$source = optional_param('source', null, PARAM_RAW);

global $USER, $DB;

$submitkey = bacs_generate_submit_key($cmid, $task_id);

if (!hash_equals($submitkey, $key)) {
    die(json_encode(['status' => 'error', 'msg' => 'Security key mismatch']));
}

if (bacs_is_empty_source($source)) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    die(json_encode(['status' => 'error', 'msg' => get_string('emptysource', 'mod_bacs')]));
}

try {
    $contest = new \mod_bacs\contest();
    $contest->queryparamsbacs = (object)['id' => $cmid];
    $contest->pageisallowedforisolatedparticipantbacs = true; 
    $contest->initialize_page('', optional_param('submit_group', null, PARAM_INT));

    $restriction = bacs_submit_restriction($contest, $contest->get_contest_task_by_task_id($task_id));
    if ($restriction) {
        throw new moodle_exception($restriction, 'mod_bacs');
    }

    $recenttime = time() - 60;
    
    $recentsubmits = $DB->count_records_select(
        'bacs_submits', 
        'submit_time > :recenttime AND user_id = :userid', 
        [
            'recenttime' => $recenttime, 
            'userid'     => $USER->id
        ]
    );
    
    if ($recentsubmits > 10) {
        die(json_encode(['status' => 'error', 'msg' => 'Submissions spam penalty']));
    }

    $submitid = bacs_queue_submission($contest, $task_id, $lang_id, $source);
    echo json_encode(['status' => 'ok', 'submit_id' => $submitid]);

} catch (Exception $e) {
    echo json_encode(['status' => 'error', 'msg' => $e->getMessage()]);
}
