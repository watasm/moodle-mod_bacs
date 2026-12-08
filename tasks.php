<?php
// This file is part of Moodle - http://moodle.org/.
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License.
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Description
 *
 * @package    mod_bacs
 * @copyright  SybonTeam, sybon.org
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_bacs\contest;
use mod_bacs\output\tasklist;

require_once(dirname(dirname(dirname(__FILE__))) . '/config.php');
require_once(dirname(__FILE__) . '/lib.php');
require_once(dirname(__FILE__) . '/utils.php');
require_once(dirname(__FILE__) . '/locale_utils.php');

require_login();

$status_task_id = optional_param('task_status', 0, PARAM_INT);
$status_all = optional_param('task_status_all', false, PARAM_BOOL);
$readgroup = ($status_task_id || $status_all) ? optional_param('status_group', null, PARAM_INT) : null;
$contest = new contest();
$contest->pageisallowedforisolatedparticipantbacs = true;
$contest->initialize_page('', $readgroup);

$contest->pageurlbacs = new moodle_url('/mod/bacs/tasks.php',['id' => $contest->coursemodule->id]);

if ($status_task_id || $status_all) {
    if ($status_task_id && !$contest->get_contest_task_by_task_id($status_task_id)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $statuses = tasklist::get_task_statuses($contest, $status_task_id);
    echo json_encode($status_task_id ? $statuses[$status_task_id] : (object)$statuses);
    exit;
}

echo $OUTPUT->header();

$contest->aceeditorshownbacs = true;
$contest->print_contest_header('tasks');

$contest->prepare_last_used_lang();

$tasklist = new tasklist();

$now = time();
$recenttime = $now - 5 * 60;
$tasklist->recentsubmitsbacs = $DB->count_records_select(
    'bacs_submits', 
    'submit_time > :recenttime AND user_id = :userid', 
    ['recenttime' => $recenttime, 'userid' => $USER->id]
);

$tasklist->coursemoduleidbacs = $contest->coursemodule->id;
$tasklist->usercapabilitiesbacs = $contest->usercapabilitiesbacs;
$tasklist->showpointsbacs       = $contest->get_show_points();
$tasklist->showmaxpointsbacs    = !empty($contest->bacs->show_max_points);

$target_task_id = optional_param('task_id', 0, PARAM_INT);
$taskstatuses = tasklist::get_task_statuses($contest);

foreach ($contest->tasks as $task) {
    $tasklisttask = new stdClass();

    $tasklisttask->is_target_task = ($task->task_id == $target_task_id);

    $tasklisttask->show_max_points_setting = !empty($contest->bacs->show_max_points);

    $tasklisttask->statement_urls = bacs_get_statement_urls($task);
    $tasklisttask->is_multi_statements = count($tasklisttask->statement_urls) > 1;
    $tasklisttask->statement_url = bacs_get_localized_statement_url($task);

    $tasklisttask->statement_format = $task->statement_format;
    $tasklisttask->name = bacs_get_localized_name($task);
    $tasklisttask->letter = $task->letter;
    $tasklisttask->task_id = $task->task_id;
    $tasklisttask->task_order = $task->task_order;
    $tasklisttask->is_missing = $task->is_missing;
    $tasklisttask->langs = $contest->langs;

    if ($tasklisttask->statement_url && in_array(strtolower($task->statement_format ?? ''), ['doc', 'docx'], true)) {
        $tasklisttask->statement_viewer_url = 'https://docs.google.com/viewer?url=' . rawurlencode($tasklisttask->statement_url);
    }


    $showsubmitsspamwarning = ($tasklist->recentsubmitsbacs > 40);
    $showsubmitsspampenalty = ($tasklist->recentsubmitsbacs > 50);

    $tasklisttask->can_submit = true;
    $tasklisttask->can_submit_message = "";

    if ($showsubmitsspamwarning) {
        $tasklisttask->can_submit_message = "<div class='alert alert-warning text-center' role='alert'>" .
            get_string('submissionsspamwarning', 'mod_bacs') .
            "</div>";
    }

    $restriction = bacs_submit_restriction($contest, $task);
    if ($showsubmitsspampenalty && (!$restriction || $restriction === 'nopermissiontosubmit')) {
        $restriction = 'submissionsspampenalty';
    }
    if ($restriction) {
        $tasklisttask->can_submit = false;
        $severity = in_array($restriction, ['changegrouptosubmit', 'upsolvingisdisabled'], true) ? 'warning' : 'danger';
        $tasklisttask->can_submit_message = "<div class='alert alert-$severity text-center' role='alert'>" .
            get_string($restriction, 'mod_bacs') . "</div>";
    }

    $max_points = 0;
    if (!empty($task->test_points)) {
        $points_array = explode(',', $task->test_points);
        foreach ($points_array as $p) { $max_points += (int)$p; }
    } else {
        $max_points = 100;
    }
    $tasklisttask->max_points = $max_points;

    foreach ($taskstatuses[$task->task_id] as $field => $value) {
        $tasklisttask->$field = $value;
    }

    $tasklisttask->time_formatted = format_time_consumed($task->time_limit_millis);
    $tasklisttask->memory_formatted = format_memory_consumed($task->memory_limit_bytes);

    $tasklisttask->change_lang_js = "aceeditsessions[$task->task_order].session.setMode(
        'ace/mode/' + document.getElementById('acelangselect$task->task_order')
            .options[document.getElementById('acelangselect$task->task_order').selectedIndex]
            .dataset
            .acemode
    );";

    $tasklisttask->submit_onclick_js = "
        document.getElementById('sendbuttonlocked$task->task_order').classList.add('d-inline-block');
        document.getElementById('sendbutton$task->task_order').classList.add('d-none');
    ";

    if ($tasklisttask->can_submit) {
        $prepareaceeditorjs = "prepare_editor($task->task_order)";
    } else {
        $prepareaceeditorjs = '';
    }

    $tasklisttask->td_toggle_attr = "
        data-bs-toggle='collapse'
        data-bs-target='#collapse$task->task_order'
        data-toggle='collapse'
        data-target='#collapse$task->task_order'
        onclick='$prepareaceeditorjs'
    ";

    $tasklisttask->submit_key = bacs_generate_submit_key($contest->coursemodule->id, $task->task_id);

    $tasklist->add_task($tasklisttask);
}

$tasklist->contestidbacs = $contest->bacs->id;
$tasklist->groupidbacs = (int)$contest->currentgroupidbacs;

print $contest->bacsoutput->render($tasklist);


echo $OUTPUT->footer();
