<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\MovieController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\FoodController;
use App\Http\Controllers\ReportController;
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

/*
| Module 6 - Bookings, tickets and counter sales
*/
Route::get('showtimes/{id}/taken-seats', [BookingController::class, 'takenSeats'])->whereNumber('id'); // public: seat map

Route::middleware(['auth.token', 'role:CUSTOMER'])->group(function () {
    Route::get('bookings/mine', [BookingController::class, 'mine']);
    Route::post('bookings', [BookingController::class, 'store'])->middleware('throttle:30,1');
    Route::put('bookings/{id}/seats', [BookingController::class, 'replaceSeats'])->whereNumber('id');
    Route::put('bookings/{id}/food', [BookingController::class, 'setFood'])->whereNumber('id');
    Route::post('bookings/{id}/promo', [BookingController::class, 'applyPromo'])->whereNumber('id')->middleware('throttle:20,1');
    Route::delete('bookings/{id}/promo', [BookingController::class, 'removePromo'])->whereNumber('id');
    Route::post('bookings/{id}/pay', [BookingController::class, 'pay'])->whereNumber('id')->middleware('throttle:20,1');
});

// the owner (customer) or staff of the booking's cinema; the controller decides
Route::middleware('auth.token')->group(function () {
    Route::get('bookings/{id}', [BookingController::class, 'show'])->whereNumber('id');
    Route::post('bookings/{id}/cancel', [BookingController::class, 'cancel'])->whereNumber('id');
});

Route::middleware(['auth.token', 'role:ADMIN,MANAGER,BOX_OFFICE'])->group(function () {
    Route::get('bookings', [BookingController::class, 'index']);
    Route::post('counter/sale', [BookingController::class, 'counterSale'])->middleware('throttle:60,1');
    Route::get('tickets/{code}', [TicketController::class, 'lookup']);
    Route::post('tickets/check-in', [TicketController::class, 'checkIn']);
});

/*
| Module 8 - Food menu and food orders
*/
Route::get('food', [FoodController::class, 'index']); // public: the menu

Route::middleware(['auth.token', 'role:ADMIN,MANAGER'])->group(function () {
    Route::get('food/all', [FoodController::class, 'all']);
    Route::post('food', [FoodController::class, 'store']);
    Route::put('food/{id}', [FoodController::class, 'update'])->whereNumber('id');
    Route::delete('food/{id}', [FoodController::class, 'destroy'])->whereNumber('id');
    Route::put('food-orders/{id}/status', [FoodController::class, 'setOrderStatus'])->whereNumber('id');
});

/*
| Module 9 - Dashboard and reports
*/
Route::get('reports/dashboard', [ReportController::class, 'dashboard'])->middleware(['auth.token', 'role:ADMIN,MANAGER,BOX_OFFICE']);
Route::get('reports/summary', [ReportController::class, 'summary'])->middleware(['auth.token', 'role:ADMIN,MANAGER']);

/*
| Module 7 - Payments and refunds ledger
*/
Route::middleware(['auth.token', 'role:ADMIN,MANAGER'])->group(function () {
    Route::get('payments', [PaymentController::class, 'index']);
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
