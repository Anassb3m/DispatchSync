<?php

use App\Http\Controllers\DispatchWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/dispatch', DispatchWebhookController::class);
