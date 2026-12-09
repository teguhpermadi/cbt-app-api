<?php

declare(strict_types=1);

use App\Enums\UserTypeEnum;
use App\Jobs\GenerateBlueprintTagQuestionSuggestionJob;
use App\Jobs\GenerateBlueprintTagSuggestionsJob;
use App\Models\BlueprintTagRun;
use App\Models\BlueprintTagSuggestion;
use App\Models\Question;
use App\Models\QuestionBank;
use App\Models\User;
use App\Notifications\BlueprintTagsReadyNotification;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->teacher = User::factory()->create(['user_type' => UserTypeEnum::TEACHER]);
    $this->actingAs($this->teacher, 'sanctum');
    $this->bank = QuestionBank::factory()->create(['user_id' => $this->teacher->id]);
});

function createBlueprintDocxUpload(): UploadedFile
{
    $word = new PhpWord();
    $section = $word->addSection();
    $table = $section->addTable();
    $table->addRow();
    $table->addCell()->addText('Sub Bab / Sub Materi');
    $table->addCell()->addText('Indikator Soal');
    $table->addRow();
    $table->addCell()->addText('Norma dan Aturan');
    $table->addCell()->addText('Siswa menjelaskan aturan di masyarakat.');

    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'blueprint-'.uniqid('', true).'.docx';
    IOFactory::createWriter($word, 'Word2007')->save($path);
    $contents = file_get_contents($path);
    unlink($path);

    return UploadedFile::fake()->createWithContent('kisi-kisi.docx', $contents);
}

it('stores a parsed blueprint while the question bank is empty', function () {
    Bus::fake();

    $response = $this->post(
        "/api/v1/question-banks/{$this->bank->id}/blueprint-tags",
        ['file' => createBlueprintDocxUpload()],
        ['Accept' => 'application/json']
    );

    $response->assertCreated()
        ->assertJsonPath('data.status', 'waiting_for_questions')
        ->assertJsonMissingPath('data.markdown');

    $run = BlueprintTagRun::query()->where('question_bank_id', $this->bank->id)->firstOrFail();
    expect($run->markdown)->toContain('Norma dan Aturan');
    expect($run->blueprint_rows)->toHaveCount(1);

    $this->assertDatabaseHas('blueprint_tag_runs', [
        'question_bank_id' => $this->bank->id,
        'status' => 'waiting_for_questions',
    ]);
    Bus::assertNotDispatched(GenerateBlueprintTagSuggestionsJob::class);
});

it('queues analysis on upload when the bank already has questions', function () {
    Bus::fake();
    $question = Question::factory()->withoutOptions()->create();
    $this->bank->questions()->attach($question);

    $response = $this->post(
        "/api/v1/question-banks/{$this->bank->id}/blueprint-tags",
        ['file' => createBlueprintDocxUpload()],
        ['Accept' => 'application/json']
    );

    $response->assertCreated()->assertJsonPath('data.status', 'queued');
    Bus::assertDispatched(GenerateBlueprintTagSuggestionsJob::class);
});

it('applies reviewed tags without removing existing tags', function () {
    $question = Question::factory()->withoutOptions()->create();
    $this->bank->questions()->attach($question);
    $tagType = (string) $this->bank->subject_id;
    $question->syncTagsWithType(['Existing topic'], $tagType);

    $run = BlueprintTagRun::query()->create([
        'question_bank_id' => $this->bank->id,
        'user_id' => $this->teacher->id,
        'source_filename' => 'kisi-kisi.docx',
        'markdown' => '| Submateri | Indikator |',
        'blueprint_rows' => [],
        'status' => 'ready_for_review',
        'total_questions' => 1,
        'processed_questions' => 1,
    ]);
    $suggestion = BlueprintTagSuggestion::query()->create([
        'question_bank_blueprint_id' => $run->id,
        'question_id' => $question->id,
        'matched_subtopic' => 'Norma dan Aturan',
        'matched_indicator' => 'Menjelaskan aturan.',
        'confidence' => 90,
        'reviewed_tag' => 'Norma dan Aturan',
    ]);

    $this->putJson("/api/v1/blueprint-tag-runs/{$run->id}/review", [
        'suggestions' => [[
            'id' => $suggestion->id,
            'selected' => true,
            'tag_name' => 'Norma dan Aturan',
        ]],
    ])->assertOk();

    $this->postJson("/api/v1/blueprint-tag-runs/{$run->id}/apply")
        ->assertOk()
        ->assertJsonPath('data.applied_count', 1);

    expect($question->fresh()->tagsWithType($tagType)->pluck('name')->all())
        ->toContain('Existing topic', 'Norma dan Aturan');
    expect($run->fresh()->status)->toBe('completed');
});

it('dispatches one background job per question and records batch progress', function () {
    Bus::fake();
    $questions = Question::factory()->withoutOptions()->count(2)->create();
    $this->bank->questions()->attach($questions->pluck('id'));
    $run = BlueprintTagRun::query()->create([
        'question_bank_id' => $this->bank->id,
        'user_id' => $this->teacher->id,
        'source_filename' => 'kisi-kisi.docx',
        'markdown' => '| Materi | Submateri |',
        'blueprint_rows' => [],
        'status' => 'queued',
        'total_questions' => 2,
    ]);

    (new GenerateBlueprintTagSuggestionsJob($run))->handle();

    expect($run->fresh()->status)->toBe('processing');
    Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->count() === 2
        && $batch->jobs->every(fn ($job): bool => $job instanceof GenerateBlueprintTagQuestionSuggestionJob));
});

it('provides persistent review notifications with a link to the exact blueprint run', function () {
    $run = BlueprintTagRun::query()->create([
        'question_bank_id' => $this->bank->id,
        'user_id' => $this->teacher->id,
        'source_filename' => 'kisi-kisi.docx',
        'markdown' => '| Materi | Submateri |',
        'blueprint_rows' => [],
        'status' => 'ready_for_review',
        'total_questions' => 1,
        'processed_questions' => 1,
    ]);
    $this->teacher->notify(new BlueprintTagsReadyNotification($run));

    $response = $this->getJson('/api/v1/notifications')
        ->assertOk()
        ->assertJsonPath('data.unread_count', 1)
        ->assertJsonPath('data.notifications.0.data.type', 'blueprint_tags_ready')
        ->assertJsonPath('data.notifications.0.data.url', "/admin/question-banks/{$this->bank->id}?blueprintRun={$run->id}");

    $notificationId = $response->json('data.notifications.0.id');
    $this->postJson("/api/v1/notifications/{$notificationId}/read")->assertOk();

    expect($this->teacher->unreadNotifications()->count())->toBe(0);
});
