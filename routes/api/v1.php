<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AcademicYearController;
use App\Http\Controllers\Api\V1\ActivityLogController;
use App\Http\Controllers\Api\V1\Admin\BackupController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BlueprintTagController;
use App\Http\Controllers\Api\V1\ClassroomController;
use App\Http\Controllers\Api\V1\CurriculumController;
use App\Http\Controllers\Api\V1\ExamController;
use App\Http\Controllers\Api\V1\ExamQuestionController;
use App\Http\Controllers\Api\V1\Learning\LearningLessonController;
use App\Http\Controllers\Api\V1\Learning\LearningPathController;
use App\Http\Controllers\Api\V1\Learning\LearningUnitController;
use App\Http\Controllers\Api\V1\MathQuestionController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OptionController;
use App\Http\Controllers\Api\V1\QuestionBankController;
use App\Http\Controllers\Api\V1\QuestionBankReviewerController;
use App\Http\Controllers\Api\V1\QuestionController;
use App\Http\Controllers\Api\V1\ReadingMaterialController;
use App\Http\Controllers\Api\V1\StudentController;
use App\Http\Controllers\Api\V1\SubjectController;
use App\Http\Controllers\Api\V1\TeacherController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API V1 Routes
|--------------------------------------------------------------------------
|
| Routes for API version 1.
|
|--------------------------------------------------------------------------
*/

// Public routes with auth rate limiter (10/min - brute force protection)
Route::middleware('throttle:10,1')->group(function (): void {
    Route::post('register', [AuthController::class, 'register'])->name('api.v1.register');
    Route::post('login', [AuthController::class, 'login'])->name('api.v1.login');
});

// Protected routes with authenticated rate limiter (120/min)
Route::middleware(['auth:sanctum', 'throttle:authenticated'])->group(function (): void {
    Route::post('logout', [AuthController::class, 'logout'])->name('api.v1.logout');
    Route::get('me', [AuthController::class, 'me'])->name('api.v1.me');
    Route::get('notifications', [NotificationController::class, 'index'])->name('api.v1.notifications.index');
    Route::post('notifications/{notificationId}/read', [NotificationController::class, 'markAsRead'])->name('api.v1.notifications.read');

    // Teachers
    Route::prefix('teachers')->group(function () {
        Route::post('import', [TeacherController::class, 'import'])->name('api.v1.teachers.import');
        Route::get('export/template', [TeacherController::class, 'template'])->name('api.v1.teachers.template');
        Route::get('trashed', [TeacherController::class, 'trashed'])->name('api.v1.teachers.trashed');
        Route::post('{teacher}/restore', [TeacherController::class, 'restore'])->name('api.v1.teachers.restore');
        Route::delete('{teacher}/force-delete', [TeacherController::class, 'forceDelete'])->name('api.v1.teachers.force-delete');
        Route::post('bulk-delete', [TeacherController::class, 'bulkDelete'])->name('api.v1.teachers.bulk-delete');
        Route::post('bulk-update', [TeacherController::class, 'bulkUpdate'])->name('api.v1.teachers.bulk-update');
    });
    Route::apiResource('teachers', TeacherController::class)->names('api.v1.teachers');

    // Students
    Route::prefix('students')->group(function () {
        Route::post('import', [StudentController::class, 'import'])->name('api.v1.students.import');
        Route::get('export/template', [StudentController::class, 'template'])->name('api.v1.students.template');
        Route::get('available', [StudentController::class, 'available'])->name('api.v1.students.available');
        Route::get('trashed', [StudentController::class, 'trashed'])->name('api.v1.students.trashed');
        Route::post('{student}/restore', [StudentController::class, 'restore'])->name('api.v1.students.restore');
        Route::delete('{student}/force-delete', [StudentController::class, 'forceDelete'])->name('api.v1.students.force-delete');
        Route::post('bulk-delete', [StudentController::class, 'bulkDelete'])->name('api.v1.students.bulk-delete');
        Route::post('bulk-update', [StudentController::class, 'bulkUpdate'])->name('api.v1.students.bulk-update');

        // Student Exams
        Route::prefix('exams')->group(function () {
            Route::get('history', [App\Http\Controllers\Api\V1\Student\ExamController::class, 'history'])->name('api.v1.student.exams.history');
            Route::get('/', [App\Http\Controllers\Api\V1\Student\ExamController::class, 'index'])->name('api.v1.student.exams.index');
            Route::get('{exam}', [App\Http\Controllers\Api\V1\Student\ExamController::class, 'show'])->name('api.v1.student.exams.show');
            Route::post('{exam}/start', [App\Http\Controllers\Api\V1\Student\ExamController::class, 'start'])->name('api.v1.student.exams.start');
            Route::get('{exam}/take', [App\Http\Controllers\Api\V1\Student\ExamController::class, 'take'])->name('api.v1.student.exams.take');
            Route::post('{exam}/answer', [App\Http\Controllers\Api\V1\Student\ExamController::class, 'saveAnswer'])
                ->middleware('throttle:exam-submit')
                ->name('api.v1.student.exams.answer');
            Route::post('{exam}/violation', [App\Http\Controllers\Api\V1\Student\ExamController::class, 'violation'])
                ->middleware('throttle:exam-submit')
                ->name('api.v1.student.exams.violation');
            Route::post('{exam}/finish', [App\Http\Controllers\Api\V1\Student\ExamController::class, 'finish'])
                ->middleware('throttle:exam-submit')
                ->name('api.v1.student.exams.finish');
            Route::post('restore-answers', [App\Http\Controllers\Api\V1\Student\ExamController::class, 'restoreAnswers'])
                ->middleware('throttle:exam-submit')
                ->name('api.v1.student.exams.restore-answers');
        });

        // Student Exam Results
        Route::prefix('exam-results')->group(function () {
            Route::get('/', [App\Http\Controllers\Api\V1\Student\ExamResultController::class, 'index'])->name('api.v1.student.exam-results.index');
            Route::get('leaderboard', [App\Http\Controllers\Api\V1\Student\ExamResultController::class, 'leaderboard'])->name('api.v1.student.exam-results.leaderboard');
        });

        Route::get('dashboard', [App\Http\Controllers\Api\V1\Student\DashboardController::class, 'index'])->name('api.v1.student.dashboard');
    });
    Route::apiResource('students', StudentController::class)->names('api.v1.students');

    // Subjects
    Route::prefix('subjects')->group(function () {
        Route::get('mine', [SubjectController::class, 'mine'])->name('api.v1.subjects.mine');
        Route::get('trashed', [SubjectController::class, 'trashed'])->name('api.v1.subjects.trashed');
        Route::post('{subject}/restore', [SubjectController::class, 'restore'])->name('api.v1.subjects.restore');
        Route::delete('{subject}/force-delete', [SubjectController::class, 'forceDelete'])->name('api.v1.subjects.force-delete');
        Route::post('bulk-delete', [SubjectController::class, 'bulkDelete'])->name('api.v1.subjects.bulk-delete');
        Route::post('bulk-update', [SubjectController::class, 'bulkUpdate'])->name('api.v1.subjects.bulk-update');
        Route::get('mine', [SubjectController::class, 'mine'])->name('api.v1.subjects.mine');
    });
    Route::apiResource('subjects', SubjectController::class)->names('api.v1.subjects');

    // Academic Years
    Route::prefix('academic-years')->group(function () {
        Route::get('trashed', [AcademicYearController::class, 'trashed'])->name('api.v1.academic-years.trashed');
        Route::post('{academicYear}/restore', [AcademicYearController::class, 'restore'])->name('api.v1.academic-years.restore');
        Route::delete('{academicYear}/force-delete', [AcademicYearController::class, 'forceDelete'])->name('api.v1.academic-years.force-delete');
        Route::post('bulk-delete', [AcademicYearController::class, 'bulkDelete'])->name('api.v1.academic-years.bulk-delete');
        Route::post('bulk-update', [AcademicYearController::class, 'bulkUpdate'])->name('api.v1.academic-years.bulk-update');
        Route::post('{academicYear}/set-active', [AcademicYearController::class, 'setActive'])->name('api.v1.academic-years.set-active');
    });
    Route::apiResource('academic-years', AcademicYearController::class)->names('api.v1.academic-years');

    // Classrooms
    Route::prefix('classrooms')->group(function () {
        Route::get('trashed', [ClassroomController::class, 'trashed'])->name('api.v1.classrooms.trashed');
        Route::post('{classroom}/restore', [ClassroomController::class, 'restore'])->name('api.v1.classrooms.restore');
        Route::delete('{classroom}/force-delete', [ClassroomController::class, 'forceDelete'])->name('api.v1.classrooms.force-delete');
        Route::post('bulk-delete', [ClassroomController::class, 'bulkDelete'])->name('api.v1.classrooms.bulk-delete');
        Route::post('bulk-update', [ClassroomController::class, 'bulkUpdate'])->name('api.v1.classrooms.bulk-update');
        Route::get('mine', [ClassroomController::class, 'mine'])->name('api.v1.classrooms.mine');
        Route::post('{classroom}/sync', [ClassroomController::class, 'syncStudents'])->name('api.v1.classrooms.sync');
    });
    Route::apiResource('classrooms', ClassroomController::class)->names('api.v1.classrooms');

    // Questions
    Route::prefix('questions')->group(function () {
        Route::get('trashed', [QuestionController::class, 'trashed'])->name('api.v1.questions.trashed');
        Route::post('{question}/restore', [QuestionController::class, 'restore'])->name('api.v1.questions.restore');
        Route::delete('{question}/force-delete', [QuestionController::class, 'forceDelete'])->name('api.v1.questions.force-delete');
        Route::post('bulk-delete', [QuestionController::class, 'bulkDelete'])->name('api.v1.questions.bulk-delete');
        Route::post('bulk-update', [QuestionController::class, 'bulkUpdate'])->name('api.v1.questions.bulk-update');
        Route::post('import-word', [QuestionController::class, 'importWord'])->name('api.v1.questions.import-word');
        Route::get('import-template', [QuestionController::class, 'downloadTemplate'])->name('api.v1.questions.import-template');

        // Media handling
        Route::post('{question}/media', [QuestionController::class, 'uploadMedia'])->name('api.v1.questions.media.upload');
        Route::post('{question}/media/{media}', [QuestionController::class, 'replaceMedia'])->name('api.v1.questions.media.replace');
        Route::delete('{question}/media/{media}', [QuestionController::class, 'deleteMedia'])->name('api.v1.questions.media.delete');
    });
    Route::apiResource('questions', QuestionController::class)->names('api.v1.questions');

    // Tags
    Route::get('tags', [App\Http\Controllers\Api\V1\TagController::class, 'index'])->name('api.v1.tags.index');

    // Options
    Route::prefix('options')->group(function () {
        // Media handling
        Route::post('{option}/media', [OptionController::class, 'uploadMedia'])->name('api.v1.options.media.upload');
        Route::post('{option}/media/{media}', [OptionController::class, 'replaceMedia'])->name('api.v1.options.media.replace');
        Route::delete('{option}/media/{media}', [OptionController::class, 'deleteMedia'])->name('api.v1.options.media.delete');
    });
    Route::apiResource('options', OptionController::class)->names('api.v1.options');

    // Reading Materials
    Route::prefix('reading-materials')->group(function () {
        Route::get('trashed', [ReadingMaterialController::class, 'trashed'])->name('api.v1.reading-materials.trashed');
        Route::post('{readingMaterial}/restore', [ReadingMaterialController::class, 'restore'])->name('api.v1.reading-materials.restore');
        Route::delete('{readingMaterial}/force-delete', [ReadingMaterialController::class, 'forceDelete'])->name('api.v1.reading-materials.force-delete');
        Route::post('bulk-delete', [ReadingMaterialController::class, 'bulkDelete'])->name('api.v1.reading-materials.bulk-delete');

        // Media handling
        Route::post('{readingMaterial}/media', [ReadingMaterialController::class, 'uploadMedia'])->name('api.v1.reading-materials.media.upload');
        Route::post('{readingMaterial}/media/{media}', [ReadingMaterialController::class, 'replaceMedia'])->name('api.v1.reading-materials.media.replace');
        Route::delete('{readingMaterial}/media/{media}', [ReadingMaterialController::class, 'deleteMedia'])->name('api.v1.reading-materials.media.delete');
    });
    Route::apiResource('reading-materials', ReadingMaterialController::class)->names('api.v1.reading-materials');

    // Question Banks
    Route::prefix('question-banks')->group(function () {
        Route::get('mine', [QuestionBankController::class, 'mine'])->name('api.v1.question-banks.mine');
        Route::get('public', [QuestionBankController::class, 'public'])->name('api.v1.question-banks.public');
        Route::get('{questionBank}/blueprint-tags/latest', [BlueprintTagController::class, 'latest'])->name('api.v1.question-banks.blueprint-tags.latest');
        Route::post('{questionBank}/blueprint-tags', [BlueprintTagController::class, 'store'])->name('api.v1.question-banks.blueprint-tags.store');
        Route::get('{questionBank}/export', [QuestionBankController::class, 'export'])->name('api.v1.question-banks.export');
        Route::post('{questionBank}/import', [QuestionBankController::class, 'import'])->name('api.v1.question-banks.import');
        Route::get('{questionBank}/suggestions', [QuestionBankController::class, 'suggestions'])->name('api.v1.question-banks.suggestions');
        Route::get('trashed', [QuestionBankController::class, 'trashed'])->name('api.v1.question-banks.trashed');
        Route::post('{questionBank}/restore', [QuestionBankController::class, 'restore'])->name('api.v1.question-banks.restore');
        Route::delete('{questionBank}/force-delete', [QuestionBankController::class, 'forceDelete'])->name('api.v1.question-banks.force-delete');
        Route::get('assets/backup', [QuestionBankController::class, 'backupAssets'])->name('api.v1.question-banks.assets.backup');
        Route::post('assets/restore', [QuestionBankController::class, 'restoreAssets'])->name('api.v1.question-banks.assets.restore');
    });
    Route::get('blueprint-tag-runs/{runId}', [BlueprintTagController::class, 'show'])->name('api.v1.blueprint-tag-runs.show');
    Route::post('blueprint-tag-runs/{runId}/analyze', [BlueprintTagController::class, 'analyze'])->name('api.v1.blueprint-tag-runs.analyze');
    Route::put('blueprint-tag-runs/{runId}/review', [BlueprintTagController::class, 'review'])->name('api.v1.blueprint-tag-runs.review');
    Route::post('blueprint-tag-runs/{runId}/apply', [BlueprintTagController::class, 'apply'])->name('api.v1.blueprint-tag-runs.apply');
    Route::apiResource('question-banks', QuestionBankController::class)->names('api.v1.question-banks');

    // Question Suggestions
    Route::prefix('question-suggestions')->group(function () {
        Route::get('mine', [App\Http\Controllers\Api\V1\QuestionSuggestionController::class, 'mine'])->name('api.v1.question-suggestions.mine');
        Route::post('{questionSuggestion}/approve', [App\Http\Controllers\Api\V1\QuestionSuggestionController::class, 'approve'])->name('api.v1.question-suggestions.approve');
        Route::post('{questionSuggestion}/reject', [App\Http\Controllers\Api\V1\QuestionSuggestionController::class, 'reject'])->name('api.v1.question-suggestions.reject');
    });
    Route::apiResource('question-suggestions', App\Http\Controllers\Api\V1\QuestionSuggestionController::class)->names('api.v1.question-suggestions');

    // Question Bank Reviewers
    Route::prefix('question-bank-reviewers')->group(function () {
        Route::get('mine', [QuestionBankReviewerController::class, 'mine'])->name('api.v1.question-bank-reviewers.mine');
        Route::get('public', [QuestionBankReviewerController::class, 'public'])->name('api.v1.question-bank-reviewers.public');
        Route::post('{reviewer}/approve', [QuestionBankReviewerController::class, 'approve'])->name('api.v1.question-bank-reviewers.approve');
        Route::post('{reviewer}/reject', [QuestionBankReviewerController::class, 'reject'])->name('api.v1.question-bank-reviewers.reject');
    });
    Route::apiResource('question-bank-reviewers', QuestionBankReviewerController::class)->names('api.v1.question-bank-reviewers');

    // Exams
    Route::prefix('exams')->group(function () {
        Route::get('trashed', [ExamController::class, 'trashed'])->name('api.v1.exams.trashed');
        Route::post('{exam}/restore', [ExamController::class, 'restore'])->name('api.v1.exams.restore');
        Route::delete('{exam}/force-delete', [ExamController::class, 'forceDelete'])->name('api.v1.exams.force-delete');
        Route::post('bulk-delete', [ExamController::class, 'bulkDelete'])->name('api.v1.exams.bulk-delete');
        Route::get('{exam}/live-score', [ExamController::class, 'liveScore'])->name('api.v1.exams.live-score');
        Route::post('{exam}/reset', [ExamController::class, 'resetExam'])->name('api.v1.exams.reset');
        Route::post('{exam}/add-time', [ExamController::class, 'addTime'])->name('api.v1.exams.add-time');
        Route::post('{exam}/force-finish', [ExamController::class, 'forceFinish'])->name('api.v1.exams.force-finish');
        Route::post('{exam}/reopen', [ExamController::class, 'reopen'])->name('api.v1.exams.reopen');
        Route::post('{exam}/regenerate-token', [ExamController::class, 'regenerateToken'])->name('api.v1.exams.regenerate-token');
        Route::get('{exam}/export-results', [ExamController::class, 'exportResults'])->name('api.v1.exams.export-results');
        Route::post('bulk-update', [ExamController::class, 'bulkUpdate'])->name('api.v1.exams.bulk-update');
    });
    Route::apiResource('exams', ExamController::class)->names('api.v1.exams');

    // Exam Correction
    Route::prefix('exams')->group(function () {
        Route::get('{exam}/sessions', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'index'])->name('api.v1.exams.correction.index');
        Route::get('{exam}/sessions/{examSession}/correction', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'show'])->name('api.v1.exams.correction.show');
        Route::get('{exam}/questions/{examQuestion}/correction', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'byQuestion'])->name('api.v1.exams.correction.by-question');
        Route::get('{exam}/item-analysis', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'itemAnalysis'])->name('api.v1.exams.correction.item-analysis');
        Route::post('{exam}/bulk-correction', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'bulkUpdate'])->name('api.v1.exams.correction.bulk-update');
        Route::post('{exam}/recalculate-all', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'recalculateAll'])->name('api.v1.exams.correction.recalculate-all');
        Route::post('{exam}/ai-correct', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'aiCorrect'])->name('api.v1.exams.correction.ai-correct');
        Route::post('{exam}/questions/{examQuestion}/ai-correct', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'aiCorrectByQuestion'])->name('api.v1.exams.correction.ai-correct-by-question');
        Route::post('{exam}/questions/{examQuestion}/students/{student}/ai-correct', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'aiCorrectByStudentQuestion'])->name('api.v1.exams.correction.ai-correct-by-student-question');
        Route::post('{exam}/reset-objective-correction', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'resetObjectiveCorrection'])->name('api.v1.exams.correction.reset-objective');
        Route::get('{exam}/correction-progress', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'correctionProgress'])->name('api.v1.exams.correction.progress');
        Route::delete('{exam}/sessions/{examSession}', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'destroy'])->name('api.v1.exams.correction.destroy');
        Route::put('{exam}/sessions/{examSession}/details/{examResultDetail}/answer', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'updateAnswer'])->name('api.v1.exams.correction.update-answer');
        Route::get('{exam}/sessions/{examSession}/details/{examResultDetail}/history', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'answerHistory'])->name('api.v1.exams.correction.answer-history');
        Route::post('{exam}/sessions/{examSession}/details/{examResultDetail}/restore', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'restoreAnswer'])->name('api.v1.exams.correction.restore-answer');
        Route::post('{exam}/sessions/{examSession}/details/{examResultDetail}/restore-to-version/{versionId}', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'restoreToVersion'])->name('api.v1.exams.correction.restore-to-version');
        Route::post('{exam}/sessions/{examSession}/details/{examResultDetail}/check-integrity', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'checkIntegrity'])->name('api.v1.exams.correction.check-integrity');
    });
    Route::put('sessions/{examSession}/details/{examResultDetail}', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'update'])->name('api.v1.exams.correction.update');
    Route::post('sessions/{examSession}/details/{examResultDetail}/reopen', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'reopenByDetail'])->name('api.v1.exams.correction.reopen-by-detail');
    Route::post('sessions/{examSession}/finish-correction', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'finish'])->name('api.v1.exams.correction.finish');
    Route::post('sessions/{examSession}/recalculate', [App\Http\Controllers\Api\V1\ExamCorrectionController::class, 'recalculate'])->name('api.v1.exams.correction.recalculate');

    // Exam Questions
    Route::prefix('exam-questions')->group(function () {
        Route::post('bulk-delete', [ExamQuestionController::class, 'bulkDelete'])->name('api.v1.exam-questions.bulk-delete');
        Route::post('bulk-update', [ExamQuestionController::class, 'bulkUpdate'])->name('api.v1.exam-questions.bulk-update');
    });
    Route::apiResource('exam-questions', ExamQuestionController::class)->names('api.v1.exam-questions');

    // Email verification
    Route::post('email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
        ->middleware('signed')
        ->name('verification.verify');
    Route::post('email/resend', [AuthController::class, 'resendVerificationEmail'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    // Activity Logs
    Route::get('activity-logs/mine', [ActivityLogController::class, 'mine'])->name('api.v1.activity-logs.mine');
    Route::get('activity-logs', [ActivityLogController::class, 'index'])->name('api.v1.activity-logs.index');

    // Dashboard
    Route::get('dashboard', [App\Http\Controllers\Api\V1\DashboardController::class, 'index'])->name('api.v1.dashboard');

    // Math Generator
    Route::prefix('math-generate')->group(function (): void {
        Route::post('preview', [MathQuestionController::class, 'preview'])->name('api.v1.math-generate.preview');
        Route::post('batch-preview', [MathQuestionController::class, 'batchPreview'])->name('api.v1.math-generate.batch-preview');
        Route::post('save', [MathQuestionController::class, 'save'])->name('api.v1.math-generate.save');
        Route::get('levels', [MathQuestionController::class, 'levels'])->name('api.v1.math-generate.levels');
        Route::get('domains', [MathQuestionController::class, 'domains'])->name('api.v1.math-generate.domains');
    });

    // Curricula
    Route::prefix('curricula')->group(function () {
        Route::get('phases', [CurriculumController::class, 'getPhases'])->name('api.v1.curricula.phases');
        Route::get('levels', [CurriculumController::class, 'getLevels'])->name('api.v1.curricula.levels');
        Route::get('grades', [CurriculumController::class, 'getGrades'])->name('api.v1.curricula.grades');
        Route::get('{curriculum}/subjects', [CurriculumController::class, 'subjects'])->name('api.v1.curricula.subjects');
        Route::get('{curriculum}/subjects/{subjectCode}/outcomes', [CurriculumController::class, 'subjectOutcomes'])->name('api.v1.curricula.subject-outcomes');
        Route::get('{curriculum}/subjects/{subjectCode}/objectives', [CurriculumController::class, 'subjectObjectives'])->name('api.v1.curricula.subject-objectives');
    });
    Route::apiResource('curricula', CurriculumController::class)->names('api.v1.curricula');

    // Queue Monitor
    Route::prefix('queue-monitor')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\V1\QueueMonitorController::class, 'index'])->name('api.v1.queue-monitor.index');
        Route::get('{monitor}', [App\Http\Controllers\Api\V1\QueueMonitorController::class, 'show'])->name('api.v1.queue-monitor.show');
        Route::post('{monitor}/retry', [App\Http\Controllers\Api\V1\QueueMonitorController::class, 'retry'])->name('api.v1.queue-monitor.retry');
        Route::post('{monitor}/cancel', [App\Http\Controllers\Api\V1\QueueMonitorController::class, 'cancel'])->name('api.v1.queue-monitor.cancel');
        Route::delete('{monitor}', [App\Http\Controllers\Api\V1\QueueMonitorController::class, 'destroy'])->name('api.v1.queue-monitor.destroy');
        Route::post('purge', [App\Http\Controllers\Api\V1\QueueMonitorController::class, 'purge'])->name('api.v1.queue-monitor.purge');
    });

    // Learning Paths
    Route::prefix('learning-paths')->group(function () {
        Route::get('trashed', [LearningPathController::class, 'trashed'])->name('api.v1.learning-paths.trashed');
        Route::post('{learningPath}/restore', [LearningPathController::class, 'restore'])->name('api.v1.learning-paths.restore');
        Route::delete('{learningPath}/force-delete', [LearningPathController::class, 'forceDelete'])->name('api.v1.learning-paths.force-delete');
        Route::post('bulk-delete', [LearningPathController::class, 'bulkDelete'])->name('api.v1.learning-paths.bulk-delete');
        Route::post('reorder', [LearningPathController::class, 'reorder'])->name('api.v1.learning-paths.reorder');
    });
    Route::apiResource('learning-paths', LearningPathController::class)->names('api.v1.learning-paths');

    // Learning Units
    Route::prefix('learning-units')->group(function () {
        Route::post('bulk-delete', [LearningUnitController::class, 'bulkDelete'])->name('api.v1.learning-units.bulk-delete');
        Route::post('reorder', [LearningUnitController::class, 'reorder'])->name('api.v1.learning-units.reorder');
    });
    Route::apiResource('learning-units', LearningUnitController::class)->names('api.v1.learning-units');

    // Learning Lessons
    Route::prefix('learning-lessons')->group(function () {
        Route::post('bulk-delete', [LearningLessonController::class, 'bulkDelete'])->name('api.v1.learning-lessons.bulk-delete');
        Route::post('reorder', [LearningLessonController::class, 'reorder'])->name('api.v1.learning-lessons.reorder');
        Route::post('{learningLesson}/media', [LearningLessonController::class, 'uploadMedia'])->name('api.v1.learning-lessons.media.upload');
        Route::post('{learningLesson}/media/{media}', [LearningLessonController::class, 'replaceMedia'])->name('api.v1.learning-lessons.media.replace');
        Route::delete('{learningLesson}/media/{media}', [LearningLessonController::class, 'deleteMedia'])->name('api.v1.learning-lessons.media.delete');
    });
    Route::apiResource('learning-lessons', LearningLessonController::class)->names('api.v1.learning-lessons');

    // Admin - Backup & Restore
    Route::prefix('admin')->group(function () {
        Route::post('backup/exam-answers/restore', [BackupController::class, 'restoreExamAnswers'])
            ->name('api.v1.admin.backup.exam-answers.restore');
    });
});

// Password reset routes (public with rate limiting)
Route::middleware('throttle:6,1')->group(function (): void {
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])
        ->name('password.email');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])
        ->name('password.reset');
});
