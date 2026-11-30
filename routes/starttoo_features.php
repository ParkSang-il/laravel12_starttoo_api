<?php

use App\Http\Controllers\StarttooFeatureController as C;
use App\Http\Middleware\StarttooDatabase;
use Illuminate\Support\Facades\Route;

// 특집(큐레이션) 1차 — FEAT-01 목록(?placement=discover|feed) · FEAT-02 상세 · 저장 · 기록(모아서)
Route::prefix('v1/projects/starttoo/features')->middleware([StarttooDatabase::class])->group(function () {
    Route::get('/', [C::class, 'index'])->middleware('throttle:120,1,features');
    Route::get('{slug}', [C::class, 'show'])->where('slug', '[a-z0-9-]{1,60}')->middleware('throttle:120,1,feature-show');
    Route::post('{slug}/save', [C::class, 'save'])->where('slug', '[a-z0-9-]{1,60}')->middleware('throttle:30,1,feature-save');
    Route::post('{slug}/events', [C::class, 'events'])->where('slug', '[a-z0-9-]{1,60}')->middleware('throttle:30,1,feature-events');
});

// 2-14 특집 제안(작가): 목록 · 수락(작품 바꾸기 · SNS 동의) · 거절 · 특집에서 빼기
Route::prefix('v1/projects/starttoo/studio/feature-invites')->middleware([StarttooDatabase::class])->group(function () {
    Route::get('/', [C::class, 'invites']);
    Route::post('{invite}', [C::class, 'respond'])->whereNumber('invite')->middleware('throttle:30,1,feature-invite');
});
