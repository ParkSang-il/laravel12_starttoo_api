{{--
  STARTTOO 고객 지원 — www.starttoo.com/support
  App Store Connect 「지원 URL」 · Play Console 연락처 웹사이트에 등록한다.
  문의 이메일은 config('starttoo.privacy.support_email')(STARTTOO_SUPPORT_EMAIL).
--}}
@php
  $v = fn (string $k) => trim((string) ($p[$k] ?? ''));
  $email = $v('support_email');
@endphp
@extends('starttoo.legal')
@section('title', '고객 지원')
@section('description', 'STARTTOO(스타투) 이용 문의 · 자주 묻는 질문 · 신고 및 계정 삭제 안내')
@section('content')
  <div class="card intro">
    <p>STARTTOO(스타투)는 타투 작품과 도안을 둘러보고, AI로 내 몸에 미리 입혀보고, 작가와 상담 · 예약까지 할 수 있는 앱입니다. 이용 중 궁금한 점이나 불편한 점이 있으면 아래로 문의해 주세요.</p>
  </div>

  <section class="card">
    <h2>문의하기</h2>
    <dl class="contact">
      <dt>이메일</dt><dd>@if ($email !== '')<a href="mailto:{{ $email }}" style="color: var(--text)"><b>{{ $email }}</b></a>@else<span class="todo">등록 전</span>@endif</dd>
      <dt>앱</dt><dd>MY → 1:1 문의</dd>
    </dl>
    <p class="note" style="margin-top: 10px">이메일로 문의할 때는 가입한 계정(닉네임), 사용 기기(iPhone · Android), 문제가 생긴 화면을 함께 알려 주시면 더 빨리 도와드릴 수 있어요.</p>
  </section>

  <section class="card">
    <h2>자주 묻는 질문</h2>

    <h3>AI 가상 피팅은 어떻게 쓰나요?</h3>
    <p>피드나 도안 상세에서 「내 몸에 입혀보기」를 누르고 부위를 고르면 AI가 합성한 이미지를 보여 줍니다. 결과는 「MY → 가상 피팅 · 보관함」에 저장되며, 하루 이용 횟수에 제한이 있어요.</p>

    <h3>작가에게 상담 · 예약은 어떻게 하나요?</h3>
    <p>작가 프로필이나 도안 상세에서 상담을 시작하면 채팅으로 요청서와 견적을 주고받을 수 있어요. 원하는 날짜로 예약을 신청하고 작가가 확정하면 예약이 완료됩니다. 진행 상황은 「MY → 내 예약 · 상담 내역」에서 볼 수 있어요.</p>

    <h3>시술 비용 결제나 환불은 어떻게 되나요?</h3>
    <p>시술 비용과 예약금, 환불 조건은 각 작가(상점)가 정하고 직접 안내합니다. 분쟁이 생기면 채팅 내용을 남겨 두고 1:1 문의로 알려 주세요.</p>

    <h3>작가(아티스트)로 활동하고 싶어요.</h3>
    <p>앱에서 아티스트 전환을 신청하면 운영팀이 심사 후 인증합니다. 승인되면 스튜디오에서 포트폴리오 · 도안 · 예약 · 상담을 관리할 수 있어요.</p>

    <h3>알림이 오지 않아요.</h3>
    <p>휴대폰 설정에서 STARTTOO 알림이 켜져 있는지, 앱의 「MY → 알림 · 개인정보 설정」에서 원하는 알림이 켜져 있는지 확인해 주세요.</p>
  </section>

  <section class="card">
    <h2>신고 · 차단</h2>
    <ul>
      <li>작품 · 게시물 · 댓글 · 리뷰 · 프로필 · 채팅 메시지의 「더보기(…) → 신고하기」로 신고할 수 있습니다.</li>
      <li>신고한 상대는 함께 차단할 수 있고, 차단 목록과 신고 처리 결과는 「MY → 알림 · 개인정보 설정」의 「차단한 사용자」 · 「신고 내역」에서 확인할 수 있어요.</li>
      <li>아동 · 청소년 안전 관련 신고는 <a href="{{ url('child-safety') }}" style="color: var(--text)">아동 안전 표준</a>을 참고해 주세요.</li>
    </ul>
  </section>

  <section class="card">
    <h2>계정 삭제(회원 탈퇴)</h2>
    <ol>
      <li>앱에서 「MY → 알림 · 개인정보 설정 → 회원 탈퇴」를 누릅니다.</li>
      <li>안내를 확인하고 「탈퇴하기」를 누르면 계정이 삭제됩니다.</li>
    </ol>
    <p class="note">부정 이용 방지와 분쟁 대응을 위해 일부 정보는 탈퇴 후 {{ (int) ($p['withdrawn_keep_days'] ?? 30) }}일 동안 보관한 뒤 파기합니다. 자세한 내용은 개인정보 처리방침을 확인해 주세요. 앱에 접속할 수 없다면 위 이메일로 탈퇴를 요청할 수 있어요.</p>
  </section>
@endsection
