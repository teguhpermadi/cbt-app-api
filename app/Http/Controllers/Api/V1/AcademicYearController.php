<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Api\V1\AcademicYear\BulkDeleteAcademicYearRequest;
use App\Http\Requests\Api\V1\AcademicYear\BulkUpdateAcademicYearRequest;
use App\Http\Requests\Api\V1\AcademicYear\StoreAcademicYearRequest;
use App\Http\Requests\Api\V1\AcademicYear\UpdateAcademicYearRequest;
use App\Http\Resources\AcademicYearResource;
use App\Models\AcademicYear;
use App\Models\Classroom;
use App\Models\Exam;
use App\Models\Subject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class AcademicYearController extends ApiController
{
    /**
     * Display a listing of academic years with pagination, search, and sorting.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = $request->integer('per_page', 15);
        $search = $request->string('search')->trim();

        // Whitelist untuk mencegah SQL injection melalui sort_by/order (BUG-10).
        [$sortBy, $order] = $this->resolveSorting(
            $request,
            ['created_at', 'updated_at', 'year', 'semester', 'is_active']
        );

        $academicYears = AcademicYear::query()
            ->with(['user'])
            ->when($search, function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->Where('year', 'like', "%{$search}%");
                });
            })
            ->orderBy($sortBy, $order)
            ->paginate($perPage);

        return $this->success(
            AcademicYearResource::collection($academicYears)->response()->getData(true),
            'Academic years retrieved successfully'
        );
    }

    /**
     * Store a newly created academic year in storage.
     */
    public function store(StoreAcademicYearRequest $request): JsonResponse
    {
        $data = $request->validated();

        // Hanya satu tahun yang boleh aktif. Jika is_active=true diminta,
        // nonaktifkan semua tahun lain dulu.
        if ($data['is_active'] ?? false) {
            AcademicYear::query()->update(['is_active' => false]);
        } elseif (! array_key_exists('is_active', $data)) {
            // Tahun baru default tidak aktif; tidak menimpa preferensi lain.
            $data['is_active'] = false;
        }

        $academicYear = AcademicYear::query()->create($data);

        return $this->created(
            new AcademicYearResource($academicYear->load(['user'])),
            'Academic year created successfully'
        );
    }

    /**
     * Set satu tahun akademik sebagai aktif (dan nonaktifkan yang lain).
     */
    public function setActive(AcademicYear $academicYear): JsonResponse
    {
        DB::transaction(function () use ($academicYear) {
            AcademicYear::query()->where('id', '!=', $academicYear->id)->update(['is_active' => false]);
            $academicYear->update(['is_active' => true]);
        });

        return $this->success(
            new AcademicYearResource($academicYear->load(['user'])),
            'Academic year set as active successfully'
        );
    }

    /**
     * Display the specified academic year.
     */
    public function show(string $id): JsonResponse
    {
        $academicYear = AcademicYear::query()
            ->with(['user'])
            ->where('id', $id)
            ->first();

        if (! $academicYear) {
            return $this->notFound('Academic year not found');
        }

        return $this->success(
            new AcademicYearResource($academicYear),
            'Academic year retrieved successfully'
        );
    }

    /**
     * Update the specified academic year in storage.
     */
    public function update(UpdateAcademicYearRequest $request, string $id): JsonResponse
    {
        $academicYear = AcademicYear::query()
            ->where('id', $id)
            ->first();

        if (! $academicYear) {
            return $this->notFound('Academic year not found');
        }

        $data = $request->validated();

        // Jika update menandai aktif, nonaktifkan yang lain dulu
        if ($data['is_active'] ?? false) {
            AcademicYear::query()->where('id', '!=', $id)->update(['is_active' => false]);
        }

        $academicYear->update($data);

        return $this->success(
            new AcademicYearResource($academicYear->load(['user'])),
            'Academic year updated successfully'
        );
    }

    /**
     * Remove the specified academic year from storage.
     */
    public function destroy(string $id): JsonResponse
    {
        $academicYear = AcademicYear::query()
            ->where('id', $id)
            ->first();

        if (! $academicYear) {
            return $this->notFound('Academic year not found');
        }

        $academicYear->delete();

        return $this->success(
            message: 'Academic year deleted successfully'
        );
    }

    /**
     * Display a listing of soft-deleted academic years.
     */
    public function trashed(Request $request): JsonResponse
    {
        $perPage = $request->integer('per_page', 15);

        $academicYears = AcademicYear::onlyTrashed()
            ->with(['user'])
            ->latest()
            ->paginate($perPage);

        return $this->success(
            AcademicYearResource::collection($academicYears)->response()->getData(true),
            'Trashed academic years retrieved successfully'
        );
    }

    /**
     * Restore a soft-deleted academic year.
     */
    public function restore(string $id): JsonResponse
    {
        $academicYear = AcademicYear::onlyTrashed()
            ->where('id', $id)
            ->first();

        if (! $academicYear) {
            return $this->notFound('Trashed academic year not found');
        }

        $academicYear->restore();

        return $this->success(
            new AcademicYearResource($academicYear->load(['user'])),
            'Academic year restored successfully'
        );
    }

    /**
     * Permanently delete a soft-deleted academic year.
     */
    public function forceDelete(string $id): JsonResponse
    {
        $academicYear = AcademicYear::withTrashed()
            ->where('id', $id)
            ->first();

        if (! $academicYear) {
            return $this->notFound('Academic year not found');
        }

        // Guard (BUG-09): cegah penghapusan permanen tahun yang masih
        // dipakai data lain (FK cascade dapat ikut menghapus data tersebut).
        $inUse = Classroom::where('academic_year_id', $academicYear->id)->exists()
            || Subject::where('academic_year_id', $academicYear->id)->exists()
            || Exam::where('academic_year_id', $academicYear->id)->exists()
            || DB::table('classroom_users')->where('academic_year_id', $academicYear->id)->exists();

        if ($inUse) {
            return $this->error(
                'Academic year is still referenced by classrooms, subjects, or exams and cannot be permanently deleted',
                Response::HTTP_CONFLICT
            );
        }

        $academicYear->forceDelete();

        return $this->success(
            message: 'Academic year permanently deleted'
        );
    }

    /**
     * Bulk delete academic years.
     */
    public function bulkDelete(BulkDeleteAcademicYearRequest $request): JsonResponse
    {
        $ids = $request->ids;
        $force = $request->boolean('force');

        $query = AcademicYear::whereIn('id', $ids);

        if ($force) {
            // Guard (BUG-09): tolak force-delete massal jika ada tahun yang
            // masih direferensikan data lain.
            $inUse = Classroom::whereIn('academic_year_id', $ids)->exists()
                || Subject::whereIn('academic_year_id', $ids)->exists()
                || Exam::whereIn('academic_year_id', $ids)->exists()
                || DB::table('classroom_users')->whereIn('academic_year_id', $ids)->exists();

            if ($inUse) {
                return $this->error(
                    'One or more academic years are still referenced by classrooms, subjects, or exams and cannot be permanently deleted',
                    Response::HTTP_CONFLICT
                );
            }

            $query->withTrashed()->forceDelete();
            $message = 'Academic years permanently deleted';
        } else {
            $query->delete();
            $message = 'Academic years soft-deleted';
        }

        return $this->success(message: $message);
    }

    /**
     * Bulk update academic years.
     */
    public function bulkUpdate(BulkUpdateAcademicYearRequest $request): JsonResponse
    {
        $academicYearsData = $request->academic_years;

        DB::transaction(function () use ($academicYearsData) {
            foreach ($academicYearsData as $data) {
                $id = $data['id'];
                unset($data['id']);

                AcademicYear::where('id', $id)->update($data);
            }
        });

        return $this->success(message: 'Academic years updated successfully');
    }
}
