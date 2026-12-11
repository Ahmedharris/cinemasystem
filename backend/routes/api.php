<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\MovieController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\ShowtimeController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VenueController;
use Illuminate\Support\Facades\Route;

/*
| QISSA REST API  (all routes are prefixed with /api)
|
| Module 1 - Users & Security
*/

// Public: sign in, sign up and password reset (rate limited against guessing)
Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

    // Signed-in users
    Route::middleware('auth.token')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::put('profile', [AuthController::class, 'updateProfile']);
        Route::put('password', [AuthController::class, 'changePassword']);
    });
});

/*
| Module 2 - Movie catalogue
*/
Route::get('catalogue', [MovieController::class, 'catalogue']); // public

Route::middleware(['auth.token', 'role:CUSTOMER'])->group(function () {
    Route::post('movies/{id}/reviews', [MovieController::class, 'storeReview'])->whereNumber('id')->middleware('throttle:20,1');
});

Route::middleware(['auth.token', 'role:ADMIN,MANAGER'])->group(function () {
    Route::post('movies', [MovieController::class, 'store']);
    Route::put('movies/{id}', [MovieController::class, 'update'])->whereNumber('id');
    Route::delete('movies/{id}', [MovieController::class, 'destroy'])->whereNumber('id');
    Route::post('genres', [MovieController::class, 'storeGenre']);
    Route::delete('genres/{id}', [MovieController::class, 'destroyGenre'])->whereNumber('id');
    Route::delete('reviews/{id}', [MovieController::class, 'destroyReview'])->whereNumber('id');
});

/*
| Module 3 - Cinemas, screens and seats
*/
Route::get('venues', [VenueController::class, 'venues']); // public

Route::middleware(['auth.token', 'role:ADMIN'])->group(function () {
    Route::post('cinemas', [VenueController::class, 'storeCinema']);
    Route::put('cinemas/{id}', [VenueController::class, 'updateCinema'])->whereNumber('id');
    Route::delete('cinemas/{id}', [VenueController::class, 'destroyCinema'])->whereNumber('id');
    Route::post('screens', [VenueController::class, 'storeScreen']);
    Route::put('screens/{id}', [VenueController::class, 'updateScreen'])->whereNumber('id');
    Route::delete('screens/{id}', [VenueController::class, 'destroyScreen'])->whereNumber('id');
    Route::put('screens/{id}/seats', [VenueController::class, 'saveSeatLayout'])->whereNumber('id');
    Route::put('seat-categories/{id}', [VenueController::class, 'updateSeatCategory'])->whereNumber('id');
});

/*
| Module 4 - Showtimes and pricing
*/
Route::get('showtimes', [ShowtimeController::class, 'index']); // public

Route::middleware(['auth.token', 'role:ADMIN,MANAGER'])->group(function () {
    Route::post('showtimes', [ShowtimeController::class, 'store']);
    Route::put('showtimes/{id}', [ShowtimeController::class, 'update'])->whereNumber('id');
    Route::post('showtimes/{id}/cancel', [ShowtimeController::class, 'cancel'])->whereNumber('id');
});

/*
| Module 5 - Promotions
*/
Route::get('promotions', [PromotionController::class, 'index']); // public: codes usable right now

Route::middleware(['auth.token', 'role:ADMIN,MANAGER'])->group(function () {
    Route::get('promotions/all', [PromotionController::class, 'all']);
    Route::post('promotions', [PromotionController::class, 'store']);
    Route::put('promotions/{id}', [PromotionController::class, 'update'])->whereNumber('id');
    Route::delete('promotions/{id}', [PromotionController::class, 'destroy'])->whereNumber('id');
});

// Administrators only
Route::middleware(['auth.token', 'role:ADMIN'])->group(function () {
    Route::get('users', [UserController::class, 'index']);
    Route::post('users', [UserController::class, 'store']);
    Route::put('users/{id}', [UserController::class, 'update'])->whereNumber('id');
    Route::delete('users/{id}', [UserController::class, 'destroy'])->whereNumber('id');
    Route::post('users/{id}/reset-password', [UserController::class, 'resetPassword'])->whereNumber('id');

    Route::get('audit-logs', [AuditLogController::class, 'index']);
});
