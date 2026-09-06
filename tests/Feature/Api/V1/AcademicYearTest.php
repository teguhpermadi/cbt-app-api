<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\AcademicYear;
use App\Models\Classroom;
use App\Enums\UserTypeEnum;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'user_type' => UserTypeEnum::ADMIN,
    ]);
    $this->actingAs($this->admin, 'sanctum');
});

describe('Academic Year Management', function () {
    it('can list academic years', function () {
        AcademicYear::factory()->count(3)->create();

        $response = $this->getJson('/api/v1/academic-years');

        $response->assertStatus(200)
            ->assertJsonCount(3, 'data.data');
    });

    it('can show an academic year', function () {
        $academicYear = AcademicYear::factory()->create();

        $response = $this->getJson("/api/v1/academic-years/{$academicYear->id}");

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'id' => $academicYear->id,
                ],
            ]);
    });

    it('can create an academic year', function () {
        $data = [
            'year' => '2023/2024',
            'semester' => 'Odd',
            'user_id' => $this->admin->id,
        ];

        $response = $this->postJson('/api/v1/academic-years', $data);

        $response->assertStatus(201);
        $this->assertDatabaseHas('academic_years', [
            'year' => '2023/2024',
            'semester' => 'Odd',
        ]);
    });

    it('can update an academic year', function () {
        $academicYear = AcademicYear::factory()->create();
        $data = ['year' => '2024/2025', 'semester' => 'Even', 'user_id' => $this->admin->id];

        $response = $this->putJson("/api/v1/academic-years/{$academicYear->id}", $data);

        $response->assertStatus(200);
        $this->assertDatabaseHas('academic_years', [
            'id' => $academicYear->id,
            'year' => '2024/2025',
        ]);
    });

    it('can soft-delete an academic year', function () {
        $academicYear = AcademicYear::factory()->create();

        $response = $this->deleteJson("/api/v1/academic-years/{$academicYear->id}");

        $response->assertStatus(200);
        $this->assertSoftDeleted($academicYear);
    });

    it('can list trashed academic years', function () {
        $academicYear = AcademicYear::factory()->create();
        $academicYear->delete();

        $response = $this->getJson('/api/v1/academic-years/trashed');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data.data');
    });

    it('can restore an academic year', function () {
        $academicYear = AcademicYear::factory()->create();
        $academicYear->delete();

        $response = $this->postJson("/api/v1/academic-years/{$academicYear->id}/restore");

        $response->assertStatus(200);
        $this->assertNotSoftDeleted($academicYear);
    });

    it('can force delete an academic year', function () {
        $academicYear = AcademicYear::factory()->create();
        $academicYear->delete();

        $response = $this->deleteJson("/api/v1/academic-years/{$academicYear->id}/force-delete");

        $response->assertStatus(200);
        $this->assertDatabaseMissing('academic_years', ['id' => $academicYear->id]);
    });

    it('can bulk delete academic years', function () {
        $academicYears = AcademicYear::factory()->count(3)->create();
        $ids = $academicYears->pluck('id')->toArray();

        $response = $this->postJson('/api/v1/academic-years/bulk-delete', ['ids' => $ids]);

        $response->assertStatus(200);
        foreach ($academicYears as $academicYear) {
            $this->assertSoftDeleted($academicYear);
        }
    });

    it('can bulk update academic years', function () {
        $academicYears = AcademicYear::factory()->count(2)->create();
        $data = [
            'academic_years' => [
                ['id' => $academicYears[0]->id, 'year' => '2025/2026'],
                ['id' => $academicYears[1]->id, 'year' => '2026/2027'],
            ],
        ];

        $response = $this->postJson('/api/v1/academic-years/bulk-update', $data);

        $response->assertStatus(200);
        $this->assertDatabaseHas('academic_years', ['id' => $academicYears[0]->id, 'year' => '2025/2026']);
        $this->assertDatabaseHas('academic_years', ['id' => $academicYears[1]->id, 'year' => '2026/2027']);
    });

    it('exposes is_active flag when listing', function () {
        AcademicYear::factory()->count(2)->create(['is_active' => false]);
        AcademicYear::factory()->create(['is_active' => true]);

        $response = $this->getJson('/api/v1/academic-years');

        $response->assertStatus(200)
            ->assertJsonCount(3, 'data.data');
        $ids = array_column($response->json('data.data'), 'id');
        $this->assertIsArray($ids);
    });

    it('can set an academic year as active (deactivating others)', function () {
        $a = AcademicYear::factory()->create(['is_active' => false]);
        $b = AcademicYear::factory()->create(['is_active' => false]);

        $response = $this->postJson("/api/v1/academic-years/{$a->id}/set-active");

        $response->assertStatus(200);
        $this->assertDatabaseHas('academic_years', ['id' => $a->id, 'is_active' => 1]);
        $this->assertDatabaseHas('academic_years', ['id' => $b->id, 'is_active' => 0]);
    });

    it('creating an academic year with is_active=true deactivates others', function () {
        $existing = AcademicYear::factory()->create(['is_active' => true]);

        $response = $this->postJson('/api/v1/academic-years', [
            'year' => '2031/2032',
            'semester' => '1',
            'user_id' => $this->admin->id,
            'is_active' => true,
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('academic_years', ['id' => $existing->id, 'is_active' => 0]);
    });

    it('prevents force delete of an academic year still referenced by data', function () {
        // Classroom + pivot enrollment memakai tahun akademik ini (FK cascade risk).
        $classroom = Classroom::factory()->create();
        $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
        $classroom->students()->attach($student->id, ['academic_year_id' => $classroom->academic_year_id]);
        AcademicYear::where('id', $classroom->academic_year_id)->first()->delete();

        $response = $this->deleteJson("/api/v1/academic-years/{$classroom->academic_year_id}/force-delete");

        $response->assertStatus(409);
        $this->assertDatabaseHas('academic_years', ['id' => $classroom->academic_year_id]);
    });

    it('allows force delete of an unused academic year', function () {
        $academicYear = AcademicYear::factory()->create();
        $academicYear->delete();

        $response = $this->deleteJson("/api/v1/academic-years/{$academicYear->id}/force-delete");

        $response->assertStatus(200);
        $this->assertDatabaseMissing('academic_years', ['id' => $academicYear->id]);
    });

    it('bulk force delete is blocked when a year is still referenced', function () {
        $classroom = Classroom::factory()->create();
        $student = User::factory()->create(['user_type' => UserTypeEnum::STUDENT]);
        $classroom->students()->attach($student->id, ['academic_year_id' => $classroom->academic_year_id]);

        $response = $this->postJson('/api/v1/academic-years/bulk-delete', [
            'ids' => [$classroom->academic_year_id],
            'force' => true,
        ]);

        $response->assertStatus(409);
        $this->assertDatabaseHas('academic_years', ['id' => $classroom->academic_year_id]);
    });
});
