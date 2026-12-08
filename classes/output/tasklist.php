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

namespace mod_bacs\output;

use renderable;
use renderer_base;
use templatable;
use stdClass;

/**
 * Class tasklist
 * @package mod_bacs
 */
class tasklist implements renderable, templatable {

    /**
     * @var mixed
     */
    public $showmaxpointsbacs;
    /**
     * @var mixed
     */
    public $contestidbacs;
    /** @var int */
    public $groupidbacs;
    /**
     * @var mixed
     */
    public $cansubmitbacs;
    /**
     * @var mixed
     */
    public $cansubmitmessagebacs;
    /**
     * @var mixed
     */
    public $recentsubmitsbacs;
    /**
     * @var mixed
     */
    public $showpointsbacs;

    /**
     * @var mixed
     */
    public $coursemoduleidbacs;
    /**
     * @var mixed
     */
    public $usercapabilitiesbacs;
    /**
     * @var mixed
     */
    public $tasks = [];

    /**
     *
     */
    public function __construct() {
    }

    /**
     * This function
     * @param object $task
     * @return void
     */
    public function add_task($task) {
        $this->tasks[] = $task;
    }

    /**
     * Gets the current user's task statuses in the selected contest group.
     *
     * @param \mod_bacs\contest $contest Current contest
     * @param int $taskid Task ID, or zero to include every task in the contest
     * @return array
     */
    public static function get_task_statuses($contest, $taskid = 0): array {
        global $DB, $USER;

        $conditions = [
            'contest_id' => $contest->bacs->id,
            'user_id' => $USER->id,
        ];
        if ($taskid) {
            $conditions['task_id'] = $taskid;
        }
        if ($contest->currentgroupidbacs != 0) {
            $conditions['group_id'] = $contest->currentgroupidbacs;
        }

        $submits = $DB->get_records('bacs_submits', $conditions, 'submit_time DESC, id DESC',
            'id, task_id, result_id, test_num_failed, points, judge_attempt');
        $bytask = [];
        foreach ($submits as $submit) {
            $bytask[$submit->task_id][] = $submit;
        }
        $taskids = $taskid ? [$taskid] : array_column($contest->tasks, 'task_id');
        $statuses = [];
        foreach ($taskids as $id) {
            $statuses[$id] = self::summarise_submits($bytask[$id] ?? []);
        }
        return $statuses;
    }

    /**
     * Builds one task status from its submissions in newest-first order.
     *
     * @param array $submits Task submissions
     * @return array
     */
    private static function summarise_submits(array $submits): array {
        $points = 0;
        $pending = [];
        $latestpending = null;
        $best = null;
        foreach ($submits as $submit) {
            $points = max($points, (int)$submit->points);
            if ($submit->result_id == VERDICT_PENDING || $submit->result_id == VERDICT_RUNNING) {
                $latestpending = $latestpending ?? $submit;
                $pending[] = ['submit_id' => (int)$submit->id, 'judge_attempt' => (int)$submit->judge_attempt];
            } else if ($best === null ||
                    ($best->result_id != VERDICT_ACCEPTED && $submit->result_id == VERDICT_ACCEPTED)) {
                $best = $submit;
            }
        }

        $shown = $latestpending ?? $best;
        $status = $shown ? format_verdict($shown->result_id) : '-';
        if (!$latestpending && $shown && $shown->result_id != VERDICT_ACCEPTED && $shown->test_num_failed !== null) {
            $status .= ' - ' . ($shown->test_num_failed + 1);
        }

        return [
            'points' => $submits ? $points : '-',
            'current_status' => $status,
            'tr_color_class' => $shown ? bacs_verdict_to_css_class($shown->result_id) : 'verdict-none',
            'best_submit_id' => $shown ? (int)$shown->id : false,
            'has_pending' => !empty($pending),
            'pending_submits' => $pending,
        ];
    }

    /**
     * This function
     * @param renderer_base $output
     * @return stdClass
     */
    public function export_for_template(renderer_base $output) {

        foreach ($this->tasks as $task) {
            $task->show_points = $this->showpointsbacs;
        }

        $data = new stdClass();

        $data->user_capability_readtasks = $this->usercapabilitiesbacs->readtasks;

        $data->tasks              = $this->tasks;
        $data->can_submit         = $this->cansubmitbacs;
        $data->can_submit_message = $this->cansubmitmessagebacs;
        $data->coursemodule_id    = $this->coursemoduleidbacs;
        $data->show_points        = $this->showpointsbacs;
        $data->show_max_points_setting = $this->showmaxpointsbacs;

        $data->contest_id = $this->contestidbacs;
        $data->group_id = $this->groupidbacs;

        return (object)((array)$data + bacs_submit_ws_config());
    }
}
