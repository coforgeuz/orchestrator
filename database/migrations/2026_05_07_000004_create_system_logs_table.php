<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('system_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('service', 32)->index(); // poller | queue
            $table->string('level', 16)->default('info'); // info|warning|error|debug
            $table->string('action', 64)->nullable();
            $table->text('message');
            $table->json('context')->nullable();
            $table->timestamp('created_at')->index();

            $table->index(['service', 'level']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_logs');
    }
};
