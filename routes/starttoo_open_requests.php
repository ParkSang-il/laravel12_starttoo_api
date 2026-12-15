<?php

use App\Http\Controllers\StarttooOpenRequestController as C;
use App\Http\Middleware\StarttooDatabase;
use Illuminate\Support\Facades\Route;

// F17 오픈견적
Route::prefix('v1/projects/starttoo/open-requests')->middleware([StarttooDatabase::class])->group(function () {
    // 고객
    Route::get('form', [C::class, 'form']);
    Route::post('/', [C::class, 'create'])->middleware('throttle:10,1');
    Route::get('mine', [C::class, 'mine']);
    Route::get('mine/{request}', [C::class, 'show'])->whereNumber('request');
    Route::post('mine/{request}/extend', [C::class, 'extend'])->whereNumber('request');
    Route::post('mine/{request}/close', [C::class, 'close'])->whereNumber('request');
    Route::post('mine/{request}/reopen', [C::class, 'reopen'])->whereNumber('request');
    Route::get('quotes/{quote}/booking-info', [C::class, 'bookingInfo'])->whereNumber('quote');
    Route::post('quotes/{quote}/react',[C::class, 'react'])->whereNumber('quote')->middleware('throttle:20,1');
    // 작가
    Route::get('feed', [C::class, 'feed']);
    Route::get('home-card', [C::class, 'homeCard']);
    Route::get('{request}', [C::class, 'forArtist'])->whereNumber('request');
    Route::post('{request}/quote', [C::class, 'sendQuote'])->whereNumber('request')->middleware('throttle:30,1');
    Route::post('{request}/withdraw', [C::class, 'withdraw'])->whereNumber('request');
    Route::post('{request}/card-hide', [C::class, 'hideCard'])->whereNumber('request');
});
