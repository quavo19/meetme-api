<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ChatMessageController;
use App\Http\Controllers\Api\LiveKitWebhookController;
use App\Http\Controllers\Api\MeetingController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1,register:');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1,login:');
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/user', fn (Request $request) => $request->user());
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/meetings', [MeetingController::class, 'index']);
    Route::post('/meetings', [MeetingController::class, 'store'])->middleware('throttle:10,1,meeting-create:');
    Route::post('/meetings/{meeting:code}/end', [MeetingController::class, 'end'])->middleware('throttle:10,1,meeting-end:');
});
Route::get('/meetings/{meeting:code}', [MeetingController::class, 'show'])->middleware('throttle:60,1,meeting-view:');
Route::post('/meetings/{meeting:code}/join', [MeetingController::class, 'join'])->middleware('throttle:10,1,meeting-join:');
Route::get('/meetings/{meeting:code}/messages', [ChatMessageController::class, 'index'])->middleware('throttle:120,1,chat-read:');
Route::post('/meetings/{meeting:code}/messages', [ChatMessageController::class, 'store'])->middleware('throttle:60,1,chat-write:');
Route::post('/webhooks/livekit', LiveKitWebhookController::class);
