<?php

use App\Http\Controllers\StarttooBookingController as C;
use App\Http\Middleware\StarttooDatabase;
use Illuminate\Support\Facades\Route;

// Phase 4 예약
Route::prefix('v1/projects/starttoo/bookings')->middleware([StarttooDatabase::class])->group(function () {
    Route::get('/', [C::class, 'list']);
    Route::post('/', [C::class, 'request'])->middleware('throttle:20,1,booking-request');
    Route::get('next', [C::class, 'next']);
    Route::get('availability/{artist}', [C::class, 'availability'])->whereNumber('artist');
    Route::get('room/{consultation}', [C::class, 'room'])->whereNumber('consultation');
    // 아티스트 스튜디오
    Route::get('calendar', [C::class, 'calendar']);
    Route::get('calendar/day', [C::class, 'day']);
    Route::get('settings', [C::class, 'settings']);
    Route::post('settings', [C::class, 'updateSettings'])->middleware('throttle:30,1,booking-settings');
    Route::post('settings/closure', [C::class, 'closure'])->middleware('throttle:60,1,booking-closure');
    Route::get('{booking}', [C::class, 'show'])->whereNumber('booking');
    foreach (['change', 'propose', 'cancel', 'confirm', 'reject', 'complete'] as $action) {
        Route::post("{booking}/$action", [C::class, $action])->whereNumber('booking')->middleware("throttle:30,1,booking-$action");
    }
    Route::post('{booking}/change/accept', [C::class, 'acceptChange'])->whereNumber('booking')->middleware('throttle:30,1,booking-change-accept');
    Route::post('{booking}/change/reject', [C::class, 'rejectChange'])->whereNumber('booking')->middleware('throttle:30,1,booking-change-reject');
    // 직접 거래(12-15): 작가 확정 후 취소 · 「시술 받았어요」 · 노쇼 신고 · 노쇼 소명 · 예약금 미반환 신고
    Route::post('{booking}/artist-cancel', [C::class, 'artistCancel'])->whereNumber('booking')->middleware('throttle:10,1,booking-artist-cancel');
    Route::post('{booking}/done-claim', [C::class, 'doneClaim'])->whereNumber('booking')->middleware('throttle:10,1,booking-done-claim');
    // 「시술 받았어요」에 작가 「아니에요」(「완료 맞아요」는 기존 complete)
    Route::post('{booking}/done-claim/dispute', [C::class, 'doneDispute'])->whereNumber('booking')->middleware('throttle:10,1,booking-done-dispute');
    Route::post('{booking}/no-show',[C::class, 'noShow'])->whereNumber('booking')->middleware('throttle:10,1,booking-no-show');
    Route::post('{booking}/no-show/appeal', [C::class, 'appeal'])->whereNumber('booking')->middleware('throttle:10,1,booking-appeal');
    Route::post('{booking}/deposit-report', [C::class, 'depositReport'])->whereNumber('booking')->middleware('throttle:10,1,booking-deposit');
});
