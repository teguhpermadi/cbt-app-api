<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blueprint_tag_runs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('question_bank_id')->constrained('question_banks')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('source_filename');
            $table->longText('markdown');
            $table->json('blueprint_rows');
            $table->string('status')->default('waiting_for_questions');
            $table->unsignedInteger('total_questions')->default(0);
            $table->unsignedInteger('processed_questions')->default(0);
            $table->unsignedInteger('failed_questions')->default(0);
            $table->text('failure_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['question_bank_id', 'created_at']);
        });

        Schema::create('blueprint_tag_suggestions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('question_bank_blueprint_id')->constrained('blueprint_tag_runs')->cascadeOnDelete();
            $table->foreignUlid('question_id')->constrained('questions')->cascadeOnDelete();
            $table->string('matched_subtopic')->nullable();
            $table->text('matched_indicator')->nullable();
            $table->unsignedTinyInteger('confidence')->nullable();
            $table->text('reason')->nullable();
            $table->string('reviewed_tag')->nullable();
            $table->boolean('selected')->default(false);
            $table->timestamps();

            $table->unique(['question_bank_blueprint_id', 'question_id'], 'blueprint_tag_question_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprint_tag_suggestions');
        Schema::dropIfExists('blueprint_tag_runs');
    }
};
