<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;

abstract class ApiController extends Controller
{
    use ApiResponse;

    /**
     * Resolve konteks tahun akademik untuk sebuah request.
     *
     * Prioritas: parameter eksplisit `academic_year_id` -> tahun akademik
     * yang sedang aktif (is_active=true) -> null (tanpa filter tahun).
     *
     * Dipakai endpoint yang berorientasi pengguna (mine, dsb) agar data
     * lintas tahun tidak tercampur saat filter tidak dikirim.
     */
    protected function resolveAcademicYearId(Request $request): ?string
    {
        if ($request->filled('academic_year_id')) {
            return (string) $request->input('academic_year_id');
        }

        /** @var string|null */
        return AcademicYear::query()->active()->value('id');
    }

    /**
     * Normalisasi parameter sorting dari request.
     *
     * Nama kolom di-whitelist untuk mencegah SQL injection melalui
     * sort_by/order (BUG-10). Nilai di luar whitelist jatuh ke default.
     *
     * @param  array<int, string>  $allowedSortColumns
     * @return array{0: string, 1: string} [sortBy, order]
     */
    protected function resolveSorting(Request $request, array $allowedSortColumns, string $defaultSortBy = 'created_at', string $defaultOrder = 'desc'): array
    {
        $sortBy = $request->string('sort_by', $defaultSortBy)->toString();
        if (! in_array($sortBy, $allowedSortColumns, true)) {
            $sortBy = $defaultSortBy;
        }

        $order = strtolower($request->string('order', $defaultOrder)->toString()) === 'asc' ? 'asc' : 'desc';

        return [$sortBy, $order];
    }
}
