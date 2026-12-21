<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->tableName(), static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 64)->nullable();
            $table->string('form_key', 120);
            $table->string('target_type', 32);
            $table->string('target_id', 120);
            $table->string('field_path', 180);
            $table->string('author_key', 160);
            $table->string('author_name', 120)->nullable();
            $table->string('status', 32)->default('comment');
            $table->text('body');
            $table->string('resolved_by', 160)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'form_key', 'target_type', 'target_id', 'field_path'], 'fb_reviews_target_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.reviews.table', 'form_review_comments');

        return is_string($table) && $table !== '' ? $table : 'form_review_comments';
    }
};
