<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\PaymentLinkController;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/up', function () {
    return response()->json(['status' => 'up']);
});

// ===== Routes publiques de paiement par lien (SANS auth — lien dans l'email) =====
Route::get('/payment/{token}', [PaymentLinkController::class, 'show']);
Route::post('/payment/{token}/pay', [PaymentLinkController::class, 'pay']);
