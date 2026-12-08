<?php

use App\Http\Controllers\StarttooUsedController as C;
use App\Http\Middleware\StarttooDatabase;
use Illuminate\Support\Facades\Route;

// 중고거래(작가 전용). 승인 작가가 아니면 서비스가 403(USED_ARTIST_ONLY)을 돌려준다.
// throttle 세 번째 값(이름)으로 주소마다 따로 센다.
Route::prefix('v1/projects/starttoo/used')->middleware([StarttooDatabase::class])->group(function () {
    Route::get('/', [C::class, 'feed']);
    Route::post('/', [C::class, 'create'])->middleware('throttle:10,1,used-create');
    Route::get('options', [C::class, 'options']);
    Route::get('likes', [C::class, 'likes']);
    Route::get('mine', [C::class, 'mine']);
    Route::get('keywords', [C::class, 'keywords']);
    Route::post('keywords', [C::class, 'addKeyword'])->middleware('throttle:30,1,used-keyword');
    Route::post('keywords/{keyword}', [C::class, 'updateKeyword'])->whereNumber('keyword')->middleware('throttle:30,1,used-keyword');
    Route::post('keywords/{keyword}/delete', [C::class, 'deleteKeyword'])->whereNumber('keyword');
    Route::get('chats', [C::class, 'chats']);
    Route::get('chats/unread', [C::class, 'unread']);
    Route::get('chats/{room}', [C::class, 'chat'])->whereNumber('room');
    Route::get('chats/{room}/messages', [C::class, 'messages'])->whereNumber('room');
    Route::post('chats/{room}/messages', [C::class, 'send'])->whereNumber('room')->middleware('throttle:60,1,used-message');
    Route::post('chats/{room}/read', [C::class, 'read'])->whereNumber('room');
    Route::get('{item}', [C::class, 'show'])->whereNumber('item');
    Route::post('{item}/edit', [C::class, 'update'])->whereNumber('item')->middleware('throttle:20,1,used-edit');
    Route::post('{item}/status', [C::class, 'status'])->whereNumber('item')->middleware('throttle:30,1,used-status');
    Route::post('{item}/bump', [C::class, 'bump'])->whereNumber('item');
    Route::post('{item}/hide', [C::class, 'hide'])->whereNumber('item');
    Route::post('{item}/like', [C::class, 'like'])->whereNumber('item')->middleware('throttle:60,1,used-like');
    Route::post('{item}/chat', [C::class, 'startChat'])->whereNumber('item')->middleware('throttle:30,1,used-chat');
});
