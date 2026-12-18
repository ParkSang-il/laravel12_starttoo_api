<?php

use App\Http\Controllers\Admin\AdminAdSalesController;
use App\Http\Controllers\Admin\AdminAiController;
use App\Http\Controllers\Admin\AdminAppVersionController;
use App\Http\Controllers\Admin\AdminArtistAdsController;
use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminCommentsController;
use App\Http\Controllers\Admin\AdminCommsController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\AdminFeaturesController;
use App\Http\Controllers\Admin\AdminInquiryController;
use App\Http\Controllers\Admin\AdminModerationController;
use App\Http\Controllers\Admin\AdminReservationController;
use App\Http\Controllers\Admin\AdminSearchTagsController;
use Illuminate\Support\Facades\Route;

/*
| STARTTOO 운영 콘솔 (docs/admin.md, 디자인 M-01 ~ M-09)
| bootstrap/app.php 에서 'web' 미들웨어(세션 · CSRF)로 등록한다.
| admin.console      : 접속 IP 제한 · 스타투 DB · 검색엔진 차단 헤더
| admin.console:auth : + 관리자 로그인 확인(앱 회원 로그인과 완전히 분리)
| 처리 권한은 컨트롤러에서 역할별로 확인한다(AdminAccounts::ABILITIES).
*/

Route::prefix('admin')->name('admin.')->group(function () {
    Route::middleware('admin.console')->group(function () {
        Route::get('login', [AdminAuthController::class, 'login'])->name('login');
        Route::post('login', [AdminAuthController::class, 'authenticate'])->name('login.submit')->middleware('throttle:5,30,admin-login');
    });

    Route::middleware('admin.console:auth')->group(function () {
        Route::post('logout', [AdminAuthController::class, 'logout'])->name('logout');

        Route::get('/', fn () => redirect()->route('admin.dashboard'));
        Route::get('dashboard', [AdminController::class, 'dashboard'])->name('dashboard');
        Route::get('members', [AdminController::class, 'members'])->name('members');
        Route::get('members/export', [AdminController::class, 'exportMembers'])->name('members.export');
        // 회원 상세 · 제재(경고 · 정지 · 정지 해제)
        Route::get('members/{id}', [AdminController::class, 'member'])->whereNumber('id')->name('members.show');
        Route::post('members/{id}/sanction', [AdminController::class, 'sanctionMember'])->whereNumber('id')->name('members.sanction');
        // 중고거래만 정지 · 해제(커뮤니티 다른 카테고리는 그대로)
        Route::post('members/{id}/used-ban', [AdminController::class, 'usedBanMember'])->whereNumber('id')->name('members.used-ban');
        // 중고거래 관리: 검토 필요 · 사기 의심 · 거래 채팅 · 감지 단어
        Route::get('used', [\App\Http\Controllers\Admin\AdminUsedController::class, 'index'])->name('used');
        Route::post('used/{id}/review', [\App\Http\Controllers\Admin\AdminUsedController::class, 'decide'])->whereNumber('id')->name('used.review');
        Route::post('used/chats/{id}/open', [\App\Http\Controllers\Admin\AdminUsedController::class, 'openChat'])->whereNumber('id')->name('used.chats.open');
        Route::post('used/words', [\App\Http\Controllers\Admin\AdminUsedController::class, 'addWord'])->name('used.words.add');
        Route::post('used/words/{id}/delete', [\App\Http\Controllers\Admin\AdminUsedController::class, 'deleteWord'])->whereNumber('id')->name('used.words.delete');

        Route::get('artists', [AdminModerationController::class, 'artistReview'])->name('artist-review');
        Route::post('artists/{id}/decide', [AdminModerationController::class, 'decideArtist'])->whereNumber('id')->name('artist-review.decide');
        Route::post('artists/{id}/revoke', [AdminModerationController::class, 'revokeArtist'])->whereNumber('id')->name('artist-review.revoke');
        Route::post('artists/{id}/revoke-cancel', [AdminModerationController::class, 'cancelRevokeArtist'])->whereNumber('id')->name('artist-review.revoke-cancel');
        Route::post('artists/{id}/revoke-confirm', [AdminModerationController::class, 'confirmRevokeArtist'])->whereNumber('id')->name('artist-review.revoke-confirm');

        Route::get('contents', [AdminModerationController::class, 'contents'])->name('contents');
        Route::post('contents/bulk', [AdminModerationController::class, 'bulkContents'])->name('contents.bulk');
        // 게시물 · 작품 상세
        Route::get('contents/{type}/{id}', [AdminModerationController::class, 'contentShow'])
            ->whereIn('type', ['artwork', 'post', 'review', 'community', 'used'])->name('contents.show');
        // 게시물 · 작품 → 댓글 탭(작품 · 게시물 · 무빙 · 커뮤니티 댓글 숨김 · 복구 · 삭제)
        Route::get('contents/comments', [AdminCommentsController::class, 'index'])->name('contents.comments');
        Route::post('contents/comments/bulk', [AdminCommentsController::class, 'bulk'])->name('contents.comments.bulk');

        Route::get('reports', [AdminModerationController::class, 'reports'])->name('reports');
        Route::post('reports/{id}/resolve', [AdminModerationController::class, 'resolveReport'])->whereNumber('id')->name('reports.resolve');

        // 직접 거래 예약(결제 꺼짐): 오늘 처리할 일 · 예약 상세 · 노쇼 / 시술 확인 / 예약금 미반환 판정
        Route::get('direct-bookings', [\App\Http\Controllers\Admin\AdminDirectBookingsController::class, 'index'])->name('direct-bookings');
        Route::post('direct-bookings/cases/{id}/decide', [\App\Http\Controllers\Admin\AdminDirectBookingsController::class, 'decide'])->whereNumber('id')->name('direct-bookings.decide');
        Route::post('direct-bookings/{id}/tool', [\App\Http\Controllers\Admin\AdminDirectBookingsController::class, 'tool'])->whereNumber('id')->name('direct-bookings.tool');
        Route::post('direct-bookings/artists/{id}/cancel-sanction', [\App\Http\Controllers\Admin\AdminDirectBookingsController::class, 'artistCancel'])->whereNumber('id')->name('direct-bookings.artist-cancel');
        Route::post('direct-bookings/customers/{id}/restrict', [\App\Http\Controllers\Admin\AdminDirectBookingsController::class, 'restrict'])->whereNumber('id')->name('direct-bookings.restrict');
        Route::post('direct-bookings/restrictions/{id}/decide', [\App\Http\Controllers\Admin\AdminDirectBookingsController::class, 'restrictDecide'])->whereNumber('id')->name('direct-bookings.restrict-decide');
        Route::post('direct-bookings/restrictions/{id}/lift', [\App\Http\Controllers\Admin\AdminDirectBookingsController::class, 'restrictLift'])->whereNumber('id')->name('direct-bookings.restrict-lift');

        // 2단계(디자인 M-28 예약 확인 건 · M-27 제재 현황): 판정 · 제한 처리는 위 direct-bookings.* 동작을 그대로 쓴다
        Route::get('booking-checks', [\App\Http\Controllers\Admin\AdminBookingChecksController::class, 'index'])->name('booking-checks');
        Route::get('sanctions', [\App\Http\Controllers\Admin\AdminSanctionsController::class, 'index'])->name('sanctions');

        // F17 오픈견적(M-OQ-01): 목록 · 상세 · 원문 열람(사유 · 30분) · 조치
        Route::get('open-quotes', [\App\Http\Controllers\Admin\AdminOpenQuotesController::class, 'index'])->name('open-quotes');
        Route::post('open-quotes/{id}/open', [\App\Http\Controllers\Admin\AdminOpenQuotesController::class, 'open'])->whereNumber('id')->name('open-quotes.open');
        Route::post('open-quotes/{id}/act', [\App\Http\Controllers\Admin\AdminOpenQuotesController::class, 'act'])->whereNumber('id')->name('open-quotes.act');

        // 예약 · 정산: 예약 · 결제 목록 · 예약 상세 · 규칙값 · 휴일(디자인 AdminPayments · AdminRsvDetail · AdminRules)
        // 결제를 끈 동안(STARTTOO_PAYMENTS_ENABLED=false) 결제 · 정산 · 돈이 움직이는 도구(F13)는 막고 직접 거래 예약으로 보낸다
        Route::middleware(\App\Http\Middleware\StarttooPaymentsOnly::class)->group(function () {
        Route::get('payments', [AdminReservationController::class, 'index'])->name('payments');
        Route::get('payments/export', [AdminReservationController::class, 'export'])->name('payments.export');
        // 예약 상세(사이드바 「예약 · 결제」가 켜지도록 payments.* 이름)
        Route::get('payments/{id}', [AdminReservationController::class, 'show'])->whereNumber('id')->name('payments.show');
        // 기한 변경(M-ADJ-01): 예약 시각 · 작업 바로 실행 · 박스페이 날짜
        Route::post('payments/{id}/adjust/schedule', [AdminReservationController::class, 'adjustSchedule'])->whereNumber('id')->name('payments.adjust.schedule');
        Route::post('payments/{id}/adjust/run', [AdminReservationController::class, 'adjustRun'])->whereNumber('id')->name('payments.adjust.run');
        Route::post('payments/{id}/adjust/project', [AdminReservationController::class, 'adjustProject'])->whereNumber('id')->name('payments.adjust.project');
        Route::post('refunds/{id}/retry', [AdminReservationController::class, 'retryRefund'])->whereNumber('id')->name('refunds.retry');
        Route::post('refunds/{id}/delay-transfer', [AdminReservationController::class, 'transferDelay'])->whereNumber('id')->name('refunds.delay-transfer');
        Route::get('cases', [AdminReservationController::class, 'cases'])->name('cases');
        Route::post('cases/{id}/decide', [AdminReservationController::class, 'decideCase'])->whereNumber('id')->name('cases.decide');
        Route::post('cases/{id}/extend', [AdminReservationController::class, 'extendCase'])->whereNumber('id')->name('cases.extend');
        });
        Route::get('rules', [AdminReservationController::class, 'rules'])->name('rules');
        Route::post('rules', [AdminReservationController::class, 'saveRules'])->name('rules.save');
        Route::post('rules/holidays', [AdminReservationController::class, 'addHoliday'])->name('rules.holidays.add');
        Route::post('rules/holidays/today', [AdminReservationController::class, 'closeToday'])->name('rules.holidays.today');
        Route::post('rules/holidays/{id}/delete', [AdminReservationController::class, 'removeHoliday'])->whereNumber('id')->name('rules.holidays.delete');

        Route::get('ads', [AdminController::class, 'ads'])->name('ads');
        Route::post('ads/{id}/toggle', [AdminController::class, 'toggleAd'])->whereNumber('id')->name('ads.toggle');
        Route::post('ads', [AdminController::class, 'storeAd'])->name('ads.store');
        Route::post('ads/admob', [AdminController::class, 'saveAdmob'])->name('ads.admob');
        // 작가가 앱에서 신청한 광고: 심사(승인 · 반려) · 상품 설정
        Route::post('ads/artist/products', [AdminArtistAdsController::class, 'products'])->name('ads.artist.products');
        Route::post('ads/artist/guide', [AdminArtistAdsController::class, 'guide'])->name('ads.artist.guide');
        Route::post('ads/artist/policy', [AdminArtistAdsController::class, 'policy'])->name('ads.artist.policy');
        Route::post('ads/artist/{id}/approve', [AdminArtistAdsController::class, 'approve'])->whereNumber('id')->name('ads.artist.approve');
        Route::post('ads/artist/{id}/reject', [AdminArtistAdsController::class, 'reject'])->whereNumber('id')->name('ads.artist.reject');
        Route::post('ads/artist/{id}', [AdminController::class, 'updateArtistAd'])->whereNumber('id')->name('ads.artist.update');
        Route::post('ads/artist/{id}/suspend', [AdminController::class, 'suspendArtistAd'])->whereNumber('id')->name('ads.artist.suspend');
        Route::post('ads/artist/{id}/resume', [AdminController::class, 'resumeArtistAd'])->whereNumber('id')->name('ads.artist.resume');
        Route::post('ads/{id}', [AdminController::class, 'updateAd'])->whereNumber('id')->name('ads.update');

        // 외부 광고 영업: 광고주 웹(/ads) 문의 → 견적(CPM) → 입금 확인 → 광고 만들기 → 성과 보고
        Route::get('ad-sales', [AdminAdSalesController::class, 'index'])->name('ad-sales');
        Route::post('ad-sales/quote', [AdminAdSalesController::class, 'quote'])->name('ad-sales.quote.new');
        Route::post('ad-sales/rates', [AdminAdSalesController::class, 'rates'])->name('ad-sales.rates');
        Route::post('ad-sales/inquiries/{id}/quote', [AdminAdSalesController::class, 'quote'])->whereNumber('id')->name('ad-sales.quote');
        Route::post('ad-sales/inquiries/{id}/reject', [AdminAdSalesController::class, 'reject'])->whereNumber('id')->name('ad-sales.reject');
        Route::post('ad-sales/inquiries/{id}/close', [AdminAdSalesController::class, 'close'])->whereNumber('id')->name('ad-sales.close');
        Route::get('ad-sales/inquiries/{id}/files/{n}', [AdminAdSalesController::class, 'file'])->whereNumber(['id', 'n'])->name('ad-sales.file');
        Route::post('ad-sales/contracts/{id}/resend', [AdminAdSalesController::class, 'resend'])->whereNumber('id')->name('ad-sales.resend');
        Route::post('ad-sales/contracts/{id}/paid', [AdminAdSalesController::class, 'paid'])->whereNumber('id')->name('ad-sales.paid');
        Route::post('ad-sales/contracts/{id}/tax', [AdminAdSalesController::class, 'tax'])->whereNumber('id')->name('ad-sales.tax');
        Route::post('ad-sales/contracts/{id}/rotate/{kind}', [AdminAdSalesController::class, 'rotate'])->whereNumber('id')->name('ad-sales.rotate');
        Route::post('ad-sales/contracts/{id}/report-mail', [AdminAdSalesController::class, 'reportMail'])->whereNumber('id')->name('ad-sales.report-mail');
        Route::post('ad-sales/contracts/{id}/ads', [AdminAdSalesController::class, 'createAd'])->whereNumber('id')->name('ad-sales.ad');
        Route::post('ad-sales/contracts/{id}/ads/{ad}/select', [AdminAdSalesController::class, 'selectAd'])->whereNumber(['id', 'ad'])->name('ad-sales.select');
        Route::post('ad-sales/contracts/{id}/end', [AdminAdSalesController::class, 'end'])->whereNumber('id')->name('ad-sales.end');
        Route::post('ad-sales/contracts/{id}/cancel', [AdminAdSalesController::class, 'cancel'])->whereNumber('id')->name('ad-sales.cancel');
        Route::post('ad-sales/contracts/{id}/memo', [AdminAdSalesController::class, 'memo'])->whereNumber('id')->name('ad-sales.memo');
        Route::get('ad-sales/contracts/{id}/cert', [AdminAdSalesController::class, 'cert'])->whereNumber('id')->name('ad-sales.cert');
        Route::post('ad-sales/advertisers/{id}/link', [AdminAdSalesController::class, 'advertiserLink'])->whereNumber('id')->name('ad-sales.advertiser.link');

        Route::get('settings', [AdminController::class, 'settings'])->name('settings');
        Route::get('settings/logs/export', [AdminController::class, 'exportLogs'])->name('settings.logs.export');
        Route::post('settings/policies/{id}', [AdminController::class, 'togglePolicy'])->name('settings.policy');

        // M-10 ~ M-13 AI 서비스
        Route::get('ai/usage', [AdminAiController::class, 'usage'])->name('ai-usage');
        Route::post('ai/usage/limit/{key}/{dir}', [AdminAiController::class, 'stepLimit'])->name('ai-usage.limit');
        Route::post('ai/usage/guard/{id}', [AdminAiController::class, 'toggleGuard'])->name('ai-usage.guard');
        Route::get('ai/jobs', [AdminAiController::class, 'jobs'])->name('ai-jobs');
        // 무빙(동영상): 작업 모니터 「영상 변환」 · 다시 변환 · 영상 재생(검수)
        // 이름을 ai-jobs.* 로 두어 사이드바 「AI · 미디어 작업」이 켜진 채로 보인다
        Route::get('ai/jobs/videos', [\App\Http\Controllers\Admin\AdminVideoController::class, 'jobs'])->name('ai-jobs.videos');
        Route::post('videos/{id}/retry', [\App\Http\Controllers\Admin\AdminVideoController::class, 'retry'])->name('videos.retry');
        Route::get('videos/{id}/play', [\App\Http\Controllers\Admin\AdminVideoController::class, 'play'])->name('videos.play');
        Route::post('ai/jobs/{id}/restore', [AdminAiController::class, 'restoreQuota'])->name('ai-jobs.restore');
        Route::get('virtual-models', [AdminAiController::class, 'virtualModels'])->name('virtual-models');
        Route::post('virtual-models/{id}/toggle', [AdminAiController::class, 'toggleModel'])->whereNumber('id')->name('virtual-models.toggle');
        Route::post('virtual-models/{id}/redo', [AdminAiController::class, 'regenerateModel'])->whereNumber('id')->name('virtual-models.redo');

        // M-14 상담 · 채팅 모니터링(모든 방 · 사유 기록 후 30분 열람 · 계좌 · 전화번호 가림)
        Route::get('chats', [AdminCommsController::class, 'chats'])->name('chats');
        Route::post('chats/{id}/open', [AdminCommsController::class, 'openChat'])->whereNumber('id')->name('chats.open');
        Route::post('chats/{id}/warn', [AdminCommsController::class, 'warnChat'])->whereNumber('id')->name('chats.warn');
        Route::post('chats/{id}/detections/resolve', [AdminCommsController::class, 'resolveDetections'])->whereNumber('id')->name('chats.detections.resolve');
        // M-15 1:1 문의(답변하면 회원에게 앱 알림)
        Route::get('inquiries', [AdminInquiryController::class, 'index'])->name('inquiries');
        Route::post('inquiries/{id}/answer', [AdminInquiryController::class, 'answer'])->whereNumber('id')->name('inquiries.answer');

        // M-16 · M-17 소통
        Route::get('push', [AdminCommsController::class, 'push'])->name('push');
        Route::post('push/send', [AdminCommsController::class, 'sendPush'])->middleware('throttle:10,1,admin-push')->name('push.send');
        Route::post('push/{id}/cancel', [AdminCommsController::class, 'cancelPush'])->whereUuid('id')->name('push.cancel');
        Route::get('notices', [AdminCommsController::class, 'notices'])->name('notices');
        Route::post('notices', [AdminCommsController::class, 'storeNotice'])->name('notices.store');
        Route::post('notices/{id}', [AdminCommsController::class, 'saveNotice'])->whereNumber('id')->name('notices.save');
        Route::post('notices/{id}/toggle', [AdminCommsController::class, 'toggleNotice'])->whereNumber('id')->name('notices.toggle');
        // 같은 화면의 FAQ 탭(사이드바 「공지 · 배너 · FAQ」가 notices.* 로 켜진다)
        Route::get('notices/faq', [AdminCommsController::class, 'faqs'])->name('notices.faq');
        Route::post('notices/faq', [AdminCommsController::class, 'storeFaq'])->name('notices.faq.store');
        Route::post('notices/faq/{id}', [AdminCommsController::class, 'saveFaq'])->whereNumber('id')->name('notices.faq.save');
        Route::post('notices/faq/{id}/toggle', [AdminCommsController::class, 'toggleFaq'])->whereNumber('id')->name('notices.faq.toggle');
        Route::post('notices/faq/{id}/delete', [AdminCommsController::class, 'deleteFaq'])->whereNumber('id')->name('notices.faq.delete');

        // M-23 특집 관리(?id= 특집 · ?tab=edit|artists|stats · ?block= 편집 블록 · ?q= 담을 항목 검색)
        Route::get('features', [AdminFeaturesController::class, 'index'])->name('features');
        Route::post('features', [AdminFeaturesController::class, 'store'])->name('features.store');
        Route::post('features/{id}/meta', [AdminFeaturesController::class, 'meta'])->whereNumber('id')->name('features.meta');
        Route::post('features/{id}/blocks', [AdminFeaturesController::class, 'addBlock'])->whereNumber('id')->name('features.blocks.add');
        Route::post('features/{id}/send', [AdminFeaturesController::class, 'send'])->whereNumber('id')->name('features.send');
        Route::post('features/{id}/drop-pending', [AdminFeaturesController::class, 'dropPending'])->whereNumber('id')->name('features.drop');
        Route::post('features/{id}/publish', [AdminFeaturesController::class, 'publish'])->whereNumber('id')->name('features.publish');
        Route::post('features/{id}/unpublish', [AdminFeaturesController::class, 'unpublish'])->whereNumber('id')->name('features.unpublish');
        Route::post('features/{id}/order/{dir}', [AdminFeaturesController::class, 'order'])->whereNumber('id')->whereIn('dir', ['up', 'down'])->name('features.order');
        Route::post('features/blocks/{block}/items', [AdminFeaturesController::class, 'addItem'])->whereNumber('block')->name('features.items.add');
        Route::post('features/blocks/{block}/{action}', [AdminFeaturesController::class, 'block'])->whereNumber('block')
            ->whereIn('action', ['up', 'down', 'toggle', 'delete', 'save'])->name('features.block');
        Route::post('features/items/{item}/{action}', [AdminFeaturesController::class, 'item'])->whereNumber('item')->whereIn('action', ['up', 'remove', 'note'])->name('features.item');
        Route::post('features/invites/{invite}/resend', [AdminFeaturesController::class, 'resend'])->whereNumber('invite')->name('features.resend');

        // M-18 검색 · 태그(단어는 쿼리 ?word= 로: 띄어쓰기 · 한글 그대로)
        Route::get('search-tags', [AdminSearchTagsController::class, 'show'])->name('search-tags');
        Route::post('search-tags/popular', [AdminSearchTagsController::class, 'togglePopular'])->name('search-tags.popular');
        Route::post('search-tags/words/{kind}', [AdminSearchTagsController::class, 'addWord'])->whereIn('kind', ['rec', 'ban'])->name('search-tags.word.add');
        Route::post('search-tags/words/{kind}/remove', [AdminSearchTagsController::class, 'removeWord'])->whereIn('kind', ['rec', 'ban'])->name('search-tags.word.remove');
        Route::post('search-tags/tags/{id?}', [AdminSearchTagsController::class, 'saveTag'])->whereNumber('id')->name('search-tags.tag.save');
        Route::post('search-tags/tags/{id}/toggle', [AdminSearchTagsController::class, 'toggleTag'])->whereNumber('id')->name('search-tags.tag.toggle');
        Route::post('search-tags/tags/{id}/delete', [AdminSearchTagsController::class, 'deleteTag'])->whereNumber('id')->name('search-tags.tag.delete');

        // M-19 앱 버전
        Route::get('app-version', [AdminAppVersionController::class, 'show'])->name('app-version');
        Route::post('app-version/{pf}/step/{key}/{dir}', [AdminAppVersionController::class, 'step'])->name('app-version.step');
        Route::post('app-version/{pf}/option/{id}', [AdminAppVersionController::class, 'option'])->name('app-version.option');
        Route::post('app-version/{pf}/save', [AdminAppVersionController::class, 'save'])->name('app-version.save');
    });
});
