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

    // Phase 2: 취소 · 일정 변경 · 시술 당일 · 잔금 · 노쇼 · 이의
    Route::get('reservations/{reservation}/cancel', [C::class, 'cancelPreview'])->whereNumber('reservation');
    Route::get('reservations/{reservation}/artist-cancel', [C::class, 'artistCancelPreview'])->whereNumber('reservation');
    Route::get('reservations/{reservation}/slots', [C::class, 'slots'])->whereNumber('reservation');
    Route::get('reservations/{reservation}/no-show', [C::class, 'noShowPreview'])->whereNumber('reservation');
    foreach ([
        'cancel' => 'cancel', 'artist-cancel' => 'artistCancel', 'change' => 'requestChange', 'propose' => 'proposeChange',
        'change/answer' => 'answerChange', 'id-check' => 'idCheck', 'complete' => 'completeSession', 'no-show' => 'noShow',
        'appeals' => 'appeal', 'balance/prepare' => 'prepareBalance',
        'session/answer' => 'answerSession', 'time-dispute' => 'timeDispute',
    ] as $path => $action) {
        Route::post("reservations/{reservation}/{$path}", [C::class, $action])->whereNumber('reservation')
            ->middleware('throttle:20,1,rsv-' . str_replace('/', '-', $path));
    }

    // Phase 3: 무료 리터치 승인 · 박스페이 작품(회차 예약 · 예상 회차 수정 · 작품 완성 · 중단)
    Route::post('reservations/quotes/{quote}/approve-free', [C::class, 'approveFree'])->whereNumber('quote')->middleware('throttle:20,1,rsv-approve-free');
    Route::get('reservations/projects/{project}', [C::class, 'project'])->whereNumber('project');
    Route::get('reservations/projects/{project}/slots', [C::class, 'projectSlots'])->whereNumber('project');
    Route::get('reservations/projects/{project}/stop', [C::class, 'stopPreview'])->whereNumber('project');
    foreach (['sessions' => 'bookSession', 'plan' => 'changePlan', 'plan/answer' => 'answerPlan', 'finish' => 'finish',
        'finish/answer' => 'answerFinish', 'stop' => 'stopProject'] as $path => $action) {
        Route::post("reservations/projects/{project}/{$path}", [C::class, $action])->whereNumber('project')
            ->middleware('throttle:20,1,rsv-project-' . str_replace('/', '-', $path));
    }

    // Phase 4: 정산 내역 · 정산 계좌(셀러 등록) · 탈퇴 미리보기 · 작가 활동 종료
    Route::get('settlements', [C::class, 'settlements']);
    Route::get('seller', [C::class, 'seller']);
    Route::post('seller', [C::class, 'saveSeller'])->middleware('throttle:10,1,rsv-seller');
    Route::get('me/withdraw-preview', [C::class, 'withdrawPreview']);
    Route::get('artist/leave', [C::class, 'leave']);
    Route::post('artist/leave', [C::class, 'requestLeave'])->middleware('throttle:10,1,rsv-leave');
    Route::delete('artist/leave', [C::class, 'cancelLeave'])->middleware('throttle:10,1,rsv-leave');
});

// 결제대행사(포트원) 웹훅 — 로그인 없음, 서명으로 확인
Route::post('v1/projects/starttoo/payments/webhook', [C::class, 'webhook'])
    ->middleware([StarttooDatabase::class, 'throttle:300,1,rsv-webhook']);
