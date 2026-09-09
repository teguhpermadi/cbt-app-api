<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_keystroke_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('exam_session_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('exam_result_detail_id')
                ->constrained('exam_result_details')
                ->cascadeOnDelete();
            $table->foreignUlid('exam_question_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('answer_length');
            $table->json('metrics_payload')->nullable();
            $table->decimal('anomaly_score', 6, 2)->nullable();
            $table->boolean('is_flagged')->default(false);
            $table->string('status', 40);
            $table->string('reason_code', 80)->nullable();
            $table->timestamp('analyzed_at')->nullable();
            $table->timestamps();
            $table->unique('exam_result_detail_id');
            $table->index(['exam_session_id', 'is_flagged']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_keystroke_logs');
    }
};
