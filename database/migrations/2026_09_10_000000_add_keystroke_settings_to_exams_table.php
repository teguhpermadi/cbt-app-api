<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->boolean('enable_keystroke_analytics')->default(true);
            $table->unsignedInteger('min_char_keystroke_threshold')->default(150);
        });
    }

    public function down(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->dropColumn(['enable_keystroke_analytics', 'min_char_keystroke_threshold']);
        });
    }
};
