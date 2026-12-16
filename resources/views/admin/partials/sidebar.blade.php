@php
  // 배지 = 처리 대기 건수(AdminUi::navBadges, 대시보드 「오늘 할 일」과 같은 숫자). 메뉴 이름 = 그 화면 제목(h1)
  $badges = \App\Support\AdminUi::navBadges();
  $b = fn (string $key) => ((int) ($badges[$key] ?? 0)) ?: null;
  $i = fn (string $d) => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $d . '"/></svg>';
  // 2단계(디자인 M-24): 7묶음. 'q' 가 있는 메뉴는 같은 화면의 한 구획(탭)으로 바로 간다. 'home' = 쿼리가 없을 때 이 메뉴가 켜진 것으로 본다
  $groups = [
    ['label' => null, 'items' => [
      ['route' => 'admin.dashboard', 'label' => '오늘 할 일', 'badge' => null, 'icon' => $i('M3 13h8V3H3zM13 21h8V11h-8zM3 21h8v-6H3zM13 3v6h8V3z')],
    ]],
    ['label' => '신고 · 제재', 'items' => [
      // 모든 신고(콘텐츠 · 댓글 · 상담 채팅 · 중고 · 오픈견적 · 회원 · 작가)를 여기서 처리
      ['route' => 'admin.reports', 'label' => '신고함', 'badge' => $b('reportsInbox'), 'icon' => $i('M5 21V4h11l-1 4 4 1H5')],
      // 예약 제한 후보 · 확정 대기 · 작가 취소 누적 후보
      ['route' => 'admin.sanctions', 'label' => '제재 현황', 'badge' => $b('sanctions'), 'icon' => $i('M12 3l8 3v6c0 4.5-3.4 8.2-8 9-4.6-.8-8-4.5-8-9V6zM9 12h6')],
      // 채팅 감지 자동 건(같은 상담 채팅 3회 이상)은 상담 채팅 화면의 감지 탭
      ['route' => 'admin.chats', 'q' => ['tab' => '채팅 감지'], 'label' => '채팅 감지', 'badge' => $b('chatDetect'), 'icon' => $i('M4 5h16v11H9l-5 4zM12 8v3M12 13.5v.01')],
    ]],
    ['label' => '예약 · 견적', 'items' => [
      // 직접 거래 예약 목록(배지 = 작가 응답을 기다리는 변경 요청)
      ['route' => 'admin.direct-bookings', 'label' => '예약', 'badge' => $b('bookingChanges'), 'icon' => $i('M9 11l3 3 8-8M20 12v7H4V5h11')],
      // 노쇼 판정 · 시술 완료 확인(결제 켜면 예약금 반환)
      ['route' => 'admin.booking-checks', 'label' => '예약 확인 건', 'badge' => $b('bookingChecks'), 'icon' => $i('M12 3v18M5 7h14M7 7l-3 7a3 3 0 0 0 6 0zM17 7l-3 7a3 3 0 0 0 6 0zM8 21h8')],
      ['route' => 'admin.payments', 'label' => '결제 예약', 'badge' => null, 'icon' => $i('M3 5h18v16H3zM3 10h18M8 3v4M16 3v4')],
      ['route' => 'admin.cases', 'label' => '노쇼 판정 · 시술 완료 확인', 'badge' => $b('cases'), 'icon' => $i('M12 3v18M5 7h14M7 7l-3 7a3 3 0 0 0 6 0zM17 7l-3 7a3 3 0 0 0 6 0zM8 21h8')],
      ['route' => 'admin.open-quotes', 'label' => '오픈견적', 'badge' => null, 'icon' => $i('M3 11l18-8-8 18-2-8z')],
      ['route' => 'admin.chats', 'label' => '상담 채팅', 'home' => true, 'badge' => null, 'icon' => $i('M4 5h16v11H9l-5 4zM8 10h8M8 13h5')],
    ]],
    ['label' => '회원 · 작가', 'items' => [
      ['route' => 'admin.members', 'label' => '회원', 'badge' => null, 'icon' => $i('M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM2 21c1-4 4-6 7-6s6 2 7 6M17 11a3 3 0 1 0 0-6M22 20c-.6-2.6-2.2-4.2-4-4.8')],
      ['route' => 'admin.artist-review', 'label' => '작가 심사', 'badge' => $b('artistReview'), 'icon' => $i('M12 3l8 3v6c0 4.5-3.4 8.2-8 9-4.6-.8-8-4.5-8-9V6zM8.5 12l2.5 2.5 4.5-5')],
      ['route' => 'admin.inquiries', 'label' => '1:1 문의', 'badge' => $b('inquiries'), 'icon' => $i('M12 21a9 9 0 1 0-8-4.9L3 21l4.9-1A9 9 0 0 0 12 21zM9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6M12 16.5v.01')],
    ]],
    ['label' => '콘텐츠', 'items' => [
      // 숨김 처리 뒤 재검토(작성자 이의) + 신고로 숨겨진 무빙 검수
      ['route' => 'admin.contents', 'label' => '콘텐츠', 'badge' => ((int) ($badges['contents'] ?? 0) + (int) ($badges['videoHeld'] ?? 0)) ?: null, 'icon' => $i('M3 4h18v16H3zM21 17l-5-5-9 8M9 10a2 2 0 1 0 0-.01')],
      // 검토 필요 글(감시어 · 중복). 중고 신고는 신고함
      ['route' => 'admin.used', 'label' => '중고거래', 'badge' => $b('used'), 'icon' => $i('M3 7h18l-2 13H5zM8 7V5a4 4 0 0 1 8 0v2')],
      ['route' => 'admin.features', 'label' => '특집', 'badge' => $b('features'), 'icon' => $i('M4 5h11v14H4zM15 8h5v11h-5M7 9h5M7 13h5')],
      ['route' => 'admin.search-tags', 'label' => '검색 · 태그', 'badge' => null, 'icon' => $i('M10.5 18a7.5 7.5 0 1 0 0-15 7.5 7.5 0 0 0 0 15zM16 16l5 5')],
    ]],
    ['label' => '광고 · 알림', 'items' => [
      // 광고 · 프리미엄 화면의 구획으로 나눠 들어간다(전용 디자인 없는 메뉴는 기존 화면 재사용)
      ['route' => 'admin.ads', 'q' => ['section' => '작가 광고 심사'], 'label' => '광고 심사', 'badge' => $b('adReview'), 'icon' => $i('M4 10v4h3l6 4V6L7 10zM17 9a4 4 0 0 1 0 6')],
      ['route' => 'admin.ads', 'q' => ['section' => '광고 목록'], 'home' => true, 'label' => '광고 관리', 'badge' => null, 'icon' => $i('M4 5h16v14H4zM8 9h8M8 13h8M8 17h4')],
      ['route' => 'admin.ads', 'q' => ['section' => '광고 운영 정책'], 'label' => '광고 설정', 'badge' => null, 'icon' => $i('M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M14 4v4M8 10v4M16 16v4')],
      // 외부 광고: 새 문의 + 입금 확인
      ['route' => 'admin.ad-sales', 'label' => '광고 문의 · 계약', 'badge' => $b('adSales'), 'icon' => $i('M7 3h10l4 4v14H3V3zM7 3v5h10M8 13h8M8 17h5')],
      ['route' => 'admin.push', 'label' => '푸시', 'badge' => null, 'icon' => $i('M6 16V11a6 6 0 1 1 12 0v5l2 2H4zM10 21h4')],
      // 배너 · FAQ 편집 화면이 아직 없어 한 메뉴로 둔다
      ['route' => 'admin.notices', 'label' => '공지 · 배너 · FAQ', 'badge' => null, 'icon' => $i('M4 4h16v16H4zM8 9h8M8 13h8M8 17h5')],
    ]],
    ['label' => '시스템', 'items' => [
      ['route' => 'admin.ai-usage', 'label' => 'AI 사용량', 'badge' => null, 'icon' => $i('M4 20V10M10 20V4M16 20v-7M22 20H2')],
      // 오늘 실패한 AI 생성 · 무빙 변환
      ['route' => 'admin.ai-jobs', 'label' => '작업 상태', 'badge' => ((int) ($badges['aiJobs'] ?? 0) + (int) ($badges['videoFailed'] ?? 0)) ?: null, 'icon' => $i('M12 7v5l3 2M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z')],
      ['route' => 'admin.virtual-models', 'label' => '가상 모델', 'badge' => null, 'icon' => $i('M12 7a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM6 23v-8l-2-5 5-2h6l5 2-2 5v8')],
      ['route' => 'admin.rules', 'label' => '규칙값 · 휴일', 'badge' => null, 'icon' => $i('M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M14 4v4M8 10v4M16 16v4')],
      ['route' => 'admin.app-version', 'label' => '앱 버전', 'badge' => null, 'icon' => $i('M7 2h10v20H7zM11 18h2M12 6v7M9 10l3 3 3-3')],
      // 설정 화면의 구획: 관리자 계정 · 권한(운영 정책 탭 포함) / 감사 로그
      ['route' => 'admin.settings', 'q' => ['section' => '관리자 계정 · 권한'], 'home' => true, 'label' => '관리자', 'badge' => null, 'icon' => $i('M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM4 12h2M18 12h2M12 4v2M12 18v2M6.3 6.3l1.4 1.4M16.3 16.3l1.4 1.4M6.3 17.7l1.4-1.4M16.3 7.7l1.4-1.4')],
      ['route' => 'admin.settings', 'q' => ['section' => '감사 로그'], 'label' => '감사 로그', 'badge' => null, 'icon' => $i('M6 3h9l4 4v14H6zM9 9h6M9 13h6M9 17h4')],
    ]],
  ];
  // 결제를 끈 동안(STARTTOO_PAYMENTS_ENABLED=false) 결제 · 정산 메뉴는 숨긴다(F13). 켜면 다시 보인다
  $paymentOnly = ['admin.payments', 'admin.cases'];
  foreach ($groups as $gi => $g) {
    $groups[$gi]['items'] = array_values(array_filter($g['items'], fn ($m) => \Illuminate\Support\Facades\Route::has($m['route'])
      && (\App\Support\AdminUi::paymentsOn() || !in_array($m['route'], $paymentOnly, true))));
  }
  $groups = array_values(array_filter($groups, fn ($g) => $g['items']));
  // 켜진 메뉴: 같은 경로 + (구획 메뉴면) 쿼리가 맞을 때. 구획 쿼리가 없거나 다른 구획(운영 정책 등)이면 'home' 메뉴가 켜진다
  $isOn = function (array $m) use ($groups) {
    if (!request()->routeIs($m['route']) && !request()->routeIs($m['route'] . '.*')) return false;
    $siblings = collect($groups)->flatMap(fn ($g) => $g['items'])->where('route', $m['route'])->filter(fn ($s) => isset($s['q']));
    if ($siblings->isEmpty()) return true;
    $hit = $siblings->first(fn ($s) => collect($s['q'])->every(fn ($v, $k) => request()->query($k) === $v));
    return $hit ? ($hit['label'] === $m['label']) : !empty($m['home']);
  };
@endphp
<aside style="flex: 1 1 232px; background: #0E0E0F; color: #F2EFEA; padding: 24px 14px; box-sizing: border-box; display: flex; flex-direction: column; gap: 22px">
  <div style="padding: 0 10px; display: flex; flex-direction: column; gap: 4px">
    <span style="font-family: Unbounded, 'Arial Black', sans-serif; font-weight: 800; font-size: 19px; letter-spacing: -0.5px">STARTTOO<span style="color: #FF5A36">.</span></span>
    <span style="font-size: 12px; color: #A19D96">운영 콘솔</span>
  </div>
  <nav aria-label="관리자 메뉴" style="display: flex; flex-direction: column; gap: 14px">
    @foreach ($groups as $g)
      <div style="display: flex; flex-direction: column; gap: 2px">
        @if ($g['label'])
          <span style="padding: 0 12px 4px; font-size: 11px; font-weight: 700; color: #8A867F; letter-spacing: 0.3px">{{ $g['label'] }}</span>
        @endif
        @foreach ($g['items'] as $m)
          @php $on = $isOn($m); @endphp
          <a href="{{ route($m['route'], $m['q'] ?? []) }}" @if ($on) aria-current="page" @endif class="admin-nav" style="height: 38px; padding: 0 12px; border-radius: 10px; display: flex; align-items: center; gap: 10px; font-size: 14px; {{ $on ? 'background: #232326; color: #FFFFFF; font-weight: 700' : 'color: #BDB8B0; font-weight: 500' }}">
            {!! $m['icon'] !!}{{ $m['label'] }}
            @if ($m['badge'])
              <span title="처리 대기" aria-label="처리 대기 {{ $m['badge'] }}건" style="margin-left: auto; min-width: 22px; height: 20px; padding: 0 6px; box-sizing: border-box; border-radius: 10px; background: #FF5A36; color: #0E0E0F; font-size: 11px; font-weight: 700; display: flex; align-items: center; justify-content: center">{{ $m['badge'] > 99 ? '99+' : $m['badge'] }}</span>
            @endif
          </a>
        @endforeach
      </div>
    @endforeach
  </nav>
  <div style="margin-top: auto; padding: 14px 10px 0; border-top: 1px solid #232326; display: flex; align-items: center; gap: 10px">
    <span style="width: 32px; height: 32px; border-radius: 50%; background: #3A3632; flex-shrink: 0"></span>
    <span style="flex: 1; display: flex; flex-direction: column; gap: 1px">
      <span style="font-size: 13px; font-weight: 700">{{ $admin->name }}</span>
      <span style="font-size: 11px; color: #A19D96">{{ app(\App\Services\Starttoo\AdminAccounts::class)->roleLabel($admin->role) }} 권한</span>
    </span>
    <form method="POST" action="{{ route('admin.logout') }}" style="display: contents">
      @csrf
      <button type="submit" aria-label="로그아웃" style="width: 36px; height: 36px; border: 0; background: none; display: flex; align-items: center; justify-content: center; color: #BDB8B0; cursor: pointer"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 4h4v16h-4M10 8l-4 4 4 4M6 12h10"/></svg></button>
    </form>
  </div>
</aside>
