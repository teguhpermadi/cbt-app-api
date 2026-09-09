<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_typing_baselines', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->decimal('avg_dwell_time_ms', 10, 3)->default(0);
            $table->decimal('avg_flight_time_ms', 10, 3)->default(0);
            $table->decimal('avg_correction_ratio', 8, 5)->default(0);
            $table->unsignedInteger('sample_count')->default(0);
            $table->timestamp('last_sample_at')->nullable();
            $table->timestamps();
            $table->unique('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_typing_baselines');
    }
};
