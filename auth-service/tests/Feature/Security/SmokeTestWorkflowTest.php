<?php

namespace Tests\Feature\Security;

use App\Models\Auth\User;
use App\Models\SmokeTest\SmokeCase;
use App\Services\SmokeTest\Readiness;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SmokeTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SmokeTestWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/super-admin/smoke-tests';

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleSeeder::class, SmokeTestSeeder::class]);
        $this->staff = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        Sanctum::actingAs($this->staff, ['*']);
    }

    private function payload(array $fields = []): array
    {
        return $fields + ['submission_id' => (string) Str::uuid(), 'environment' => 'staging', 'branch' => 'qa/fixture', 'commit_sha' => 'ab100fc',
            'case_ids' => SmokeCase::whereIn('code', ['SM-001', 'SM-006'])->pluck('id')->all()];
    }

    private function start(): string
    {
        $id = $this->postJson(self::API.'/runs', $this->payload())->assertCreated()
            ->assertJsonPath('data.summary.counts.pending', 2)->json('data.id');

        return self::API.'/runs/'.$id;
    }

    public function test_entire_seed_suite_starts_pending_with_paginated_snapshots(): void
    {
        $suite = $this->getJson(self::API.'/suites')->assertOk()->assertJsonCount(60, 'data.0.case_ids')->json('data.0.id');
        $payload = $this->payload(['suite_id' => $suite]);
        unset($payload['case_ids']);
        $id = $this->postJson(self::API.'/runs', $payload)->assertCreated()
            ->assertJsonPath('data.summary.total', 60)
            ->assertJsonPath('data.summary.counts.pending', 60)
            ->assertJsonPath('data.summary.counts.passed', 0)
            ->assertJsonPath('data.summary.complete', false)
            ->assertJsonPath('data.summary.readiness', 'blocked')->json('data.id');
        $run = self::API.'/runs/'.$id;
        $this->getJson($run.'/results?per_page=15&page=4')->assertOk()
            ->assertJsonPath('meta.last_page', 4)->assertJsonPath('data.14.code', 'SM-060');
        $items = $this->getJson($run)->assertOk()->assertJsonCount(60, 'data.items')->json('data.items');
        $this->assertSame(array_map(fn ($i) => sprintf('SM-%03d', $i), range(1, 60)), array_column($items, 'code'));
        foreach ($items as $item) {
            $snapshot = $item['snapshot'];
            $this->assertTrue(count($snapshot['steps']) >= 3 && filled($snapshot['prerequisites'])
                && filled($snapshot['cleanup']) && filled($snapshot['expected_result'])
                && $snapshot['environments'] === ['staging'], $item['code']);
        }
    }

    public function test_acceptance_and_history(): void
    {
        $run = $this->start();
        [$a,$b] = $this->getJson($run)->assertOk()->json('data.items');
        $this->patchJson($run.'/items/'.$a['id'], ['version' => 1, 'status' => 'passed', 'actual_result' => 'Fixture A matched'])->assertOk();
        $path = $run.'/items/'.$b['id'];
        $this->patchJson($path, ['version' => 1, 'status' => 'failed', 'actual_result' => '=FAKE()', 'assignee_id' => $this->staff->id, 'bug_reference' => 'QA-9', 'trace_id' => 'test-001'])->assertOk();
        $this->getJson($run)->assertJsonPath('data.summary.passed_percent', 50)->assertJsonPath('data.summary.failed_percent', 50)
            ->assertJsonPath('data.summary.readiness', 'blocked')->assertJsonPath('data.summary.blocking', ['SM-006']);
        $this->getJson(self::API.'/runs?status=failed&assignee_id='.$this->staff->id.'&module=Authentication&environment=staging&priority=P0&search=SM-006')->assertJsonPath('meta.total', 1);
        $this->getJson($run.'/results?status=failed')->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'SM-006');
        $note = self::API.'/results/'.$b['attempts'][0]['id'].'/comments';
        $this->postJson($note, ['version' => 2, 'body' => '@fixture'])->assertCreated();
        $this->postJson($path.'/attempts', ['version' => 3])->assertCreated()->assertJsonPath('data.status', 'retest');
        $this->postJson($note, ['version' => 4, 'body' => 'stale'])->assertConflict();
        $this->patchJson($path, ['version' => 4, 'status' => 'passed', 'actual_result' => 'Fixture B matched'])->assertOk();
        $this->getJson(self::API.'/runs?status=failed')->assertJsonPath('meta.total', 0);
        $record = $this->getJson($run)->assertJsonPath('data.summary.passed_percent', 100)->assertJsonPath('data.summary.readiness', 'ready')
            ->assertJsonPath('data.summary.attempts', 3)->assertJsonPath('data.summary.total', 2)->assertJsonPath('data.items.1.attempts.0.comments.0.body', '@fixture')->json('data');
        $this->postJson($run.'/finalize', ['version' => 1])->assertConflict();
        $this->postJson($run.'/finalize', ['version' => $record['version']])->assertOk();
        $this->patchJson($path, ['version' => 5, 'assignee_id' => null])->assertConflict();
        $this->postJson($path.'/attempts', ['version' => 5])->assertConflict();
        $this->postJson(self::API.'/results/'.$record['items'][1]['attempts'][1]['id'].'/comments', ['version' => 5, 'body' => 'locked'])->assertConflict();
        $this->postJson(self::API.'/runs', $this->payload(['parent_id' => $record['id']]))->assertCreated()->assertJsonPath('data.parent_id', $record['id']);
        $csv = $this->getJson($run.'/export')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=FAKE()", $csv);
        $this->assertStringContainsString("'@fixture", $csv);
        $this->assertSame(2, substr_count($csv, 'SM-006'));
        foreach (['run.exported', 'result.assigned', 'result.updated', 'run.finalized'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'smoke.'.$action]);
        }
    }

    public function test_catalog_and_snapshots_survive_edits_and_reseeding(): void
    {
        $this->getJson(self::API.'/overview')->assertOk()->assertJsonPath('data.cases', 60)->assertJsonCount(12, 'data.modules')->assertJsonCount(5, 'data.abilities');
        $this->getJson(self::API.'/environments')->assertOk()->assertJsonPath('data.0', 'staging');
        $original = $this->getJson(self::API.'/cases?search=SM-001&environment=staging&priority=P0')->assertJsonPath('meta.total', 1)->json('data.0');
        $this->getJson(self::API.'/cases?environment=local')->assertJsonPath('meta.total', 0);
        $case = self::API.'/cases/'.$original['id'];
        $new = ['code' => 'SM-081', 'title' => 'New case'] + collect($original)->except('id', 'version')->all();
        $created = $this->postJson(self::API.'/cases', $new)->assertCreated()->json('data');
        $this->postJson(self::API.'/cases', $new)->assertUnprocessable();
        $suite = $this->postJson(self::API.'/suites', ['name' => 'Quick', 'case_ids' => [$created['id']]])->assertCreated()->json('data.id');
        $this->patchJson(self::API."/suites/$suite", ['case_ids' => [$original['id']], 'version' => 1])->assertOk();
        $this->patchJson(self::API."/suites/$suite", ['name' => 'Stale', 'version' => 1])->assertConflict();
        $this->getJson(self::API.'/suites?search=Quick')->assertJsonPath('data.0.case_ids', [$original['id']]);
        $payload = $this->payload(['suite_id' => $suite]);
        $this->postJson(self::API.'/runs', $payload)->assertUnprocessable();
        unset($payload['case_ids']);
        $id = $this->postJson(self::API.'/runs', $payload)->assertCreated()->assertJsonPath('data.summary.total', 1)->json('data.id');
        $this->patchJson($case, ['code' => 'SM-777', 'version' => 1])->assertUnprocessable();
        $this->patchJson($case, ['priority' => 'P1', 'steps' => ['Custom QA step'], 'version' => 1])->assertOk();
        $this->patchJson($case, ['priority' => 'P0', 'version' => 1])->assertConflict();
        $this->seed(SmokeTestSeeder::class);
        $this->assertSame(['Custom QA step'], SmokeCase::find($original['id'])->steps);
        $this->deleteJson($case, ['version' => 2])->assertOk();
        $this->seed(SmokeTestSeeder::class);
        $this->assertSoftDeleted('smoke_test_cases', ['code' => 'SM-001']);
        $this->postJson(self::API.'/runs', ['submission_id' => (string) Str::uuid()] + $payload)->assertUnprocessable();
        $this->getJson(self::API.'/runs/'.$id)->assertJsonPath('data.items.0.priority', 'P0')->assertJsonPath('data.items.0.snapshot.steps', $original['steps']);
    }

    public function test_invalid_outcomes_duplicate_requests_ownership_and_stale_edits(): void
    {
        $runs = self::API.'/runs';
        foreach ([['case_ids' => []], ['case_ids' => [1, 1]], ['environment' => 'local'], ['environment' => 'production'], ['branch' => 'https://invalid.test/'], ['tester_id' => 999]] as $invalid) {
            $this->postJson($runs, $this->payload($invalid))->assertUnprocessable();
        }
        $payload = $this->payload();
        $id = $this->postJson($runs, $payload)->assertCreated()->json('data.id');
        $this->postJson($runs, $payload)->assertUnprocessable();
        $run = $runs.'/'.$id;
        $item = $this->getJson($run)->json('data.items.0');
        $path = '/items/'.$item['id'];
        $this->patchJson($this->start().$path, ['version' => 1, 'status' => 'in_progress'])->assertNotFound();
        $this->postJson($run.'/finalize', ['version' => 1])->assertConflict();
        $this->postJson($run.$path.'/attempts', ['version' => 1])->assertConflict();
        foreach (['passed', 'failed', 'retest', 'pending', 'skipped', 'blocked', 'invalid'] as $status) {
            $this->patchJson($run.$path, ['version' => 1, 'status' => $status])->assertUnprocessable();
        }
        foreach (['Authorization: Bearer test-only', 'password=example', 'someone@example.org', '+855 12345678', 'eyJfake.fake.fake', '<script>test</script>'] as $unsafe) {
            $this->patchJson($run.$path, ['version' => 1, 'actual_result' => $unsafe])->assertUnprocessable();
        }
        $this->patchJson($run.$path, ['version' => 1, 'status' => 'in_progress'])->assertOk();
        $this->patchJson($run.$path, ['version' => 1, 'status' => 'passed', 'actual_result' => 'Late edit'])->assertConflict();
        $this->patchJson($run.$path, ['version' => 2, 'status' => 'blocked', 'reason' => 'Missing fixture'])->assertOk();
        $this->patchJson($run.$path, ['version' => 3, 'status' => 'passed', 'actual_result' => 'Overwrite'])->assertConflict();
        $this->assertDatabaseHas('smoke_test_results', ['item_id' => $item['id'], 'status' => 'blocked', 'attempt' => 1, 'actual_result' => null]);
        $this->assertFalse(DB::table('api_request_logs')->where('path', 'like', '%smoke-tests%')->whereNotNull('request_data')->exists());
    }

    public function test_private_evidence(): void
    {
        $disk = Storage::fake('local');
        $run = $this->start();
        $item = $this->getJson($run)->json('data.items.0');
        $url = self::API.'/results/'.$item['attempts'][0]['id'].'/attachments';
        $data = ['version' => 1, 'reviewed' => true];
        foreach ([UploadedFile::fake()->createWithContent('bad.png', '<svg/>'), UploadedFile::fake()->image('big.png')->size(4097)] as $file) {
            $this->postJson($url, $data + ['screenshot' => $file])->assertUnprocessable();
        }
        $image = UploadedFile::fake()->image('private.png');
        $this->postJson($url, ['version' => 1, 'screenshot' => $image])->assertUnprocessable();
        $id = $this->postJson($url, $data + ['screenshot' => $image])->assertCreated()->assertJsonMissingPath('data.path')->json('data.id');
        $this->postJson($url, ['version' => 2, 'reviewed' => true, 'screenshot' => $image])->assertConflict();
        $disk->assertExists(DB::table('smoke_test_attachments')->value('path'));
        $this->assertCount(1, $disk->allFiles());
        $path = $run.'/items/'.$item['id'];
        $this->patchJson($path, ['version' => 2, 'status' => 'failed', 'actual_result' => 'Synthetic mismatch'])->assertOk();
        $this->postJson($path.'/attempts', ['version' => 3])->assertCreated();
        $this->getJson($run)->assertOk()->assertJsonPath('data.items.0.attempts.0.attachments.0.id', $id)
            ->assertJsonCount(0, 'data.items.0.attempts.1.attachments');
        $this->postJson($url, ['version' => 4, 'reviewed' => true, 'screenshot' => $image])->assertConflict();
        $this->assertCount(1, $disk->allFiles());
        $download = self::API.'/attachments/'.$id;
        $response = $this->getJson($download)->assertOk()->assertDownload("screenshot-$id.webp");
        $this->assertSame('image/webp', getimagesizefromstring($response->streamedContent())['mime']);
        $disk->put('unrelated.webp', 'private');
        foreach (['unrelated.webp', 'smoke-tests/../unrelated.webp'] as $invalid) {
            DB::table('smoke_test_attachments')->where('id', $id)->update(['path' => $invalid]);
            $this->getJson($download)->assertNotFound();
        }
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->getJson($download)->assertForbidden();
    }

    public function test_authorization_is_per_action(): void
    {
        $run = $this->start();
        $path = $run.'/items/'.$this->getJson($run)->json('data.items.0.id');
        Sanctum::actingAs($this->staff, ['smoke-tests.view']);
        $this->getJson($run)->assertOk();
        $this->getJson($run.'/export')->assertForbidden();
        $this->postJson(self::API.'/cases', [])->assertForbidden();
        $this->postJson(self::API.'/runs', $this->payload())->assertForbidden();
        $this->patchJson($path, ['version' => 1, 'assignee_id' => null])->assertForbidden();
        Sanctum::actingAs($this->staff, ['smoke-tests.view', 'smoke-tests.execute']);
        $this->patchJson($path, ['version' => 1, 'status' => 'in_progress', 'assignee_id' => $this->staff->id])->assertForbidden();
        Sanctum::actingAs($this->staff, ['smoke-tests.view', 'smoke-tests.assign']);
        $this->patchJson($path, ['version' => 1, 'status' => 'in_progress'])->assertForbidden();
        $this->patchJson($path, ['version' => 1, 'assignee_id' => $this->staff->id])->assertOk();
        Sanctum::actingAs($this->staff, ['*']);
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('slug', 'smoke-tests.view')->value('id'))->delete();
        $this->getJson($run)->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']), ['*']);
        $this->getJson(self::API.'/overview')->assertForbidden();
    }

    public function test_seeding_preserves_revocations_and_keeps_grants_platform_only(): void
    {
        $permissionIds = DB::table('permissions')->where('slug', 'like', 'smoke-tests.%')->pluck('id');
        $role = DB::table('roles')->where('slug', 'super_admin')->value('id');
        $this->assertCount(5, $permissionIds);
        DB::table('role_permissions')->where('role_id', $role)->where('permission_id', $permissionIds->first())->delete();
        $this->seed([RolePermissionSeeder::class, SmokeTestSeeder::class]);
        $grants = DB::table('role_permissions')->whereIn('permission_id', $permissionIds)->pluck('role_id');
        $this->assertSame([$role], $grants->unique()->values()->all());
        $this->assertCount(4, $grants);
        $this->assertSame(60, SmokeCase::distinct()->count('code'));
        $this->assertSame(12, SmokeCase::distinct()->count('module'));
        $this->assertDatabaseCount('smoke_test_results', 0);
    }

    public function test_trace_lookup_omits_sensitive_query_and_body_from_the_activity_log(): void
    {
        $trace = bin2hex(random_bytes(16));
        $this->withHeader('X-Trace-ID', $trace)->getJson(self::API.'/cases?search=someone%40example.org')->assertUnprocessable();
        $entry = DB::table('api_request_logs')->where('trace_id', $trace)->first();
        $this->assertNotNull($entry);
        $this->assertNull($entry->request_data);
        $this->assertStringNotContainsString('someone', (string) $entry->query_params);
        $this->withHeader('X-Trace-ID', bin2hex(random_bytes(16)))->getJson('/api/v1/request-logs?search='.$trace)
            ->assertOk()->assertJsonPath('data.0.trace_id', $trace);
    }

    public function test_two_testers_cannot_overwrite_each_other_and_closed_runs_leave_open_list(): void
    {
        $case = SmokeCase::where('code', 'SM-024')->firstOrFail();
        $payload = $this->payload(['case_ids' => [$case->id]]);
        $run = self::API.'/runs/'.$this->postJson(self::API.'/runs', $payload)->assertCreated()->json('data.id');
        $first = $this->getJson($run)->json('data.items.0');
        $secondUser = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        Sanctum::actingAs($secondUser, ['*']);
        $second = $this->getJson($run)->json('data.items.0');
        $path = $run.'/items/'.$second['id'];
        $this->patchJson($path, ['version' => $second['version'], 'status' => 'skipped', 'reason' => 'Synthetic test exclusion'])->assertOk();
        Sanctum::actingAs($this->staff, ['*']);
        $this->patchJson($path, ['version' => $first['version'], 'status' => 'failed', 'actual_result' => 'Late submission'])->assertConflict();
        $this->getJson(self::API.'/runs?open=1')->assertJsonPath('meta.total', 1);
        $this->travel(90)->seconds();
        $this->postJson($run.'/finalize', ['version' => 2])->assertOk()->assertJsonPath('data.summary.readiness', 'review')->assertJsonPath('data.summary.review', ['SM-024']);
        $duration = $this->getJson($run)->json('data.duration_seconds');
        $this->travel(10)->seconds();
        $this->getJson($run)->assertJsonPath('data.duration_seconds', $duration)
            ->assertJsonPath('data.items.0.attempts.0.recorded_by', $secondUser->id);
        $this->getJson(self::API.'/runs?open=1')->assertJsonPath('meta.total', 0);
        $this->getJson(self::API.'/runs?search=SM-024')->assertJsonPath('data.0.summary.counts.skipped', 1);
    }

    public function test_readiness_edge_cases(): void
    {
        $empty = Readiness::calculate([]);
        $this->assertSame('incomplete', $empty['readiness']);
        $this->assertNull($empty['passed_percent']);
        $this->assertNull($empty['failed_percent']);
        foreach (Readiness::STATUSES as $status) {
            $item = (object) ['priority' => 'P1', 'code' => 'SM-024', 'latest' => (object) ['status' => $status, 'attempt' => 1]];
            $expected = $status === 'passed' ? 'ready' : (in_array($status, Readiness::OPEN, true) ? 'incomplete' : 'review');
            $this->assertSame($expected, Readiness::calculate([$item])['readiness']);
            $item->priority = 'P0';
            $this->assertSame($status === 'passed' ? 'ready' : 'blocked', Readiness::calculate([$item])['readiness']);
        }
    }

    public function test_literal_search_no_op_and_archived_suite_member(): void
    {
        $run = $this->start();
        foreach (['/cases', '/suites', '/runs', str_replace(self::API, '', $run).'/results'] as $route) {
            $this->getJson(self::API.$route.'?search=%25')->assertOk()->assertJsonCount(0, 'data');
        }
        $ids = $this->payload()['case_ids'];
        $suite = $this->postJson(self::API.'/suites', ['name' => 'Quick', 'case_ids' => $ids])->assertCreated()->json('data.id');
        $this->patchJson(self::API."/suites/$suite", ['version' => 1, 'name' => 'Quick', 'case_ids' => array_reverse($ids)])->assertConflict();
        $this->assertDatabaseHas('smoke_test_suites', ['id' => $suite, 'version' => 1]);
        SmokeCase::find($ids[0])->delete();
        $data = $this->payload(['suite_id' => $suite]);
        unset($data['case_ids']);
        $this->postJson(self::API.'/runs', $data)->assertUnprocessable();
    }
}
