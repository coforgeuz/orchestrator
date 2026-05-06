<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ai_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_drivers', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('transport'); // api | cli
            $table->string('provider')->nullable(); // anthropic | gemini ...
            $table->string('model')->nullable();
            $table->text('api_key')->nullable();
            $table->string('binary')->nullable();
            $table->json('args')->nullable();
            $table->unsignedInteger('timeout')->default(600);
            $table->boolean('is_default')->default(false);
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('tracker_configs', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('type'); // jira | trello | clickup
            $table->text('base_url')->nullable();
            $table->string('email')->nullable();
            $table->text('api_token')->nullable();
            $table->string('account_id')->nullable();
            $table->json('options')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->foreignId('tracker_config_id')->constrained('tracker_configs')->cascadeOnDelete();
            $table->string('tracker_project_key'); // e.g. KAN, TODO
            $table->text('jql_template')->nullable();
            $table->json('min_priorities')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['tracker_config_id', 'tracker_project_key']);
        });

        Schema::create('project_paths', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('path');
            $table->string('label')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('agents', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('role'); // pm|backend|frontend|qa|security
            $table->longText('skill'); // system prompt
            $table->string('class_override')->nullable();
            $table->foreignId('driver_id')->nullable()->constrained('ai_drivers')->nullOnDelete();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('agent_tracker_identities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignId('tracker_config_id')->constrained('tracker_configs')->cascadeOnDelete();
            $table->string('email')->nullable();
            $table->text('api_token')->nullable();
            $table->string('account_id')->nullable();
            $table->timestamps();

            $table->unique(['agent_id', 'tracker_config_id']);
        });

        Schema::create('agent_project', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['agent_id', 'project_id']);
        });

        Schema::table('runs', function (Blueprint $table): void {
            $table->foreignId('project_id')->nullable()->after('issue_key')
                ->constrained('projects')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('project_id');
        });

        Schema::dropIfExists('agent_project');
        Schema::dropIfExists('agent_tracker_identities');
        Schema::dropIfExists('agents');
        Schema::dropIfExists('project_paths');
        Schema::dropIfExists('projects');
        Schema::dropIfExists('tracker_configs');
        Schema::dropIfExists('ai_drivers');
        Schema::dropIfExists('ai_settings');
    }
};
