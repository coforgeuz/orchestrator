<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('task_runs', function (Blueprint $table): void {
            $table->string('delegated_to_role')->nullable()->after('depends_on');
            $table->foreignId('delegated_from_task_run_id')->nullable()->after('delegated_to_role')
                ->constrained('task_runs')->nullOnDelete();
            $table->text('delegation_question')->nullable()->after('delegated_from_task_run_id');
        });
    }

    public function down(): void
    {
        Schema::table('task_runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('delegated_from_task_run_id');
            $table->dropColumn(['delegated_to_role', 'delegation_question']);
        });
    }
};
