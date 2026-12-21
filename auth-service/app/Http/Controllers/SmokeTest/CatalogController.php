<?php

namespace App\Http\Controllers\SmokeTest;

use App\Http\Requests\SmokeTest\SmokeRequest;
use App\Models\SmokeTest\SmokeCase;
use App\Models\SmokeTest\SmokeRun;
use App\Models\SmokeTest\SmokeSuite;
use App\Policies\SmokeTestPolicy;
use App\Services\SmokeTest\SmokeWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CatalogController extends SmokeController
{
    public function overview(SmokeRequest $request)
    {
        return $this->respond([
            'abilities' => $request->abilities, 'user_id' => $request->user()->id,
            'staff' => SmokeTestPolicy::staff()->orderBy('u.name')->get(),
            'modules' => SmokeCase::distinct()->orderBy('module')->pluck('module')
                ->merge(DB::table('smoke_test_items')->distinct()->pluck('module'))->unique()->sort()->values(),
            'environments' => SmokeWorkflow::ENVIRONMENTS,
            'cases' => SmokeCase::count(), 'suites' => SmokeSuite::count(),
            'runs' => SmokeRun::count(), 'open' => SmokeRun::whereNull('finalized_at')->count(),
        ]);
    }

    public function environments(SmokeRequest $request)
    {
        return $this->respond(SmokeWorkflow::ENVIRONMENTS);
    }

    public function cases(SmokeRequest $request)
    {
        $query = SmokeCase::orderBy('code');
        foreach ($request->safe()->only(['priority', 'module']) as $field => $value) {
            $query->where($field, $value);
        }
        if ($env = $request->validated('environment')) {
            $query->whereJsonContains('environments', $env);
        }
        if (($search = $request->validated('search')) !== null) {
            $this->searchColumns($query, ['title', 'module', 'code'], $search);
        }

        return $this->respond($query->paginate($request->integer('per_page', 25)));
    }

    public function suites(SmokeRequest $request)
    {
        $query = SmokeSuite::with('cases:id')->orderBy('name');
        if (($search = $request->validated('search')) !== null) {
            $this->searchColumns($query, ['name'], $search);
        }

        return $this->respond($query->paginate($request->integer('per_page', 25))->through(
            fn ($suite) => $suite->attributesToArray() + ['case_ids' => $suite->cases->modelKeys()]));
    }

    public function createCase(SmokeRequest $request)
    {
        return DB::transaction(function () use ($request) {
            $case = SmokeCase::create($request->validated());
            $this->audit('case.created', 'case', $case->id);

            return $this->respond($case->refresh(), 201);
        });
    }

    public function updateCase(SmokeRequest $request, int $case)
    {
        return DB::transaction(function () use ($request, $case) {
            $record = SmokeCase::lockForUpdate()->findOrFail($case);
            $this->workflow->checkVersion($record, $request->integer('version'));
            $record->fill($request->safe()->except('version'));
            abort_unless($record->isDirty(), 409, 'No case change to save.');
            $record->version++;
            $record->save();
            $this->audit('case.updated', 'case', $case, ['fields' => array_keys($record->getChanges())]);

            return $this->respond($record);
        });
    }

    public function archive(SmokeRequest $request, int $case)
    {
        return DB::transaction(function () use ($request, $case) {
            $record = SmokeCase::lockForUpdate()->findOrFail($case);
            $this->workflow->checkVersion($record, $request->integer('version'));
            $record->delete();
            $this->audit('case.archived', 'case', $case);

            return $this->respond(['id' => $case]);
        });
    }

    public function createSuite(SmokeRequest $request)
    {
        return $this->saveSuite($request, null);
    }

    public function updateSuite(SmokeRequest $request, int $suite)
    {
        return $this->saveSuite($request, $suite);
    }

    private function saveSuite(SmokeRequest $request, ?int $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $suite = $id ? SmokeSuite::lockForUpdate()->findOrFail($id) : new SmokeSuite;
            if ($id) {
                $this->workflow->checkVersion($suite, $request->integer('version'));
            }
            $suite->fill($request->safe()->only('name'));
            $ids = $request->validated('case_ids');
            if ($id) {
                $changed = $ids && collect($ids)->map(fn ($value) => (int) $value)->sort()->values()->all()
                    !== $suite->cases()->withTrashed()->orderBy('smoke_test_cases.id')->pluck('smoke_test_cases.id')->all();
                abort_unless($suite->isDirty() || $changed, 409, 'No suite change to save.');
                $suite->version++;
            }
            $suite->save();
            if ($ids) {
                if (SmokeCase::whereKey($ids)->lockForUpdate()->get(['id'])->count() !== count($ids)) {
                    throw ValidationException::withMessages(['case_ids' => 'Use only active cases.']);
                }
                $suite->cases()->sync($ids);
            }
            $this->audit($id ? 'suite.updated' : 'suite.created', 'suite', $suite->id, ['case_ids' => $ids]);

            return $this->respond($suite->refresh()->attributesToArray() + ['case_ids' => $suite->cases->modelKeys()], $id ? 200 : 201);
        });
    }
}
