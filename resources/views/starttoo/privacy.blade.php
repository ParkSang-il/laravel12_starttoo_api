{{--
  STARTTOO 개인정보 처리방침 (www.starttoo.com/privacy)
  - 운영자 · 보호책임자 · 연락처 · 시행일은 config('starttoo.privacy')(.env STARTTOO_PRIVACY_*)에서 채운다.
  - 처리 항목 · 위탁 · 국외 이전은 2026-12-01 기준 서버 · 앱 코드의 실제 처리 내역으로 작성했다. 기능이 바뀌면 함께 고친다.
  - 참고: 개인정보보호위원회 「개인정보 처리방침 작성지침」. 법률 검토를 대신하지 않는다.
--}}
@php
  $v = fn (string $k) => trim((string) ($p[$k] ?? ''));
  $or = fn (string $k) => $v($k) !== '' ? e($v($k)) : '<span class="todo">등록 전</span>';
  $operator = $v('operator') !== '' ? $v('operator') : 'STARTTOO';
  $effective = \Illuminate\Support\Carbon::parse($v('effective') ?: '2026-12-01');
  $keep = (int) ($p['withdrawn_keep_days'] ?? 30);
  $missing = collect(['operator', 'officer', 'email'])->contains(fn ($k) => $v($k) === '');
@endphp
<!doctype html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>개인정보 처리방침 · STARTTOO</title>
<meta name="description" content="STARTTOO(스타투) 앱 · 웹 서비스의 개인정보 처리방침">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Noto+Sans+KR:wght@400;500;700;900&display=swap">
<style>
  :root { color-scheme: light; --bg: #F4F2EE; --card: #FFFFFF; --text: #141413; --sub: #55524C; --muted: #77736B; --line: #E4E0D8; --accent: #FF5A36; }
  * { box-sizing: border-box; }
  body { margin: 0; background: var(--bg); color: var(--text); font: 15px/1.75 'Noto Sans KR', system-ui, -apple-system, sans-serif; word-break: keep-all; overflow-wrap: anywhere; }
  .wrap { max-width: 860px; margin: 0 auto; padding: 32px 20px 64px; }
  header { display: flex; flex-direction: column; gap: 6px; margin-bottom: 24px; }
  .brand { font-weight: 900; letter-spacing: 1px; font-size: 13px; color: var(--accent); }
  h1 { margin: 0; font-size: 28px; font-weight: 900; letter-spacing: -0.5px; line-height: 1.3; }
  .meta { color: var(--muted); font-size: 13px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 16px; padding: 22px 22px; margin-bottom: 14px; }
  .intro { font-size: 14px; color: var(--sub); }
  nav.toc ol { margin: 0; padding-left: 20px; columns: 2; column-gap: 24px; font-size: 14px; }
  nav.toc a { color: var(--text); text-decoration: none; }
  nav.toc a:hover { text-decoration: underline; }
  h2 { margin: 0 0 10px; font-size: 18px; font-weight: 900; scroll-margin-top: 16px; }
  h3 { margin: 16px 0 6px; font-size: 15px; font-weight: 700; }
  p { margin: 0 0 8px; }
  ul, ol { margin: 0 0 8px; padding-left: 20px; }
  li { margin: 2px 0; }
  .tbl { overflow-x: auto; margin: 8px 0 4px; }
  table { width: 100%; min-width: 560px; border-collapse: collapse; font-size: 13.5px; line-height: 1.6; }
  th, td { border: 1px solid var(--line); padding: 8px 10px; vertical-align: top; text-align: left; }
  th { background: #F8F6F2; font-weight: 700; white-space: nowrap; }
  .note { font-size: 13px; color: var(--muted); }
  .todo { display: inline-block; padding: 0 6px; border-radius: 6px; background: #FFF1D6; color: #8A5A00; font-size: 12px; font-weight: 700; }
  .warn { background: #FFF7E6; border-color: #F1DDB0; color: #6B4E12; font-size: 13px; }
  dl.contact { display: grid; grid-template-columns: max-content 1fr; gap: 4px 16px; margin: 0; font-size: 14px; }
  dl.contact dt { color: var(--muted); }
  dl.contact dd { margin: 0; }
  footer { margin-top: 28px; color: var(--muted); font-size: 12px; text-align: center; }
  @media (max-width: 560px) { h1 { font-size: 23px; } nav.toc ol { columns: 1; } .card { padding: 18px 16px; } }
</style>
</head>
<body>
<div class="wrap">
  <header>
    <span class="brand">STARTTOO</span>
    <h1>개인정보 처리방침</h1>
    <span class="meta">시행일 {{ $effective->format('Y년 n월 j일') }}</span>
  </header>

  @if ($missing)
    <div class="card warn" role="note">운영자 · 개인정보 보호책임자 정보가 아직 등록되지 않았어요. 문의는 앱 「설정 → 고객센터」로 남겨 주세요.</div>
  @endif

  <div class="card intro">
    <p>{{ $operator }}(이하 「회사」)는 타투 작가와 고객을 잇는 서비스 STARTTOO(스타투) 앱과 웹(이하 「서비스」)을 운영하며, 「개인정보 보호법」 등 관련 법령에 따라 이용자의 개인정보를 보호하고 관련 고충을 신속하게 처리하기 위해 다음과 같이 개인정보 처리방침을 정합니다.</p>
    <p class="note">이 방침은 서비스 안에서 처리하는 개인정보에 적용됩니다. 서비스에서 연결된 다른 사이트(광고주 사이트, 앱스토어 등)는 각 사이트의 방침을 따릅니다.</p>
  </div>

  <nav class="card toc" aria-label="목차">
    <ol>
      <li><a href="#purpose">처리 목적</a></li>
      <li><a href="#items">처리 항목</a></li>
      <li><a href="#period">보유 · 이용 기간</a></li>
      <li><a href="#destroy">파기 절차 · 방법</a></li>
      <li><a href="#provide">제3자 제공</a></li>
      <li><a href="#outsource">처리 위탁</a></li>
      <li><a href="#abroad">국외 이전</a></li>
      <li><a href="#rights">정보주체의 권리 · 행사 방법</a></li>
      <li><a href="#child">만 14세 미만 아동</a></li>
      <li><a href="#auto">자동 수집 장치</a></li>
      <li><a href="#location">위치정보</a></li>
      <li><a href="#safety">안전성 확보 조치</a></li>
      <li><a href="#officer">개인정보 보호책임자</a></li>
      <li><a href="#remedy">권익 침해 구제 방법</a></li>
      <li><a href="#change">방침의 변경</a></li>
    </ol>
  </nav>

  <section class="card" id="purpose">
    <h2>1. 개인정보의 처리 목적</h2>
    <p>회사는 다음 목적을 위해 개인정보를 처리하며, 목적이 바뀌면 법령에 따라 별도 동의를 받는 등 필요한 조치를 합니다.</p>
    <ul>
      <li><b>회원 가입 · 관리</b>: 소셜 계정으로 본인 식별, 로그인 유지, 약관 동의 기록, 부정 이용 방지, 탈퇴 처리</li>
      <li><b>서비스 제공</b>: 작품 · 도안 · 게시물 · 무빙(동영상) · 커뮤니티 글 · 댓글 · 리뷰 게시, 팔로우 · 저장, 작가 검색 · 추천, 지역별 작가 찾기</li>
      <li><b>상담 · 예약</b>: 고객과 작가의 상담 채팅, 사진 · 도안 전달, 예약 일정 조율 · 확정 · 변경 · 취소, 리마인더 안내</li>
      <li><b>작가 회원</b>: 작가 신청 심사, 상점(작업실) 정보 공개, 작가 광고 · 특집 섭외 진행</li>
      <li><b>AI 가상 피팅</b>: 사진 위에 도안을 배치해 실제 시술처럼 합성, 도안 추출 · 필러 · 커버업 미리보기</li>
      <li><b>알림</b>: 상담 · 예약 · 댓글 · 팔로우 등 서비스 알림, 동의한 경우 이벤트 · 혜택 알림</li>
      <li><b>안전 · 운영</b>: 신고 처리, 이용 제재, 차단, 고객 문의 응대, 서비스 오류 분석 · 개선, 통계</li>
      <li><b>광고</b>: 앱 안 광고 노출 · 성과 집계, 광고 문의 · 견적 · 계약 · 입금 확인 · 성과 보고(광고주)</li>
    </ul>
  </section>

  <section class="card" id="items">
    <h2>2. 처리하는 개인정보 항목</h2>
    <div class="tbl"><table>
      <thead><tr><th>구분</th><th>항목</th><th>수집 방법</th></tr></thead>
      <tbody>
        <tr><td>회원 가입 · 로그인(필수)</td><td>소셜 로그인 제공자(Google · Apple · 카카오 · 네이버)와 제공자가 주는 회원 식별값, 서비스 회원 번호, 로그인 세션 정보, 약관 동의 내역(문서 · 버전 · 동의 여부 · 시각)<br><span class="note">소셜 계정의 비밀번호는 받지 않습니다.</span></td><td>가입 · 로그인 시 앱</td></tr>
        <tr><td>프로필(필수 · 선택)</td><td>닉네임(필수), 프로필 사진 · 소개 · 관심 스타일 · 지역(선택)</td><td>회원 입력</td></tr>
        <tr><td>작가 회원(필수)</td><td>작가 신청 정보(활동명, 작업실 이름 · 지역 · 주소, 포트폴리오 링크, 작업 사진), 심사에 필요한 자료, 상점 운영 정보(영업시간, 상담 · 예약 설정, 가격 정보)</td><td>작가 신청 · 상점 설정</td></tr>
        <tr><td>본인인증(해당 시)</td><td>이름, 휴대폰 번호, 생년월일, 인증 결과<br><span class="note">본인인증을 쓰는 기능에서만 처리하며 암호화해 보관합니다.</span></td><td>본인인증 기관 결과</td></tr>
        <tr><td>게시 · 활동</td><td>작품 · 도안 · 게시물 · 무빙(사진 · 영상 · 글 · 태그), 커뮤니티 글 · 댓글, 리뷰 · 평점, 좋아요 · 저장 · 팔로우 · 차단 · 신고 기록</td><td>회원 입력 · 이용 과정</td></tr>
        <tr><td>상담 · 예약</td><td>상담 내용(메시지 · 사진 · 도안), 원하는 부위 · 크기 · 일정, 예약 일시 · 상태 · 변경 · 취소 사유</td><td>회원 입력</td></tr>
        <tr><td>AI 가상 피팅</td><td>피팅에 쓴 사진(신체 일부가 나올 수 있음), 도안 배치 정보(위치 · 크기 · 각도 · 농도), 합성 결과 이미지</td><td>회원이 사진 선택 · 촬영</td></tr>
        <tr><td>위치(선택)</td><td>기기 위치(현재 위치 기준 작가 찾기를 쓸 때)</td><td>기기 위치 권한 허용 시</td></tr>
        <tr><td>탈퇴</td><td>탈퇴 사유 · 남긴 의견</td><td>탈퇴 시 회원 입력</td></tr>
        <tr><td>광고 문의 · 계약(광고주)</td><td>회사명, 담당자 이름, 이메일, 연락처, 업종, 원하는 광고 자리 · 기간 · 예산, 연결 주소, 광고 소재 파일, 사업자등록증, 입금자명 · 입금 정보, 접속 IP</td><td>광고 문의 웹 · 이메일</td></tr>
        <tr><td>자동 생성 · 수집</td><td>기기 정보(운영체제 · 앱 버전 · 기기 모델), 푸시 알림 토큰, 접속 기록 · IP 주소, 서비스 이용 기록(본 화면 · 머문 시간 · 검색어), 오류 기록, 광고 식별자(기기에서 허용한 경우)</td><td>앱 · 웹 이용 중 자동</td></tr>
      </tbody>
    </table></div>
  </section>

  <section class="card" id="period">
    <h2>3. 개인정보의 보유 · 이용 기간</h2>
    <p>회사는 처리 목적을 이루면 개인정보를 지체 없이 파기합니다. 다만 아래 기간 동안은 보관합니다.</p>
    <div class="tbl"><table>
      <thead><tr><th>항목</th><th>보유 기간</th></tr></thead>
      <tbody>
        <tr><td>회원 정보 · 게시 · 활동 기록</td><td>회원 탈퇴 시까지. 탈퇴하면 로그인 · 알림 · 추천 기록을 바로 지우고 작품을 비공개로 바꾸며, 나머지 정보는 부정 이용 · 분쟁 대응을 위해 탈퇴일로부터 {{ $keep }}일 보관한 뒤 파기</td></tr>
        <tr><td>로그인 세션</td><td>마지막 이용 후 30일 또는 로그인 후 90일 중 먼저 오는 날까지</td></tr>
        <tr><td>홈 추천용 이용 기록</td><td>90일(본 카드 기록은 30일)</td></tr>
        <tr><td>검색 기록</td><td>30일</td></tr>
        <tr><td>무빙 원본 영상</td><td>변환 후 {{ (int) config('starttoo.video_source_keep_days', 30) }}일(재생용 파일은 게시물을 지울 때까지)</td></tr>
        <tr><td>상담 · 예약 · 리뷰</td><td>상대 회원과 함께 쓰는 기록이므로 양쪽 회원의 탈퇴 또는 삭제 요청 시까지(분쟁 대응 기간 포함)</td></tr>
        <tr><td>광고 문의 · 계약 · 입금 기록</td><td>계약 · 청약철회 · 대금 결제 기록 5년, 소비자 불만 · 분쟁 처리 기록 3년(「전자상거래 등에서의 소비자보호에 관한 법률」)</td></tr>
        <tr><td>접속 기록</td><td>3개월(「통신비밀보호법」)</td></tr>
      </tbody>
    </table></div>
    <p class="note">법령이 정한 보관 의무가 있으면 그 기간 동안 다른 정보와 분리해 보관합니다.</p>
  </section>

  <section class="card" id="destroy">
    <h2>4. 개인정보의 파기 절차 · 방법</h2>
    <ul>
      <li><b>절차</b>: 보유 기간이 지났거나 처리 목적을 이룬 개인정보는 파기 대상을 정해 지체 없이 파기합니다. 법령에 따라 보관해야 하는 정보는 별도로 옮겨 그 기간 동안만 보관합니다.</li>
      <li><b>방법</b>: 전자 파일은 복구할 수 없는 방법으로 지우고, 종이 문서는 분쇄하거나 소각합니다.</li>
    </ul>
  </section>

  <section class="card" id="provide">
    <h2>5. 개인정보의 제3자 제공</h2>
    <p>회사는 이용자의 개인정보를 처리 목적 범위 안에서만 쓰며, 이용자의 동의 · 법률의 특별한 규정 등 「개인정보 보호법」 제17조 · 제18조에 해당하는 경우에만 제3자에게 제공합니다.</p>
    <ul>
      <li><b>회원 사이 공개</b>: 상담 · 예약을 요청하면 요청 내용(닉네임 · 프로필 사진 · 상담 메시지 · 사진 · 원하는 일정)이 상대 작가에게 보이고, 작가의 상점 정보는 고객에게 보입니다. 이는 이용자가 직접 요청한 서비스 제공 과정입니다.</li>
      <li><b>법령에 따른 요청</b>: 수사기관 등이 법령에 정한 절차로 요청하는 경우 필요한 범위에서 제공할 수 있습니다.</li>
    </ul>
  </section>

  <section class="card" id="outsource">
    <h2>6. 개인정보 처리 위탁</h2>
    <p>회사는 원활한 서비스 제공을 위해 아래와 같이 개인정보 처리 업무를 위탁하고, 계약 등으로 위탁 업무 수행 목적 외 처리 금지, 안전성 확보, 재위탁 제한 등을 정하고 관리 · 감독합니다.</p>
    <div class="tbl"><table>
      <thead><tr><th>수탁자</th><th>위탁 업무</th></tr></thead>
      <tbody>
        <tr><td>네이버클라우드㈜</td><td>사진 · 영상 저장 및 전송(Object Storage · CDN)</td></tr>
        <tr><td>Google LLC</td><td>앱 푸시 알림 발송(Firebase Cloud Messaging), 앱 오류 · 이용 통계 분석(Firebase Crashlytics · Analytics), AI 이미지 합성(Gemini API), 앱 광고 노출(AdMob)</td></tr>
        <tr><td>Apple Inc.</td><td>iOS 푸시 알림 전달(APNs), Apple 로그인</td></tr>
        <tr><td>Cloudflare, Inc.</td><td>웹 접속 전달 · 보안(웹사이트 · 공유 링크)</td></tr>
        <tr><td>㈜카카오</td><td>카카오 로그인, 지도 표시</td></tr>
        <tr><td>네이버㈜</td><td>네이버 로그인</td></tr>
      </tbody>
    </table></div>
    <p class="note">수탁자나 위탁 업무가 바뀌면 이 방침으로 알립니다.</p>
  </section>

  <section class="card" id="abroad">
    <h2>7. 개인정보의 국외 이전</h2>
    <p>회사는 아래 서비스를 이용하는 과정에서 개인정보를 국외로 이전(보관 · 처리)합니다. 이전을 원하지 않으면 해당 기능(AI 가상 피팅, 알림 등)을 쓰지 않거나 기기 설정에서 끌 수 있으며, 이 경우 그 기능을 이용할 수 없습니다.</p>
    <div class="tbl"><table>
      <thead><tr><th>이전받는 자(연락처)</th><th>이전 국가</th><th>이전 항목</th><th>이전 목적 · 시기 · 방법</th><th>보유 기간</th></tr></thead>
      <tbody>
        <tr><td>Google LLC<br><span class="note">googlekrsupport@google.com</span></td><td>미국 등 Google 데이터센터 소재국</td><td>AI 피팅에 쓴 사진 · 도안 이미지</td><td>AI 가상 피팅 · 도안 추출 · 필러 · 커버업을 요청할 때 네트워크로 전송</td><td>처리 목적 달성 시까지(Google API 약관에 따름)</td></tr>
        <tr><td>Google LLC</td><td>미국 등</td><td>푸시 토큰, 기기 정보, 앱 이용 · 오류 기록, 광고 식별자</td><td>알림 발송 · 오류 분석 · 통계 · 광고 노출을 위해 앱 이용 중 수시로 전송</td><td>회원 탈퇴 또는 위탁 계약 종료 시까지</td></tr>
        <tr><td>Apple Inc.</td><td>미국</td><td>푸시 토큰, Apple 로그인 식별값</td><td>iOS 알림 발송 · Apple 로그인 시 전송</td><td>회원 탈퇴 또는 위탁 계약 종료 시까지</td></tr>
        <tr><td>Cloudflare, Inc.</td><td>미국 등 Cloudflare 데이터센터 소재국</td><td>접속 IP, 요청 정보</td><td>웹 접속 시 전달 · 보안 처리</td><td>처리 후 Cloudflare 정책에 따름</td></tr>
      </tbody>
    </table></div>
  </section>

  <section class="card" id="rights">
    <h2>8. 정보주체의 권리 · 의무 및 행사 방법</h2>
    <ul>
      <li>이용자는 언제든지 개인정보 열람 · 정정 · 삭제 · 처리 정지를 요구하고 동의를 철회할 수 있습니다.</li>
      <li>앱에서 직접: 프로필 수정(내 정보 → 프로필 편집), 게시물 · 댓글 삭제, 알림 · 혜택 수신 설정(설정 → 알림 · 개인정보), 회원 탈퇴(설정 → 회원 탈퇴)</li>
      <li>그 밖의 요청은 아래 개인정보 보호책임자에게 이메일로 보내 주시면 지체 없이 조치합니다. 대리인을 통해서도 요청할 수 있으며, 이때는 위임장을 내야 합니다.</li>
      <li>다른 법령에서 수집 대상으로 정한 정보는 삭제를 요구할 수 없고, 법령에 따라 열람 · 처리 정지가 제한될 수 있습니다.</li>
      <li>이용자는 자신이나 다른 사람의 개인정보를 정확하게 입력하고, 타인의 정보를 도용하거나 다른 회원의 사진 · 개인정보를 무단으로 게시해서는 안 됩니다.</li>
    </ul>
  </section>

  <section class="card" id="child">
    <h2>9. 만 14세 미만 아동의 개인정보</h2>
    <p>서비스는 만 14세 이상만 가입할 수 있으며, 만 14세 미만 아동의 개인정보를 수집하지 않습니다. 만 14세 미만으로 확인되면 해당 계정의 개인정보를 지체 없이 파기합니다.</p>
  </section>

  <section class="card" id="auto">
    <h2>10. 개인정보 자동 수집 장치의 설치 · 운영 및 거부</h2>
    <ul>
      <li><b>앱</b>: 서비스 개선과 오류 분석을 위해 Firebase Analytics · Crashlytics가 이용 기록 · 오류 기록을 수집합니다. 광고 노출을 위해 AdMob이 광고 식별자를 쓸 수 있습니다. 기기 설정에서 광고 식별자 재설정 · 맞춤 광고 제한(Android: 설정 → Google → 광고, iOS: 설정 → 개인정보 보호 및 보안 → 추적)을 할 수 있습니다.</li>
      <li><b>웹</b>: 광고 문의 웹 등은 로그인 유지와 보안을 위해 쿠키를 씁니다. 브라우저 설정에서 쿠키를 거부할 수 있으나, 이 경우 로그인이 필요한 기능을 이용할 수 없습니다.</li>
    </ul>
  </section>

  <section class="card" id="location">
    <h2>11. 위치정보의 처리</h2>
    <p>이용자가 기기 위치 권한을 허용하고 현재 위치로 작가 찾기를 쓸 때에만 기기 위치를 이용해 가까운 작가를 보여 줍니다. 위치정보 처리는 별도의 「위치기반 서비스 이용약관」을 따르며, 기기 설정에서 위치 권한을 언제든지 끌 수 있습니다.</p>
  </section>

  <section class="card" id="safety">
    <h2>12. 개인정보의 안전성 확보 조치</h2>
    <ul>
      <li><b>관리적 조치</b>: 개인정보 취급자 최소화, 운영자 권한 등급 관리, 정기 점검</li>
      <li><b>기술적 조치</b>: 전송 구간 암호화(HTTPS), 로그인 세션 토큰은 해시로만 저장, 본인인증 정보 암호화 보관, 운영 콘솔 접근 통제(권한 · 접속 IP 제한 · 자동 로그아웃) 및 처리 기록 보관, 보안 업데이트 적용</li>
      <li><b>물리적 조치</b>: 클라우드 데이터센터의 출입 통제 등 수탁자의 물리 보안</li>
    </ul>
  </section>

  <section class="card" id="officer">
    <h2>13. 개인정보 보호책임자 및 고충 처리</h2>
    <p>회사는 개인정보 처리에 관한 업무를 총괄하고 이용자의 불만 처리 · 피해 구제를 위해 아래와 같이 개인정보 보호책임자를 지정합니다.</p>
    <dl class="contact">
      <dt>개인정보처리자</dt><dd>{!! $or('operator') !!}@if ($v('ceo') !== '') (대표 {{ $v('ceo') }})@endif</dd>
      <dt>주소</dt><dd>{!! $or('address') !!}</dd>
      <dt>보호책임자</dt><dd>{!! $or('officer') !!}</dd>
      <dt>이메일</dt><dd>@if ($v('email') !== '')<a href="mailto:{{ $v('email') }}" style="color: var(--text)">{{ $v('email') }}</a>@else<span class="todo">등록 전</span>@endif</dd>
      @if ($v('phone') !== '')<dt>전화</dt><dd>{{ $v('phone') }}</dd>@endif
    </dl>
  </section>

  <section class="card" id="remedy">
    <h2>14. 권익 침해 구제 방법</h2>
    <p>개인정보 침해에 대한 신고 · 상담이 필요하면 아래 기관에 문의할 수 있습니다.</p>
    <ul>
      <li>개인정보 침해신고센터(한국인터넷진흥원): 국번 없이 118, privacy.kisa.or.kr</li>
      <li>개인정보 분쟁조정위원회: 1833-6972, www.kopico.go.kr</li>
      <li>대검찰청 사이버수사과: 국번 없이 1301, www.spo.go.kr</li>
      <li>경찰청 사이버수사국: 국번 없이 182, ecrm.police.go.kr</li>
    </ul>
    <p class="note">열람 · 정정 · 삭제 · 처리 정지 요구에 대한 회사의 처분으로 권리가 침해된 경우 「행정심판법」에 따라 행정심판을 청구할 수 있습니다(중앙행정심판위원회 110, www.simpan.go.kr).</p>
  </section>

  <section class="card" id="change">
    <h2>15. 개인정보 처리방침의 변경</h2>
    <p>이 방침은 {{ $effective->format('Y년 n월 j일') }}부터 적용됩니다. 내용이 추가 · 삭제 · 수정되면 시행 7일 전(이용자 권리에 중요한 변경은 30일 전)부터 앱 공지사항 또는 이 페이지로 알립니다.</p>
  </section>

  <footer>© {{ now()->year }} STARTTOO</footer>
</div>
</body>
</html>
