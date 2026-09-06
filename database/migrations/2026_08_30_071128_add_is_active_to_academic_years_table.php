<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1) Deduplikasi data lama: hapus baris duplikat (year+semester), sisakan id terkecil.
        //    Menghindari kegagalan unique constraint pada data produksi yang sudah ada.
        $dupes = DB::table('academic_years')
            ->select('year', 'semester', DB::raw('MIN(id) as keep_id'))
            ->groupBy('year', 'semester')
            ->having(DB::raw('COUNT(*)'), '>', '1')
            ->get();

        foreach ($dupes as $dupe) {
            DB::table('academic_years')
                ->where('year', $dupe->year)
                ->where('semester', $dupe->semester)
                ->where('id', '!=', $dupe->keep_id)
                ->delete();
        }

        Schema::table('academic_years', function (Blueprint $table) {
            // Idempoten: kolom is_active mungkin sudah dibuat oleh run yang gagal.
            if (! Schema::hasColumn('academic_years', 'is_active')) {
                $table->boolean('is_active')->default(false);
            }

            // Mencegah duplikat tahun+semester (BUG-09 laporan testing)
            // Idempoten: index mungkin sudah dibuat.
            if (! Schema::hasIndex('academic_years', 'academic_years_year_semester_unique')) {
                $table->unique(['year', 'semester'], 'academic_years_year_semester_unique');
            }
        });

        // 2) Backfill: tandai tahun terbaru yang masih aktif (belum soft-deleted).
        $latest = DB::table('academic_years')
            ->whereNull('deleted_at')
            ->orderByDesc('created_at')
            ->first();
        if ($latest) {
            DB::table('academic_years')->whereNull('deleted_at')->update(['is_active' => false]);
            DB::table('academic_years')->where('id', $latest->id)->update(['is_active' => true]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('academic_years', function (Blueprint $table) {
            $table->dropUnique('academic_years_year_semester_unique');
            $table->dropColumn('is_active');
        });
    }
};
