<?php

use App\Http\Controllers\Api\AdminLawCommentController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DocumentFileController;
use App\Http\Controllers\Api\EsignCallbackController;
use App\Http\Controllers\Api\EsignController;
use App\Http\Controllers\Api\ExecutiveDashboardController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\ImageController;
use App\Http\Controllers\Api\LawCommentController;
use App\Http\Controllers\Api\LawSearchController;
use App\Http\Controllers\Api\LawSuggestController;
use App\Http\Controllers\Api\LookupController;
use App\Http\Controllers\Api\MasterDataController;
use App\Http\Controllers\Api\MinioTestController;
use App\Http\Controllers\Api\OriginalPdfExportController;
use App\Http\Controllers\Api\OversightController;
use App\Http\Controllers\Api\OversightMailController;
use App\Http\Controllers\Api\PdfExportController;
use App\Http\Controllers\Api\PermissionDirectoryController;
use App\Http\Controllers\Api\PermissionGroupController;
use App\Http\Controllers\Api\PipelineCallbackController;
use App\Http\Controllers\Api\RelatedDocumentsZipController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\UnitController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserSearchController;
use App\Http\Controllers\Api\WordExportController;
use App\Http\Middleware\NotInProduction;
use Illuminate\Support\Facades\Route;

Route::get('/audit-logs/export', [AuditLogController::class, 'export'])->middleware('auth.session');
Route::get('/audit-logs', [AuditLogController::class, 'index'])->middleware('auth.session');

Route::get('/health', HealthController::class);
Route::get('/lookups', LookupController::class);

Route::get('/auth/config', [AuthController::class, 'config']);
Route::post('/auth/dev-login', [AuthController::class, 'devLogin']);
Route::post('/auth/login', [AuthController::class, 'login']);
Route::post('/auth/mfa/verify', [AuthController::class, 'mfaVerify']);
Route::post('/auth/mfa/setup', [AuthController::class, 'mfaSetup']);
Route::post('/auth/mfa/enable', [AuthController::class, 'mfaEnable']);
Route::get('/auth/me', [AuthController::class, 'me']);
Route::post('/auth/logout', [AuthController::class, 'logout']);
Route::post('/auth/active-unit', [AuthController::class, 'activeUnit']);

// Dedicated unit master routes precede the generic single-sequence master controller.
foreach (['units', 'master-data/unit'] as $unitPrefix) {
    Route::prefix($unitPrefix)->controller(UnitController::class)->group(function (): void {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('/{code}', 'show');
        Route::put('/{code}', 'update');
        Route::patch('/{code}', 'update');
        Route::patch('/{code}/active', 'setActive');
        Route::delete('/{code}', 'destroy');
    });
}
Route::post('/units/sync-faculties', [UnitController::class, 'syncFaculties']);
Route::post('/units/sync-faculties/apply', [UnitController::class, 'applyFaculties']);
Route::get('/units/{code}/members', [UnitController::class, 'members']);
Route::put('/units/{code}/members', [UnitController::class, 'updateMembers']);
Route::put('/units/{code}/members/{username}', [UnitController::class, 'updateMember']);
Route::delete('/units/{code}/members/{username}', [UnitController::class, 'removeMember']);
Route::get('/users/search', UserSearchController::class);

Route::get('/reports/summary', [ReportController::class, 'summary']);
Route::get('/oversight/summary', [OversightController::class, 'summary'])->middleware('auth.session');
Route::get('/dashboard/executive', [ExecutiveDashboardController::class, 'summary'])->middleware('auth.session');
Route::get('/oversight/mail', [OversightMailController::class, 'show'])->middleware('auth.session');
Route::put('/oversight/mail', [OversightMailController::class, 'update'])->middleware('auth.session');
Route::post('/oversight/mail/send', [OversightMailController::class, 'send'])->middleware('auth.session');
Route::get('/oversight/mail/history', [OversightMailController::class, 'history'])->middleware('auth.session');
Route::get('/oversight/notice/{documentId}', [OversightMailController::class, 'notice'])
    ->middleware('signed')
    ->where('documentId', '[A-Za-z0-9_\-]+')
    ->name('oversight.notice');
Route::put('/oversight/{documentId}', [OversightController::class, 'update'])->middleware('auth.session');
Route::get('/laws/{documentId}/comments', [LawCommentController::class, 'index'])->defaults('document_context', 'public');
Route::post('/laws/{documentId}/comments', [LawCommentController::class, 'store'])->defaults('document_context', 'public');
Route::post('/laws/{documentId}/comments/{commentId}/reply', [LawCommentController::class, 'reply'])->defaults('document_context', 'public');
Route::get('/laws/{documentId}/comments/{commentId}/files/{fileId}', [LawCommentController::class, 'file'])->defaults('document_context', 'public');
Route::middleware('auth.session')->prefix('admin/comments')->group(function (): void {
    Route::get('/', [AdminLawCommentController::class, 'index']);
    Route::get('/{commentId}', [AdminLawCommentController::class, 'show']);
    Route::post('/{commentId}/reply', [AdminLawCommentController::class, 'reply']);
    Route::patch('/{commentId}/visibility', [AdminLawCommentController::class, 'visibility']);
    Route::post('/{commentId}/archive', [AdminLawCommentController::class, 'archive']);
    Route::get('/{commentId}/files/{fileId}', [AdminLawCommentController::class, 'file']);
});
Route::post('/laws/search', [LawSearchController::class, 'search'])->defaults('document_context', 'public');
Route::get('/laws/facets', [LawSearchController::class, 'facets'])->defaults('document_context', 'public');
Route::post('/laws/suggest', [LawSuggestController::class, 'suggest'])->defaults('document_context', 'public');
Route::get('/permission-directory', PermissionDirectoryController::class)->middleware('auth.session');
Route::get('/permission-groups', [PermissionGroupController::class, 'index'])->middleware('auth.session');
Route::post('/permission-groups', [PermissionGroupController::class, 'store'])->middleware('auth.session');
Route::get('/permission-groups/{groupId}', [PermissionGroupController::class, 'show'])->middleware('auth.session');
Route::put('/permission-groups/{groupId}', [PermissionGroupController::class, 'update'])->middleware('auth.session');
Route::delete('/permission-groups/{groupId}', [PermissionGroupController::class, 'destroy'])->middleware('auth.session');
Route::prefix('master-data/{kind}')->group(function (): void {
    Route::get('/', [MasterDataController::class, 'index']);
    Route::post('/', [MasterDataController::class, 'store'])->middleware('auth.session');
    Route::patch('/reorder', [MasterDataController::class, 'reorder'])->middleware('auth.session');
    Route::get('/{code}', [MasterDataController::class, 'show']);
    Route::patch('/{code}', [MasterDataController::class, 'update'])->middleware('auth.session');
    Route::post('/{code}/subtypes', [MasterDataController::class, 'subtypes'])->middleware('auth.session');
    Route::put('/{code}', [MasterDataController::class, 'update'])->middleware('auth.session');
    Route::patch('/{code}/active', [MasterDataController::class, 'setActive'])->middleware('auth.session');
    Route::delete('/{code}', [MasterDataController::class, 'destroy'])->middleware('auth.session');
});

Route::get('/documents', [UploadController::class, 'index'])->middleware('auth.session');
Route::post('/documents', [UploadController::class, 'store'])->middleware('auth.session');
Route::get('/documents/{documentId}', [UploadController::class, 'show'])->middleware('doc.read');
Route::post('/documents/{documentId}/transfer', [UploadController::class, 'transfer'])->middleware('auth.session');
Route::delete('/documents/{documentId}', [UploadController::class, 'destroy'])->middleware('auth.session');
Route::get('/documents/{documentId}/review', [ReviewController::class, 'show'])->middleware('doc.read');
Route::get('/documents/{documentId}/versions', [ReviewController::class, 'versions'])->middleware('doc.read');
Route::get('/documents/{documentId}/preview', [ReviewController::class, 'preview'])->middleware('doc.read');
Route::get('/documents/{documentId}/active-children', [ReviewController::class, 'activeChildren'])->middleware('doc.read');
Route::get('/documents/{documentId}/incoming-relations', [ReviewController::class, 'incomingRelations'])->middleware('doc.read');
Route::put('/documents/{documentId}/document-review', [ReviewController::class, 'updateDocumentReview'])->middleware('auth.session');
Route::patch('/documents/{documentId}/workflow-progress', [ReviewController::class, 'updateWorkflowProgress'])->middleware('auth.session');
Route::patch('/documents/{documentId}/rag-skip', [ReviewController::class, 'updateRagSkipped'])->middleware('auth.session');
Route::post('/documents/{documentId}/blocks/reorder', [ReviewController::class, 'reorderBlocks'])->middleware('auth.session');
Route::delete('/documents/{documentId}/blocks/{blockId}', [ReviewController::class, 'deleteBlock'])->middleware('auth.session');
Route::post('/documents/{documentId}/blocks/merge', [ReviewController::class, 'mergeBlocks'])->middleware('auth.session');
Route::post('/documents/{documentId}/blocks/restore', [ReviewController::class, 'restoreBlocks'])->middleware('auth.session');
Route::post('/documents/{documentId}/blocks/{blockId}/split', [ReviewController::class, 'splitBlock'])->middleware('auth.session');
Route::post('/documents/{documentId}/blocks', [ReviewController::class, 'createBlock'])->middleware('auth.session');
Route::patch('/documents/{documentId}/blocks/{blockId}', [ReviewController::class, 'update'])->middleware('auth.session');
Route::patch('/documents/{documentId}/blocks/{blockId}/layout', [ReviewController::class, 'updateLayout'])->middleware('auth.session');
Route::patch('/documents/{documentId}/blocks/{blockId}/size', [ReviewController::class, 'updateBlockSize'])->middleware('auth.session');
Route::post('/documents/{documentId}/blocks/{blockId}/reprocess', [ReviewController::class, 'reprocess'])->middleware('auth.session');
Route::post('/documents/{documentId}/pages/{pageNo}/reprocess', [ReviewController::class, 'reprocessPage'])->middleware('auth.session');
Route::post('/documents/{documentId}/export', [ExportController::class, 'store'])->middleware('auth.session');
Route::get('/documents/{documentId}/export-pdf/preview', [PdfExportController::class, 'preview'])->middleware('doc.read');
Route::post('/documents/{documentId}/export-pdf', [PdfExportController::class, 'store'])->middleware('auth.session');
Route::post('/documents/{documentId}/export-pdf-original', [OriginalPdfExportController::class, 'store'])->middleware('auth.session');
Route::post('/documents/{documentId}/export-word', [WordExportController::class, 'store'])->middleware('auth.session');
Route::post('/documents/{documentId}/esign/upload', [EsignController::class, 'upload'])->middleware('auth.session');
Route::post('/documents/{documentId}/esign/send', [EsignController::class, 'send'])->middleware('auth.session');
Route::post('/documents/{documentId}/esign/cancel', [EsignController::class, 'cancel'])->middleware('auth.session');
Route::get('/documents/{documentId}/esign/signed-pdf', [EsignController::class, 'signedPdf'])->middleware('doc.read');
Route::get('/documents/{documentId}/esign/preview-pdf', [EsignController::class, 'previewPdf'])->middleware('doc.read');
Route::get('/documents/{documentId}/file', [DocumentFileController::class, 'show'])->middleware('doc.read');
Route::get('/documents/{documentId}/related-download.zip', RelatedDocumentsZipController::class)->middleware('doc.read');
Route::get('/documents/{documentId}/related/{targetDocumentId}/file', [DocumentFileController::class, 'showRelated'])->middleware('doc.read');
Route::get('/documents/{documentId}/images/{filename}', [ImageController::class, 'show'])->middleware('doc.read');
Route::get('/documents/{documentId}/pages/{pageNo}/image', [ImageController::class, 'showPage'])->middleware('doc.read');

// MinIO test endpoints (dev/debug only)   404 in production.
Route::middleware(NotInProduction::class)->prefix('test/minio')->group(function (): void {
    Route::get('/bucket', [MinioTestController::class, 'bucket']);
    Route::get('/', [MinioTestController::class, 'index']);
    Route::post('/upload', [MinioTestController::class, 'upload']);
    Route::post('/presign', [MinioTestController::class, 'presign']);
});

Route::post('/internal/pipeline-callback', [PipelineCallbackController::class, 'receive'])
    ->name('pipeline.callback');

Route::match(['GET', 'POST'], '/esign/callback/{documentId}', [EsignCallbackController::class, 'receive'])
    ->where('documentId', '[A-Za-z0-9_\-]+')
    ->name('esign.callback');

Route::get('/public/reports/summary', [ReportController::class, 'summary'])->defaults('document_context', 'public');
Route::get('/relation-candidates', [UploadController::class, 'relationCandidates'])->middleware('auth.session')->defaults('document_context', 'relation');
Route::get('/relation-candidates/{documentId}/review', [ReviewController::class, 'relationCandidate'])->middleware('auth.session')->defaults('document_context', 'relation');
Route::prefix('public/documents/{documentId}')->middleware('doc.read')->group(function (): void {
    foreach ([
        '' => [UploadController::class, 'show'],
        '/review' => [ReviewController::class, 'show'],
        '/versions' => [ReviewController::class, 'versions'],
        '/preview' => [ReviewController::class, 'preview'],
        '/active-children' => [ReviewController::class, 'activeChildren'],
        '/incoming-relations' => [ReviewController::class, 'incomingRelations'],
        '/file' => [DocumentFileController::class, 'show'],
        '/related/{targetDocumentId}/file' => [DocumentFileController::class, 'showRelated'],
        '/related-download.zip' => RelatedDocumentsZipController::class,
        '/images/{filename}' => [ImageController::class, 'show'],
        '/pages/{pageNo}/image' => [ImageController::class, 'showPage'],
        '/esign/signed-pdf' => [EsignController::class, 'signedPdf'],
        '/export-pdf/preview' => [PdfExportController::class, 'preview'],
    ] as $path => $handler) {
        Route::get($path, $handler)->defaults('document_context', 'public');
    }
});

Route::get('/users', [UserController::class, 'index']);
Route::get('/users/{username}', [UserController::class, 'show']);
Route::patch('/users/{username}/disabled', [UserController::class, 'disabled']);
Route::post('/users/{username}/mfa/reset', [UserController::class, 'resetMfa']);
