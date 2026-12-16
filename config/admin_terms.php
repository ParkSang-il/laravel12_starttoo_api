<?php

/*
 * 운영 콘솔 「이 화면의 용어」(화면 맨 아래, 접힘). 문구는 이 파일 한 곳에만 둔다.
 *
 * 화면 키 = 라우트 이름(admin.*) → [[경로, 명칭, 설명], ...]
 *   경로: 화면 안에서 그 명칭이 있는 곳(예: 「상단 탭」, 「목록 › 상태」). 비우면 명칭만 보인다.
 *   명칭: 화면에 보이는 이름 그대로
 *   설명: 한두 문장
 * 키가 없거나 목록이 비면 아무것도 그리지 않는다(resources/views/admin/partials/terms.blade.php).
 * 문구 출처: 기획안 부록 「화면별 용어」.
 */
return [
    'admin.dashboard' => [],
    'admin.members' => [],
    'admin.members.show' => [],
    'admin.used' => [],
    'admin.artist-review' => [],
    'admin.contents' => [],
    'admin.contents.show' => [],
    'admin.contents.comments' => [],
    'admin.reports' => [],
    'admin.direct-bookings' => [],
    'admin.booking-checks' => [],
    'admin.sanctions' => [],
    'admin.open-quotes' => [],
    'admin.payments' => [],
    'admin.payments.show' => [],
    'admin.cases' => [],
    'admin.rules' => [],
    'admin.ads' => [],
    'admin.ad-sales' => [],
    'admin.settings' => [],
    'admin.ai-usage' => [],
    'admin.ai-jobs' => [],
    'admin.ai-jobs.videos' => [],
    'admin.videos.play' => [],
    'admin.virtual-models' => [],
    'admin.chats' => [],
    'admin.inquiries' => [],
    'admin.push' => [],
    'admin.notices' => [],
    'admin.features' => [],
    'admin.search-tags' => [],
    'admin.app-version' => [],
];
