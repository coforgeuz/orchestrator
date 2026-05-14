<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_recipients', function (Blueprint $table): void {
            $table->id();
            // Signed bigInt: Telegram chat IDs for groups/channels are negative.
            $table->bigInteger('chat_id')->unique();
            $table->string('username')->nullable();
            $table->string('display_name')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamp('authorized_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_recipients');
    }
};
