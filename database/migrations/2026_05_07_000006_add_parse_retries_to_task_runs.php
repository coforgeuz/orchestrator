<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('task_runs', function (Blueprint $table): void {
            $table->unsignedTinyInteger('parse_retries')->default(0)->after('wait_on_task_id');
        });
    }

    public function down(): void
    {
        Schema::table('task_runs', function (Blueprint $table): void {
            $table->dropColumn('parse_retries');
        });
    }
};
