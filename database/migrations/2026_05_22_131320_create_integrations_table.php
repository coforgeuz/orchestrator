<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integrations', function (Blueprint $table): void {
            $table->id();
            $table->string('provider'); // e.g. claude
            $table->string('mode'); // subscription | api_token
            $table->string('label')->nullable();
            $table->text('token')->nullable();
            $table->string('status')->default('pending'); // pending | authorized | failed
            $table->string('oauth_session_id')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integrations');
    }
};
