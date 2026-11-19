<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\OpenRouterController;
use App\Http\Middleware\EmailLinkExpired;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\PasswordResetLinkExpired;
use Illuminate\Support\Facades\Route;

 //Route::prefix('v1')->group(function () {

    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:10,1');

    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware([ 'throttle:10,1', EnsureEmailIsVerified::class]);

    Route::get('/auth/verify/{token}', [InvitationController::class, 'accountverify'])
        ->middleware(EmailLinkExpired::class)
        ->name('verify-account');

    Route::post('/forgetpassword', [InvitationController::class, 'forgetpassword'])
        ->middleware('throttle:5,1');
   

    Route::post('/forgetpassword/{token}', [AuthController::class, 'forgetpassword'])
        ->middleware(PasswordResetLinkExpired::class);

    Route::middleware('auth.token')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        
        Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
        Route::patch('/auth/profile', [AuthController::class, 'updateProfile']);
        Route::delete('/auth/account', [AuthController::class, 'deleteAccount']);

        Route::get('/openrouter/models', [OpenRouterController::class, 'models']);
        Route::get('/openrouter/key', [OpenRouterController::class, 'showKey']);
        Route::put('/openrouter/key', [OpenRouterController::class, 'saveKey']);
        Route::delete('/openrouter/key', [OpenRouterController::class, 'deleteKey']);

        Route::get('/conversations', [ChatController::class, 'index']);
        Route::post('/conversations', [ChatController::class, 'store']);
        Route::get('/conversations/{conversation}/messages', [ChatController::class, 'messages']);
        Route::post('/conversations/{conversation}/messages', [ChatController::class, 'send']);
        Route::post('/conversations/{conversation}/messages/stream', [ChatController::class, 'stream']);
        Route::post(
            '/conversations/{conversation}/messages/{message}/regenerate',
            [ChatController::class, 'regenerate'],
        );
    });
// });