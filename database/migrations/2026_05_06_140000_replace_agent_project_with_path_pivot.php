<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('agent_project_path', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('project_path_id')->constrained('project_paths')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['agent_id', 'project_path_id']);
            $table->index('project_id');
        });

        // Migrate any existing agent_project rows: attach each agent to all
        // current paths of the project (best-effort backfill).
        if (Schema::hasTable('agent_project')) {
            $rows = DB::table('agent_project')->get();
            foreach ($rows as $row) {
                $paths = DB::table('project_paths')->where('project_id', $row->project_id)->get();
                foreach ($paths as $p) {
                    DB::table('agent_project_path')->insertOrIgnore([
                        'agent_id'        => $row->agent_id,
                        'project_id'      => $row->project_id,
                        'project_path_id' => $p->id,
                        'created_at'      => now(),
                        'updated_at'      => now(),
                    ]);
                }
            }

            Schema::dropIfExists('agent_project');
        }
    }

    public function down(): void
    {
        Schema::create('agent_project', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['agent_id', 'project_id']);
        });

        if (Schema::hasTable('agent_project_path')) {
            $rows = DB::table('agent_project_path')->get(['agent_id', 'project_id']);
            $seen = [];
            foreach ($rows as $row) {
                $key = $row->agent_id . ':' . $row->project_id;
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                DB::table('agent_project')->insert([
                    'agent_id'   => $row->agent_id,
                    'project_id' => $row->project_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        Schema::dropIfExists('agent_project_path');
    }
};
