<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json([
    'status' => 'ok',
    'service' => 'laravel-monolith',
    'time' => now()->toIso8601String(),
]));

Route::view('/', 'app');
Route::view('/database', 'app');
Route::view('/dev/minio', 'app');
Route::view('/admin', 'app');
Route::view('/admin/laws', 'app');
Route::view('/admin/upload', 'app');
Route::view('/admin/upload/historical', 'app');
Route::view('/admin/ocr-queue', 'app');
Route::view('/admin/relations', 'app');
Route::view('/admin/show-relations', 'app');
Route::view('/admin/show-relations/{documentId}', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/admin/reports', 'app');
Route::view('/admin/oversight', 'app');
Route::view('/admin/oversight-mail', 'app');
Route::view('/oversight/notice/{documentId}', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/admin/audit-logs', 'app');
Route::view('/admin/users', 'app');
Route::view('/admin/users/{username}', 'app');
Route::view('/upload', 'app');
Route::view('/documents/{documentId}/review', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/documents/{documentId}/edit', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/documents/{documentId}/compose', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/documents/{documentId}/preview', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/documents/{documentId}/rag', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/documents/{documentId}/result', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/documents/{documentId}/law-info', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/documents/{documentId}/relations', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/documents/{documentId}/permissions', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/documents/{documentId}/esign', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/documents/{documentId}/esign/preview', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/documents/{documentId}/esign/status', 'app')->where('documentId', '[A-Za-z0-9_\-]+');
Route::view('/law/{documentId}', 'app')->where('documentId', '[A-Za-z0-9_\-]+');

Route::fallback(function (Request $request) {
    abort_if($request->is('api', 'api/*'), 404);

    return view('app');
});
