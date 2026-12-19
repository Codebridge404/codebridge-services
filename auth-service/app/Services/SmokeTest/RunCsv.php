<?php

namespace App\Services\SmokeTest;

use App\Models\SmokeTest\SmokeRun;

final class RunCsv
{
    public function write(SmokeRun $run): void
    {
        $out = fopen('php://output', 'wb');
        $row = function (array $values) use ($out) {
            $data = array_map(static function ($value) {
                $text = (string) $value;

                return preg_match('/^[\p{Z}\p{C}]*[=+@\-＝＋＠－]|^[\t\r\n]/u', $text) ? "'".$text : $text;
            }, $values);
            fputcsv($out, $data, ',', '"', '', "\r\n");
        };
        $row(['Run', 'Parent', 'Environment', 'Branch', 'Commit', 'Tester ID', 'Creator ID', 'Started UTC', 'Finalized UTC', 'Code', 'Priority', 'Module', 'Title', 'Prerequisites', 'Steps', 'Expected', 'Cleanup', 'Attempt', 'Latest', 'Status', 'Actual', 'Reason', 'Bug', 'Trace', 'Developer ID', 'Recorded by', 'Updated UTC', 'Comments', 'Attachment IDs']);
        foreach ($run->items as $item) {
            $snapshot = $item->snapshot;
            foreach ($item->attempts as $result) {
                $row([$run->id, $run->parent_id, $run->environment, $run->branch, $run->commit_sha, $run->tester_id, $run->creator_id,
                    $run->started_at->toISOString(), $run->finalized_at?->toISOString(), $item->code, $item->priority, $item->module, $item->title,
                    $snapshot['prerequisites'], implode("\n", $snapshot['steps']), $snapshot['expected_result'], $snapshot['cleanup'],
                    $result->attempt, $item->attempts->last()->is($result) ? 'yes' : 'no', $result->status, $result->actual_result, $result->reason,
                    $result->bug_reference, $result->trace_id, $result->assignee_id, $result->recorded_by, $result->updated_at->toISOString(),
                    $result->comments->pluck('body')->implode("\n"), $result->attachments->pluck('id')->implode(' ')]);
            }
        }
        fclose($out);
    }
}
