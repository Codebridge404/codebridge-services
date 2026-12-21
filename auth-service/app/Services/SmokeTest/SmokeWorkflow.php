<?php

namespace App\Services\SmokeTest;

use App\Models\SmokeTest\SmokeCase;
use App\Models\SmokeTest\SmokeItem;
use App\Models\SmokeTest\SmokeResult;
use App\Models\SmokeTest\SmokeRun;
use App\Models\SmokeTest\SmokeSuite;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

final class SmokeWorkflow
{
    public const ENVIRONMENTS = ['staging', 'local'];

    // Call mutations inside the controller transaction, always locking the run before the item.
    public function create(array $data, int $actor): SmokeRun
    {
        if (isset($data['parent_id'])) {
            SmokeRun::findOrFail($data['parent_id']);
        }
        $suite = isset($data['suite_id']) ? SmokeSuite::lockForUpdate()->findOrFail($data['suite_id']) : null;
        $ids = $suite?->cases()->withTrashed()->pluck('smoke_test_cases.id')->all() ?? $data['case_ids'];
        $cases = SmokeCase::whereKey($ids)->orderBy('code')->lockForUpdate()->get();
        if ($cases->isEmpty() || $cases->count() !== count($ids) || count($ids) > 200) {
            throw ValidationException::withMessages(['case_ids' => 'Select 1 to 200 distinct active cases.']);
        }
        foreach ($cases as $case) {
            if (! in_array($data['environment'], $case->environments, true)) {
                throw ValidationException::withMessages(['environment' => "{$case->code} is unavailable in this environment."]);
            }
        }
        $run = SmokeRun::create(Arr::only($data, ['branch', 'commit_sha', 'environment', 'submission_id', 'parent_id']) + [
            'tester_id' => $data['tester_id'] ?? $actor, 'creator_id' => $actor, 'suite_name' => $suite?->name, 'started_at' => now(),
        ]);
        foreach ($cases as $case) {
            $item = $run->items()->create($case->only(['code', 'priority', 'module', 'title']) + [
                'case_id' => $case->id, 'snapshot' => $case->only(['steps', 'prerequisites', 'expected_result', 'cleanup', 'environments', 'version']),
            ]);
            $item->attempts()->create(['attempt' => 1, 'status' => 'pending']);
        }

        return $run->refresh();
    }

    public function lockRun(int $id, ?int $version = null): SmokeRun
    {
        $run = SmokeRun::lockForUpdate()->findOrFail($id);
        abort_if($run->finalized_at, 409, 'This run is finalized. Create a follow-up run.');
        if ($version !== null) {
            $this->checkVersion($run, $version);
        }

        return $run;
    }

    public function checkVersion($model, int $version): void
    {
        abort_if($model->version !== $version, 409, 'This record changed. Refresh before editing.');
    }

    public function current(int $runId, int $itemId, int $version): SmokeResult
    {
        $run = $this->lockRun($runId);
        $item = $run->items()->lockForUpdate()->findOrFail($itemId);
        $this->checkVersion($item, $version);
        // Conditional writes also guard stores without SELECT FOR UPDATE.
        abort_unless(SmokeItem::whereKey($itemId)->where('version', $version)->increment('version'), 409, 'Stale item version.');
        $run->increment('version');

        return $item->attempts()->reorder('attempt', 'desc')->lockForUpdate()->firstOrFail();
    }

    public function change(SmokeResult $result, array $data, int $actor): void
    {
        $fields = Arr::only($data, ['status', 'actual_result', 'reason', 'bug_reference', 'assignee_id', 'trace_id']);
        if (! $fields) {
            throw ValidationException::withMessages(['status' => 'Supply a change.']);
        }
        $closed = ! in_array($result->status, Readiness::OPEN, true);
        if ($closed && array_intersect_key($fields, array_flip(['status', 'actual_result', 'reason']))) {
            abort(409, 'Completed outcomes are immutable. Start a retest.');
        }
        if (isset($fields['status']) && ! in_array($fields['status'], ['in_progress', 'passed', 'failed', 'blocked', 'skipped'], true)) {
            throw ValidationException::withMessages(['status' => 'Use a new attempt to retest.']);
        }
        $result->fill($fields);
        if (in_array($result->status, ['passed', 'failed'], true) && blank($result->actual_result)) {
            throw ValidationException::withMessages(['actual_result' => 'An actual result is required.']);
        }
        if (in_array($result->status, ['blocked', 'skipped'], true) && blank($result->reason)) {
            throw ValidationException::withMessages(['reason' => 'Explain why this case could not run.']);
        }
        abort_unless($result->isDirty(), 409, 'No change to record.');
        if (! $closed && $result->isDirty(['status', 'actual_result', 'reason'])) {
            $result->recorded_by = $actor;
        }
        $result->save();
    }

    public function retry(SmokeResult $result): SmokeResult
    {
        abort_unless(in_array($result->status, ['failed', 'blocked', 'skipped'], true), 409, 'Only failed, skipped or blocked cases can be retested.');

        return SmokeItem::findOrFail($result->item_id)->attempts()->create([
            'attempt' => $result->attempt + 1, 'status' => 'retest', 'assignee_id' => $result->assignee_id, 'bug_reference' => $result->bug_reference,
        ]);
    }

    public function finalize(int $id, int $version, int $actor): SmokeRun
    {
        $run = $this->lockRun($id, $version);
        $metrics = Readiness::calculate($run->items()->with('latest')->get());
        abort_unless($metrics['complete'], 409, 'Finish every selected case before finalizing.');
        $run->finalized_at = now();
        $run->finalized_by = $actor;
        $run->version++;
        $run->save();

        return $run;
    }
}
