<?php

use App\Http\Controllers\StarttooReservationController as C;
use App\Http\Middleware\StarttooDatabase;
use Illuminate\Support\Facades\Route;

// 결제 예약(Phase 1): 견적 → 고지 동의 → 예약금 결제 → 예약 확정
Route::prefix('v1/projects/starttoo')->middleware([StarttooDatabase::class])->group(function () {
    Route::get('reservations', [C::class, 'list']);
    Route::get('reservations/{reservation}', [C::class, 'show'])->whereNumber('reservation');
    Route::get('reservations/quote-form/{consultation}', [C::class, 'quoteForm'])->whereNumber('consultation');
    Route::get('reservations/quotes/{quote}/checkout', [C::class, 'checkout'])->whereNumber('quote');
    Route::post('reservations/quotes/{quote}/prepare', [C::class, 'prepare'])->whereNumber('quote')->middleware('throttle:20,1,rsv-prepare');
    Route::post('reservations/quotes/{quote}/cancel', [C::class, 'cancelQuote'])->whereNumber('quote')->middleware('throttle:20,1,rsv-quote-cancel');
    Route::post('reservations/payments/{payment}/complete', [C::class, 'complete'])
        ->where('payment', '[A-Za-z0-9\-]{1,64}')->middleware('throttle:30,1,rsv-complete');
});

// 결제대행사(포트원) 웹훅 — 로그인 없음, 서명으로 확인
Route::post('v1/projects/starttoo/payments/webhook', [C::class, 'webhook'])
    ->middleware([StarttooDatabase::class, 'throttle:300,1,rsv-webhook']);
