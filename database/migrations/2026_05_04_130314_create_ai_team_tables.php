<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Replaces poller.py's state.json. Uniqueness on issue_key plus the
        // status_category_change_date lets us detect a "ticket bounced back
        // to To Do" without re-processing on every edit.
        Schema::create('seen_tasks', function (Blueprint $table): void {
            $table->id();
            $table->string('tracker');
            $table->string('task_id');
            $table->string('change_fingerprint')->nullable();
            $table->timestamps();

            $table->unique(['tracker', 'task_id']);
        });

        // One row per Jira-issue execution. The orchestrator owns its
        // lifecycle; subtasks attach to it via task_runs.run_id.
        Schema::create('runs', function (Blueprint $table): void {
            $table->id();
            $table->string('issue_key')->index();
            $table->string('status')->default('pending'); // pending|running|completed|failed
            $table->string('working_dir');
            $table->json('issue_payload')->nullable();
            $table->json('plan')->nullable();
            $table->text('summary')->nullable();
            $table->string('pr_url')->nullable();
            $table->timestamps();
        });

        // The PM's plan is materialised as task_runs. depends_on is a JSON
        // array of sibling task_run.task_id slugs. Status drives the
        // dependency-aware scheduler.
        Schema::create('task_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->constrained('runs')->cascadeOnDelete();
            $table->string('task_id'); // PM-assigned slug, unique within run
            $table->string('role'); // backend|frontend|qa
            $table->string('title');
            $table->text('description');
            $table->json('depends_on')->default('[]');
            $table->string('status')->default('pending'); // pending|running|completed|failed|blocked
            $table->longText('output')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['run_id', 'task_id']);
            $table->index(['run_id', 'status']);
        });

        // Append-only conversation log shared across agents within a run.
        // Lets a downstream agent read upstream agents' actual output.
        Schema::create('agent_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->constrained('runs')->cascadeOnDelete();
            $table->foreignId('task_run_id')->nullable()->constrained('task_runs')->nullOnDelete();
            $table->string('author'); // role name or "system"
            $table->longText('body');
            $table->timestamps();

            $table->index(['run_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_messages');
        Schema::dropIfExists('task_runs');
        Schema::dropIfExists('runs');
        Schema::dropIfExists('seen_tasks');
    }
};
