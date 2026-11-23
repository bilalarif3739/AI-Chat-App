<?php

use App\Http\Controllers\LibraryController;
use App\Http\Controllers\ProjectController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.token')->group(function () {
    Route::get('/library/items', [LibraryController::class, 'index']);
    Route::post('/library/items', [LibraryController::class, 'store']);
    Route::get('/library/items/{itemId}', [LibraryController::class, 'show'])->whereNumber('itemId');
    Route::get('/library/items/{itemId}/file', [LibraryController::class, 'download'])
        ->whereNumber('itemId')
        ->name('library-items.file');
    Route::patch('/library/items/{itemId}', [LibraryController::class, 'update'])->whereNumber('itemId');
    Route::delete('/library/items/{itemId}', [LibraryController::class, 'destroy'])->whereNumber('itemId');

    Route::get('/projects', [ProjectController::class, 'index']);
    Route::post('/projects', [ProjectController::class, 'store']);
    Route::get('/projects/{projectId}', [ProjectController::class, 'show'])->whereNumber('projectId');
    Route::patch('/projects/{projectId}', [ProjectController::class, 'update'])->whereNumber('projectId');
    Route::delete('/projects/{projectId}', [ProjectController::class, 'destroy'])->whereNumber('projectId');

    Route::get('/projects/{projectId}/conversations', [ProjectController::class, 'conversations'])->whereNumber('projectId');
    Route::post('/projects/{projectId}/conversations/{conversationId}', [ProjectController::class, 'attachConversation'])
        ->whereNumber(['projectId', 'conversationId']);
    Route::delete('/projects/{projectId}/conversations/{conversationId}', [ProjectController::class, 'detachConversation'])
        ->whereNumber(['projectId', 'conversationId']);
});
