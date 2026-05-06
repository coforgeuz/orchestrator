<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('agent_logs', function (Blueprint $table): void {
            $table->foreignId('project_id')
                ->nullable()
                ->after('run_id')
                ->constrained('projects')
                ->nullOnDelete();

            $table->index(['project_id', 'created_at']);
        });

        DB::statement('
            UPDATE agent_logs
            SET project_id = (SELECT runs.project_id FROM runs WHERE runs.id = agent_logs.run_id)
            WHERE agent_logs.run_id IS NOT NULL
              AND agent_logs.project_id IS NULL
        ');
    }

    public function down(): void
    {
        Schema::table('agent_logs', function (Blueprint $table): void {
            $table->dropForeign(['project_id']);
            $table->dropIndex(['project_id', 'created_at']);
            $table->dropColumn('project_id');
        });
    }
};
