<?php

// Legacy administrative web routes have been retired. Health: GET /up.

use App\Http\Controllers\StarttooShareController;
use Illuminate\Support\Facades\Route;

// STARTTOO 공유 링크: 앱 연결 파일(iOS Universal Links · Android App Links)과 미리보기 페이지.
Route::get('.well-known/apple-app-site-association', [StarttooShareController::class, 'appleAssociation']);
Route::get('apple-app-site-association', [StarttooShareController::class, 'appleAssociation']);
Route::get('.well-known/assetlinks.json', [StarttooShareController::class, 'assetLinks']);
// 소개(마케팅) 페이지(App Store Connect 「마케팅 URL」)
Route::get('/', fn () => view('starttoo.home'))->name('starttoo.home');
// 개인정보 처리방침(앱 설정 · 스토어 등록 · 광고 문의 화면에서 연결)
Route::get('privacy', fn () => view('starttoo.privacy', ['p' => config('starttoo.privacy')]))->name('starttoo.privacy');
// 서비스 이용약관(같은 운영자 정보 · 시행일을 쓴다)
Route::get('terms', fn () => view('starttoo.terms', ['p' => config('starttoo.privacy')]))->name('starttoo.terms');
// 아동 안전 표준(Google Play CSAE 정책 — Play Console 「안전 표준 URL」)
Route::get('child-safety', fn () => view('starttoo.child-safety', ['p' => config('starttoo.privacy')]))->name('starttoo.child-safety');
// 고객 지원(App Store Connect 「지원 URL」)
Route::get('support', fn () => view('starttoo.support', ['p' => config('starttoo.privacy')]))->name('starttoo.support');
Route::middleware('throttle:120,1,share-page')->group(function () {
    foreach (StarttooShareController::PATHS as $path) {
        Route::get(ltrim($path, '/'), [StarttooShareController::class, 'show']);
    }
});
