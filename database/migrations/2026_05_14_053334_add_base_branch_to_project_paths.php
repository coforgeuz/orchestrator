<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_paths', function (Blueprint $table): void {
            $table->string('base_branch')->nullable()->after('label');
        });
    }

    public function down(): void
    {
        Schema::table('project_paths', function (Blueprint $table): void {
            $table->dropColumn('base_branch');
        });
    }
};
