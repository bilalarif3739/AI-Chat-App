<?php

use App\Http\Controllers\ConversationController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.token')->group(function () {
    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::post('/conversations', [ConversationController::class, 'store']);
    Route::post('/conversations/{conversationId}/messages', [ConversationController::class, 'sendMessage'])
        ->whereNumber('conversationId');
    Route::delete('/conversations/{conversationId}/messages', [ConversationController::class, 'clearMessages'])
        ->whereNumber('conversationId');
    Route::get('/conversations/{conversationId}', [ConversationController::class, 'show'])
        ->whereNumber('conversationId');
    Route::delete('/conversations/{conversationId}', [ConversationController::class, 'destroy'])
        ->whereNumber('conversationId');

         Route::put('/conversations/{conversationId}', [ConversationController::class, 'update']);
});
