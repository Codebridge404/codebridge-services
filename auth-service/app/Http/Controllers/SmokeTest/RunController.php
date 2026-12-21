<?php

namespace App\Http\Controllers\SmokeTest;

use App\Http\Requests\SmokeTest\SmokeRequest;
use App\Http\Resources\SmokeTest\RunResource;
use App\Models\SmokeTest\SmokeRun;
use App\Services\SmokeTest\RunCsv;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class RunController extends SmokeController
{
    private const HISTORY = ['attempts.comments', 'attempts.attachments'];

    private function filterItems($query, SmokeRequest $request, bool $search = true): void
    {
        foreach ($request->safe()->only(['priority', 'module']) as $field => $value) {
            $query->where($field, $value);
        }
        if ($search && ($term = $request->validated('search')) !== null) {
            $this->searchColumns($query, ['code', 'title', 'module'], $term);
        }
        if ($filters = $request->safe()->only(['assignee_id', 'status'])) {
            $query->whereHas('latest', fn ($last) => $last->where($filters));
        }
    }

    public function runs(SmokeRequest $request)
    {
        $query = SmokeRun::with(['items:id,run_id,code,priority', 'items.latest:smoke_test_results.id,smoke_test_results.item_id,smoke_test_results.attempt,smoke_test_results.status'])->latest('id');
        if ($request->boolean('open')) {
            $query->whereNull('finalized_at');
        }
        if ($env = $request->validated('environment')) {
            $query->where('environment', $env);
        }
        if ($request->hasAny(['module', 'priority', 'status', 'assignee_id'])) {
            $query->whereHas('items', fn ($items) => $this->filterItems($items, $request, false));
        }
        if (($term = $request->validated('search')) !== null) {
            $query->where(function ($q) use ($term, $request) {
                $this->searchColumns($q, ['branch', 'commit_sha', 'suite_name'], $term);
                $q->orWhereHas('items', fn ($items) => $this->filterItems($items, $request));
                if (ctype_digit($term)) {
                    $q->orWhere('id', (int) $term);
                }
            });
        }

        return $this->respond($query->paginate(min(50, $request->integer('per_page', 15)))->through(fn ($run) => (new RunResource($run))->resolve($request)));
    }

    public function show(SmokeRequest $request, int $run)
    {
        $record = SmokeRun::findOrFail($run);
        $items = $record->items()->with(self::HISTORY)->get();
        foreach ($items as $item) {
            $item->setRelation('latest', $item->attempts->last())->makeHidden('latest');
        }
        $record->setRelation('items', $items);

        return $this->respond((new RunResource($record))->resolve($request) + ['items' => $items]);
    }

    public function results(SmokeRequest $request, int $run)
    {
        $record = SmokeRun::findOrFail($run);
        $query = $record->items()->with(self::HISTORY);
        if (($env = $request->validated('environment')) && $record->environment !== $env) {
            $query->whereRaw('1=0');
        }
        $this->filterItems($query, $request);

        return $this->respond($query->paginate($request->integer('per_page', 25)));
    }

    public function start(SmokeRequest $request)
    {
        try {
            return DB::transaction(function () use ($request) {
                $run = $this->workflow->create($request->validated(), $request->user()->id);
                $this->audit('run.started', 'run', $run->id, ['tester_id' => $run->tester_id, 'parent_id' => $run->parent_id]);

                return $this->respond(new RunResource($run->load('items.latest')), 201);
            });
        } catch (UniqueConstraintViolationException $e) {
            if (SmokeRun::where('submission_id', $request->validated('submission_id'))->exists()) {
                abort(409, 'Run already submitted.');
            }
            throw $e;
        }
    }

    public function change(SmokeRequest $request, int $run, int $item)
    {
        return DB::transaction(function () use ($request, $run, $item) {
            $result = $this->workflow->current($run, $item, $request->integer('version'));
            $previous = $result->assignee_id;
            $this->workflow->change($result, $request->validated(), $request->user()->id);
            $this->audit('result.updated', 'result', $result->id, ['status' => $result->status, 'fields' => array_keys($result->getChanges())]);
            if ($result->wasChanged('assignee_id')) {
                $this->audit('result.assigned', 'result', $result->id, ['from' => $previous, 'to' => $result->assignee_id]);
            }

            return $this->respond($result);
        });
    }

    public function retry(SmokeRequest $request, int $run, int $item)
    {
        return DB::transaction(function () use ($request, $run, $item) {
            $previous = $this->workflow->current($run, $item, $request->integer('version'));
            $result = $this->workflow->retry($previous);
            $this->audit('result.retested', 'result', $result->id, ['previous' => $previous->id]);

            return $this->respond($result->refresh(), 201);
        });
    }

    public function finalize(SmokeRequest $request, int $run)
    {
        return DB::transaction(function () use ($request, $run) {
            $record = $this->workflow->finalize($run, $request->integer('version'), $request->user()->id);
            $this->audit('run.finalized', 'run', $run);

            return $this->respond(new RunResource($record->load('items.latest')));
        });
    }

    public function export(SmokeRequest $request, int $run, RunCsv $csv)
    {
        $record = DB::transaction(function () use ($run) {
            $record = SmokeRun::lockForUpdate()->findOrFail($run);
            $record->load('items.attempts.comments', 'items.attempts.attachments');
            $this->audit('run.exported', 'run', $run, ['version' => $record->version]);

            return $record;
        });

        return response()->streamDownload(fn () => $csv->write($record), "smoke-run-$run.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
