{{--
  STARTTOO 아동 안전 표준(CSAE) — www.starttoo.com/child-safety
  Google Play 「아동 안전 표준」 정책(소셜 카테고리 필수)에 공개하는 안전 표준 · 연락처.
  - 앱 신고 사유 child(아동 · 청소년 안전) · 운영 콘솔 우선 처리와 맞춘다.
  - 담당 연락처는 config('starttoo.privacy.email')(STARTTOO_PRIVACY_EMAIL) — Play Console 연락처와 같게 둔다.
--}}
@php
  $v = fn (string $k) => trim((string) ($p[$k] ?? ''));
  $operator = $v('operator') !== '' ? $v('operator') : 'STARTTOO';
  // 아동 안전 담당 이메일: 개인정보 문의 이메일이 비어 있으면 고객 지원 이메일 — Play 심사에서 「담당자 누락」이 되지 않게 항상 보인다
  $safetyEmail = $v('email') !== '' ? $v('email') : $v('support_email');
@endphp
@extends('starttoo.legal')
@section('title', '아동 안전 표준')
@section('description', 'STARTTOO(스타투)의 아동 성적 학대 · 착취(CSAE) 방지 표준과 신고 방법')
@section('content')
  <div class="card intro">
    <p>{{ $operator }}(이하 「회사」)는 STARTTOO(스타투) 서비스에서 아동 성적 학대 및 착취(CSAE)와 아동 성적 학대 콘텐츠(CSAM)를 어떤 경우에도 허용하지 않습니다. 이 페이지는 회사가 지키는 아동 안전 표준과 신고 · 대응 방법을 안내합니다.</p>
  </div>

  <section class="card">
    <h2>1. 무관용 원칙</h2>
    <ul>
      <li>미성년자를 성적으로 묘사하거나 성적 대상으로 삼는 모든 이미지 · 영상 · 글 · 메시지(AI로 만든 것 포함)를 금지합니다.</li>
      <li>미성년자에 대한 그루밍(성적 목적의 접근 · 유인), 성 착취 · 협박(섹스토션), 인신매매, 미성년자와의 성적 대화를 금지합니다.</li>
      <li>미성년자에게 타투 시술을 권유 · 알선하거나 미성년자 시술 사진을 올리는 행위를 금지합니다.</li>
      <li>위반 콘텐츠는 확인 즉시 지우고, 해당 계정은 영구 이용 정지하며 재가입을 막습니다.</li>
    </ul>
  </section>

  <section class="card">
    <h2>2. 이용 연령</h2>
    <p>서비스는 만 14세 이상만 가입할 수 있습니다. 미성년 회원이 확인되면 보호 조치를 하고, 연령 기준에 맞지 않는 계정은 정지합니다.</p>
  </section>

  <section class="card">
    <h2>3. 앱 안에서 신고하기</h2>
    <ul>
      <li>모든 작품 · 게시물 · 댓글 · 커뮤니티 글 · 리뷰 · 프로필 · 채팅 메시지의 「더보기(…) → 신고하기」에서 <b>「아동 · 청소년 안전」</b>을 골라 신고할 수 있습니다.</li>
      <li>아동 안전 신고는 운영팀이 다른 신고보다 먼저 확인합니다.</li>
      <li>신고한 상대는 함께 차단할 수 있으며, 신고 처리 결과는 「MY → 알림 · 개인정보 설정 → 신고 내역」에서 볼 수 있습니다.</li>
      <li>앱을 쓰지 않는 분도 아래 연락처로 신고할 수 있습니다.</li>
    </ul>
  </section>

  <section class="card">
    <h2>4. 대응 절차</h2>
    <ol>
      <li><b>확인 · 차단</b>: 신고나 운영 점검으로 발견한 콘텐츠를 즉시 비공개로 돌리고 확인합니다.</li>
      <li><b>삭제 · 제재</b>: 위반이면 콘텐츠를 지우고 관련 계정을 영구 정지합니다.</li>
      <li><b>당국 신고</b>: 아동 성착취물 등 범죄가 의심되면 관련 법령에 따라 수사기관(경찰청 사이버수사국 등)과 관계 기관에 신고하고, 수사에 필요한 기록을 보존 · 제공합니다.</li>
      <li><b>재발 방지</b>: 같은 사람이 다른 계정으로 돌아오지 못하도록 조치하고, 운영 기준을 계속 개선합니다.</li>
    </ol>
  </section>

  <section class="card">
    <h2>5. 관련 법령 준수</h2>
    <p>회사는 「아동 · 청소년의 성보호에 관한 법률」, 「정보통신망 이용촉진 및 정보보호 등에 관한 법률」 등 대한민국 법령과 서비스를 제공하는 국가의 아동 안전 관련 법규를 지킵니다.</p>
  </section>

  <section class="card">
    <h2>6. 아동 안전 담당 연락처</h2>
    <p>아동 안전 관련 신고 · 문의, 회사의 CSAM 방지 관행에 관한 문의는 아래로 연락해 주세요.</p>
    <dl class="contact">
      <dt>담당</dt><dd>{!! $v('officer') !== '' ? e($v('officer')) : '<span class="todo">등록 전</span>' !!}</dd>
      <dt>이메일</dt><dd>@if ($safetyEmail !== '')<a href="mailto:{{ $safetyEmail }}" style="color: var(--text)">{{ $safetyEmail }}</a>@else<span class="todo">등록 전</span>@endif</dd>
      <dt>앱</dt><dd>MY → 1:1 문의</dd>
    </dl>
    <p class="note" style="margin-top: 10px">급한 위험이 있으면 먼저 112(경찰) 또는 경찰청 사이버수사국(ecrm.police.go.kr), 여성긴급전화 1366에 신고해 주세요.</p>
  </section>
@endsection
