<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\WhatsAppWebhookController;
use App\Http\Controllers\Api\WhatsappApiController;
use App\Http\Controllers\Api\ProjectSdkController;
use App\Http\Controllers\Api\WhatsAppWebExtensionController;

/*
|--------------------------------------------------------------------------
| WhatsApp Webhook Routes (Public — no auth middleware)
|--------------------------------------------------------------------------
|
| GET  /api/whatsapp/webhook  → Meta verification challenge
| POST /api/whatsapp/webhook  → Incoming messages & status updates
|
*/

Route::get('/whatsapp/webhook',  [WhatsAppWebhookController::class, 'verify']);
Route::post('/whatsapp/webhook', [WhatsAppWebhookController::class, 'receive']);

Route::get('/whatsappApi',  [WhatsappApiController::class, 'whatsappApi']);

// Project Widget Script & Domain-Locked SDK Endpoint
Route::get('/sdk/widget.js', [ProjectSdkController::class, 'widgetScript'])->name('api.sdk.widget');
Route::options('/sdk/send', [ProjectSdkController::class, 'preflight']);
Route::post('/sdk/send', [ProjectSdkController::class, 'send'])->name('api.sdk.send');
Route::options('/sdk/otp/send', [ProjectSdkController::class, 'preflight']);
Route::post('/sdk/otp/send', [ProjectSdkController::class, 'sendOtp'])->name('api.sdk.otp.send');
Route::options('/sdk/otp/verify', [ProjectSdkController::class, 'preflight']);
Route::post('/sdk/otp/verify', [ProjectSdkController::class, 'verifyOtp'])->name('api.sdk.otp.verify');
Route::options('/sdk/otp/resend', [ProjectSdkController::class, 'preflight']);
Route::post('/sdk/otp/resend', [ProjectSdkController::class, 'resendOtp'])->name('api.sdk.otp.resend');
Route::options('/sdk/chat/send', [ProjectSdkController::class, 'preflight']);
Route::post('/sdk/chat/send', [ProjectSdkController::class, 'chatSend'])->name('api.sdk.chat.send');
Route::options('/sdk/chat/messages', [ProjectSdkController::class, 'preflight']);
Route::get('/sdk/chat/messages', [ProjectSdkController::class, 'chatMessages'])->name('api.sdk.chat.messages');

// Chrome Extension WhatsApp Web Session Verification Endpoints
Route::prefix('extension/whatsapp-web')->middleware('whatsapp.extension')->group(function () {
    Route::post('/status', [WhatsAppWebExtensionController::class, 'reportStatus'])->name('api.extension.whatsapp_web.status');
    Route::get('/poll', [WhatsAppWebExtensionController::class, 'pollChallenge'])->name('api.extension.whatsapp_web.poll');
    Route::post('/verify', [WhatsAppWebExtensionController::class, 'submitChallenge'])->name('api.extension.whatsapp_web.verify');
});
