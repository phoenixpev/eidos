<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_countries', static function (Blueprint $table): void {
            $table->string('id', 8)->primary();
            $table->string('code', 8)->unique();
            $table->string('name', 120);
            $table->string('currency', 8)->default('USD');
            $table->timestamps();
        });

        Schema::create('demo_regions', static function (Blueprint $table): void {
            $table->id();
            $table->string('country_id', 8);
            $table->string('code', 16);
            $table->string('name', 120);
            $table->timestamps();

            $table->foreign('country_id')->references('id')->on('demo_countries')->cascadeOnDelete();
            $table->unique(['country_id', 'code']);
        });

        Schema::create('demo_cities', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('region_id')->constrained('demo_regions')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('postal_code', 24)->nullable();
            $table->unsignedInteger('population')->nullable();
            $table->timestamps();
        });

        Schema::create('demo_tags', static function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->string('slug', 80)->unique();
            $table->string('color', 32)->default('indigo');
            $table->string('description', 200)->nullable();
            $table->timestamps();
        });

        Schema::create('demo_projects', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 160);
            $table->string('code', 40)->nullable();
            $table->string('status', 32)->default('draft');
            $table->text('description')->nullable();
            $table->string('country_id', 8)->nullable();
            $table->foreignId('region_id')->nullable()->constrained('demo_regions')->nullOnDelete();
            $table->foreignId('city_id')->nullable()->constrained('demo_cities')->nullOnDelete();
            $table->unsignedBigInteger('budget_cents')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('priority', 24)->default('medium');
            $table->boolean('is_featured')->default(false);
            $table->json('metadata')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->foreign('country_id')->references('id')->on('demo_countries')->nullOnDelete();
        });

        Schema::create('demo_line_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('demo_projects')->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('category', 60)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedBigInteger('unit_price_cents')->default(0);
            $table->unsignedInteger('allocation_percent')->default(0);
            $table->string('notes', 255)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('demo_project_tag', static function (Blueprint $table): void {
            $table->foreignId('project_id')->constrained('demo_projects')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('demo_tags')->cascadeOnDelete();

            $table->primary(['project_id', 'tag_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_project_tag');
        Schema::dropIfExists('demo_line_items');
        Schema::dropIfExists('demo_projects');
        Schema::dropIfExists('demo_tags');
        Schema::dropIfExists('demo_cities');
        Schema::dropIfExists('demo_regions');
        Schema::dropIfExists('demo_countries');
    }
};
