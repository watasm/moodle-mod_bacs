<?php

namespace mod_bacs\task;

defined('MOODLE_INTERNAL') || die();

class sybon_submits_processing extends \core\task\adhoc_task
{

    public function get_name(): string
    {
        return 'mod_bacs: Sybon send submits and get results';
    }

    public function execute()
    {
        global $CFG;

        print("Start sybon send");

        require_once($CFG->dirroot . '/mod/bacs/lib.php');
        require_once($CFG->dirroot . '/mod/bacs/utils.php');
        require_once($CFG->dirroot . '/mod/bacs/submit_verdicts.php');


        try {
            \mod_bacs\cron_lib::cron_send(false);
        } catch (\Throwable $e) {
            mtrace('mod_bacs sybon_submits_processing error: ' . $e->getMessage());
        }

        self::kick_if_needed(10, $this->get_id());
    }

    /**
     * Queues a worker while there are submissions to send or poll.
     *
     * @param int $delay Delay before the next run
     * @param int|null $currentid ID of the worker that is about to finish
     */
    public static function kick_if_needed($delay = 0, $currentid = null): void
    {
        global $DB, $CFG;

        require_once($CFG->dirroot . '/mod/bacs/submit_verdicts.php');

        $haspending = $DB->record_exists('bacs_submits', ['result_id' => VERDICT_PENDING]);
        $hasrunning = $DB->record_exists_select(
            'bacs_submits',
            "result_id = :vrun AND sync_submit_id > 0",
            ['vrun' => VERDICT_RUNNING]
        );

        if (!$haspending && !$hasrunning) {
            return;
        }

        self::schedule($delay, $currentid);
    }

    /**
     * Schedules a worker or brings an existing waiting worker forward.
     *
     * @param int $delay Delay before the next run
     * @param int|null $currentid ID of the worker that is about to finish
     */
    public static function schedule($delay = 0, $currentid = null): void {
        global $DB;

        $factory = \core\lock\lock_config::get_lock_factory('cron');
        $task = new self();
        $task->set_next_run_time(time() + $delay);
        $lock = $factory->get_lock('mod_bacs_schedule_submits_processing', 5);
        if (!$lock) {
            \core\task\manager::queue_adhoc_task($task);
            return;
        }

        try {
            // Moodle removes the current record after execute() returns.
            $conditions = 'classname = :classname AND (timestarted IS NULL OR timestarted = 0)';
            if (isset($DB->get_columns('task_adhoc')['attemptsavailable'])) {
                $conditions .= ' AND (attemptsavailable IS NULL OR attemptsavailable > 0)';
            }
            $params = ['classname' => '\\' . self::class];
            if ($currentid) {
                $conditions .= ' AND id <> :currentid';
                $params['currentid'] = $currentid;
            }
            $waiting = $DB->get_records_select('task_adhoc', $conditions, $params, 'nextruntime ASC, id ASC',
                'id, nextruntime', 0, 1);
            $runat = $task->get_next_run_time();
            if ($waiting) {
                $record = reset($waiting);
                if ($record->nextruntime > $runat) {
                    $DB->set_field_select('task_adhoc', 'nextruntime', $runat,
                        'id = :waitingid AND (timestarted IS NULL OR timestarted = 0)', ['waitingid' => $record->id]);
                }
                return;
            }

            \core\task\manager::queue_adhoc_task($task);
        } finally {
            $lock->release();
        }
    }
}
