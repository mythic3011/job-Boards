<?php

use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterController;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Authentication Routes
|--------------------------------------------------------------------------
|
| Custom authentication routes that override or extend Laravel Fortify's
| default authentication functionality.
|
*/

// Explicit logout: redirect to login with success message (handles sign out from web.php test-nav and header)
Route::post('/logout', function (Request $request) {
    $user = $request->user();

    if ($user !== null) {
        app(AuditLogger::class)->logBusinessEvent(
            eventType: 'audit.auth.logout',
            request: $request,
            targetType: 'user',
            targetIdcode: $user->idcode,
        );
    }

    auth()->logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();
    return redirect()->route('login')->with('success', 'You have been successfully logged out.');
})->name('logout')->middleware('auth');

// Custom registration route (bypasses Fortify for now)
Route::post('/register', [RegisterController::class, 'store'])
    ->middleware(['guest'])
    ->name('register.store');

// Password reset views are owned here so Fortify cannot also register the POST handlers.
Route::get('/forgot-password', function () {
    return view('auth.forgot-password');
})->middleware(['guest'])->name('password.request');

Route::get('/reset-password/{token}', function (Request $request) {
    return view('auth.reset-password', ['request' => $request]);
})->middleware(['guest'])->name('password.reset');

// Override Fortify's password reset email route to require 2FA
Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])
    ->middleware(['guest'])
    ->name('password.email');

// Override Fortify's password reset route to require 2FA
Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])
    ->middleware(['guest'])
    ->name('password.update');
