<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Drop the FK + unique that pin project_path_id to NOT NULL semantics.
        Schema::table('agent_project_path', function (Blueprint $table): void {
            $table->dropUnique(['agent_id', 'project_path_id']);
            $table->dropForeign(['project_path_id']);
        });

        Schema::table('agent_project_path', function (Blueprint $table): void {
            $table->foreignId('project_path_id')->nullable()->change();
            $table->foreign('project_path_id')
                ->references('id')->on('project_paths')
                ->cascadeOnDelete();
        });

        // Plain unique can't enforce "one membership row per agent per project
        // when path is null" portably (MySQL treats NULLs as distinct, SQLite
        // and Postgres do too). We rely on syncAgentPaths to dedupe on write.
        Schema::table('agent_project_path', function (Blueprint $table): void {
            $table->unique(['agent_id', 'project_id', 'project_path_id'], 'agent_project_path_unique');
        });
    }

    public function down(): void
    {
        // Drop any null-path rows before restoring the NOT NULL constraint.
        DB::table('agent_project_path')->whereNull('project_path_id')->delete();

        Schema::table('agent_project_path', function (Blueprint $table): void {
            $table->dropUnique('agent_project_path_unique');
            $table->dropForeign(['project_path_id']);
        });

        Schema::table('agent_project_path', function (Blueprint $table): void {
            $table->foreignId('project_path_id')->nullable(false)->change();
            $table->foreign('project_path_id')
                ->references('id')->on('project_paths')
                ->cascadeOnDelete();
            $table->unique(['agent_id', 'project_path_id']);
        });
    }
};
