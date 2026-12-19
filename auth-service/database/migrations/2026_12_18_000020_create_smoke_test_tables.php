<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('smoke_test_cases', function (Blueprint $t) {
            $t->id();
            $t->string('code', 24)->unique();
            $t->string('module', 80)->index();
            $t->string('title');
            $t->string('priority', 2)->index();
            $t->text('prerequisites');
            $t->json('steps');
            $t->text('expected_result');
            $t->text('cleanup');
            $t->json('environments');
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('smoke_test_suites', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120)->unique();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });
        Schema::create('smoke_test_suite_cases', function (Blueprint $t) {
            $t->foreignId('suite_id')->constrained('smoke_test_suites')->cascadeOnDelete();
            $t->foreignId('case_id')->constrained('smoke_test_cases')->cascadeOnDelete();
            $t->primary(['suite_id', 'case_id']);
        });
        Schema::create('smoke_test_runs', function (Blueprint $t) {
            $t->id();
            $t->uuid('submission_id')->unique();
            $t->string('environment', 32)->index();
            $t->string('branch', 160);
            $t->string('commit_sha', 64)->index();
            $t->foreignId('tester_id')->constrained('users');
            $t->foreignId('creator_id')->constrained('users');
            $t->foreignId('parent_id')->nullable()->constrained('smoke_test_runs');
            $t->string('suite_name', 120)->nullable();
            $t->timestamp('started_at')->index();
            $t->timestamp('finalized_at')->nullable()->index();
            $t->foreignId('finalized_by')->nullable()->constrained('users');
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });
        Schema::create('smoke_test_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_id')->constrained('smoke_test_runs')->cascadeOnDelete();
            $t->foreignId('case_id')->constrained('smoke_test_cases');
            $t->unique(['run_id', 'case_id']);
            $t->string('code', 24)->index();
            $t->string('module', 80)->index();
            $t->string('priority', 2)->index();
            $t->string('title');
            $t->json('snapshot');
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });
        Schema::create('smoke_test_results', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->constrained('smoke_test_items')->cascadeOnDelete();
            $t->unsignedInteger('attempt');
            $t->unique(['item_id', 'attempt']);
            $t->string('status', 16)->index();
            $t->text('actual_result')->nullable();
            $t->text('reason')->nullable();
            $t->string('bug_reference', 80)->nullable();
            $t->string('trace_id', 64)->nullable();
            $t->foreignId('assignee_id')->nullable()->constrained('users');
            $t->foreignId('recorded_by')->nullable()->constrained('users');
            $t->timestamps();
        });
        foreach (['comments', 'attachments'] as $type) {
            Schema::create('smoke_test_'.$type, function (Blueprint $t) use ($type) {
                $t->id();
                $t->foreignId('result_id')->constrained('smoke_test_results')->cascadeOnDelete();
                $t->foreignId('user_id')->constrained('users');
                if ($type === 'comments') {
                    $t->text('body');
                } else {
                    $t->string('path')->unique();
                    $t->string('digest', 64);
                    $t->unique(['result_id', 'digest']);
                }
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (['attachments', 'comments', 'results', 'items', 'runs', 'suite_cases', 'suites', 'cases'] as $table) {
            Schema::dropIfExists('smoke_test_'.$table);
        }
    }
};
