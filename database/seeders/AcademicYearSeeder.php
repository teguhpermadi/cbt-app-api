<?php

namespace Database\Seeders;

use App\Models\AcademicYear;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class AcademicYearSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        AcademicYear::factory(3)->create();

        // Backfill: tandai tahun terbaru sebagai aktif (konsep "tahun akademik aktif" baru).
        $latest = AcademicYear::orderByDesc('created_at')->first();
        if ($latest) {
            // nonaktifkan semua dulu agar hanya satu yang aktif
            AcademicYear::query()->update(['is_active' => false]);
            $latest->update(['is_active' => true]);
        }
    }
}
