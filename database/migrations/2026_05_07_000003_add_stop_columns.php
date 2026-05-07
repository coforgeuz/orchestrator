<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('runs', function (Blueprint $table): void {
            $table->timestamp('stop_requested_at')->nullable()->after('summary');
        });

        Schema::table('task_runs', function (Blueprint $table): void {
            $table->unsignedInteger('cli_pid')->nullable()->after('output');
        });
    }

    public function down(): void
    {
        Schema::table('runs', function (Blueprint $table): void {
            $table->dropColumn('stop_requested_at');
        });
        Schema::table('task_runs', function (Blueprint $table): void {
            $table->dropColumn('cli_pid');
        });
    }
};
