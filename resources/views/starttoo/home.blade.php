{{--
  STARTTOO 소개(마케팅) 페이지 — www.starttoo.com/
  App Store Connect 「마케팅 URL」. 화면 이미지는 public/site/*.jpg(스토어 스크린샷을 줄인 것).
  앱 받기 버튼은 config('starttoo.app_store_url' · 'play_store_url')가 있으면 링크, 없으면 「출시 예정」.
--}}
@php
  $ios = trim((string) config('starttoo.app_store_url'));
  $android = trim((string) config('starttoo.play_store_url'));
  $email = trim((string) config('starttoo.privacy.support_email'));
  $img = fn (string $f) => asset('site/'.$f.'.jpg');
  $features = [
    ['01_home_feed', 'FEED', '마음에 드는 타투,<br>여기서 발견하세요', '작가들의 최신 작업과 도안을 한 피드에서 둘러보세요. 팔로우한 작가의 새 작품도 놓치지 않아요.'],
    ['02_fitting', 'AI FITTING', '내 몸에<br>미리 입혀보세요', '도안을 고르고 부위만 정하면 AI가 합성해 보여줘요. 시술 전에 크기와 위치를 미리 가늠해 보세요.'],
    ['05_design_detail', 'DESIGN', '한정 도안,<br>바로 예약 상담', '한 번 작업되면 다시 판매되지 않는 도안. 마음에 들면 바로 작가에게 상담을 요청하세요.'],
    ['06_chat_quote', 'CHAT', '상담부터 견적까지<br>채팅 하나로', '요청서와 견적서가 대화 속에 정리돼요. 사진을 주고받으며 원하는 디자인을 맞춰 가세요.'],
    ['07_booking', 'BOOKING', '원하는 날짜로<br>간편하게 예약', '가능한 날짜를 골라 신청하면, 작가가 확정하는 순간 예약이 완료돼요.'],
    ['09_feature', 'FEATURE', '스타투가 소개하는<br>이달의 작가', '작업실 이야기와 대표 작품을 특집으로 만나보세요.'],
  ];
  // 「모든 기능」 목록(그룹 → [이름, 설명])
  $allFeatures = [
    '둘러보기' => [
      ['추천 피드', '취향에 맞는 작품 · 도안 · 게시물을 추천 순서로 보여줘요.'],
      ['팔로잉 피드', '팔로우한 작가와 회원의 새 글을 최신순으로 모아 봐요.'],
      ['무빙', '시술 과정과 작업 일상을 세로 영상으로 넘겨 봐요. 길게 누르면 2배속.'],
      ['특집', '스타투가 고른 작가 인터뷰와 작업실 이야기를 읽어요.'],
      ['커뮤니티', '타투 후기 · 관리법 · 질문을 게시판에서 나눠요.'],
      ['저장 · 좋아요 · 댓글', '마음에 드는 작품을 저장하고, 좋아요와 댓글로 반응해요.'],
    ],
    '찾기' => [
      ['통합 검색', '작품 · 도안 · 작가 · 상점을 한 번에 검색해요.'],
      ['스타일 · 지역 · 예산 필터', '블랙워크, 레터링처럼 스타일별로, 내 동네 작가를, 예산에 맞게 골라요.'],
      ['인기 · 지역별 작가', '지금 많이 찾는 작품과 지역별 작가를 모아 보여줘요.'],
      ['작가 상점', '인증 작가의 포트폴리오 · 예약 가능 도안 · 소식 · 정보 · 리뷰를 한곳에서 봐요.'],
    ],
    'AI 피팅 · 도구' => [
      ['AI 가상 피팅', '도안을 고르고 부위를 정하면 AI가 내 몸에 합성해 보여줘요.'],
      ['내 사진 · 가상 모델', '내 사진으로 해 보거나, 사진이 부담되면 AI 가상 모델로 미리 봐요.'],
      ['피팅 보관함', '만든 결과를 보관하고 작가 상담 때 바로 보여줄 수 있어요.'],
      ['도안 추출', '시술된 타투 사진을 깨끗한 라인 도안으로 바꿔요.'],
      ['타투 필러', '타투 사이 빈 공간을 채울 배경 도안을 3가지로 만들어요.'],
      ['커버업', '기존 타투 위에 새 도안을 덮어보고, 가능성도 진단해요.'],
    ],
    '상담 · 예약' => [
      ['1:1 상담 채팅', '작가와 사진을 주고받으며 원하는 디자인을 맞춰 가요.'],
      ['요청서 · 견적서', '부위 · 크기 · 스타일을 담은 요청서를 보내고, 견적서를 대화 안에서 받아요.'],
      ['예약 · 일정 변경', '견적을 받은 뒤 원하는 날짜로 예약을 신청하고, 필요하면 변경을 요청해요.'],
      ['리뷰', '시술을 마친 뒤 사진과 함께 리뷰를 남기고 다른 사람의 리뷰를 참고해요.'],
    ],
    '안심하고 쓰기' => [
      ['인증 아티스트', '운영팀 심사를 통과한 작가만 작품 · 도안을 올리고 예약을 받아요.'],
      ['신고 · 차단', '불편한 글과 회원은 신고하고 차단해요. 처리 결과도 알려드려요.'],
      ['알림', '댓글 · 상담 · 예약 · 문의 답변을 알림으로 바로 받아요.'],
      ['공지 · 1:1 문의', '서비스 소식을 확인하고, 궁금한 점은 앱에서 바로 문의해요.'],
    ],
  ];
@endphp
<!doctype html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>STARTTOO · 타투 보고, 입혀보고, 예약까지</title>
<meta name="description" content="타투 소셜 피드 · AI 가상 피팅 · 작가 상담 예약. 마음에 드는 타투를 발견하고, 내 몸에 미리 입혀보고, 인증 작가에게 바로 예약하세요.">
<meta property="og:title" content="STARTTOO · 타투 보고, 입혀보고, 예약까지">
<meta property="og:description" content="타투 소셜 피드 · AI 가상 피팅 · 작가 상담 예약">
<meta property="og:image" content="{{ $img('01_home_feed') }}">
<meta property="og:type" content="website">
<meta name="theme-color" content="#0E0E0F">
{{-- 효과를 쓸 수 있으면 첫 화면 그리기 전에 표시(내용이 잠깐 보였다 사라지지 않게) --}}
<script>
  if (!matchMedia('(prefers-reduced-motion: reduce)').matches && 'IntersectionObserver' in window) document.documentElement.classList.add('fx');
</script>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Noto+Sans+KR:wght@400;500;700;900&family=Unbounded:wght@700;800&display=swap">
<style>
  :root { color-scheme: dark; --bg: #0E0E0F; --panel: #17171A; --text: #F2EFEA; --sub: #A6A29C; --muted: #77736B; --line: #2A2A2E; --accent: #FF5A36; }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  html { scroll-behavior: smooth; }
  body { background: var(--bg); color: var(--text); font: 16px/1.7 'Noto Sans KR', system-ui, -apple-system, sans-serif; word-break: keep-all; overflow-x: hidden; }
  a { color: inherit; }
  .wrap { max-width: 1120px; margin: 0 auto; padding: 0 24px; }

  nav { position: sticky; top: 0; z-index: 10; background: rgba(14, 14, 15, .82); backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px); border-bottom: 1px solid var(--line); }
  nav .wrap { display: flex; align-items: center; justify-content: space-between; height: 60px; }
  .logo { font-family: 'Unbounded', sans-serif; font-weight: 800; font-size: 20px; letter-spacing: -.01em; text-decoration: none; }
  .logo i, .eyebrow b { color: var(--accent); font-style: normal; }
  nav .links { display: flex; gap: 22px; font-size: 14px; color: var(--sub); }
  nav .links a { text-decoration: none; }
  nav .links a:hover { color: var(--text); }

  .hero { position: relative; overflow: hidden; background: radial-gradient(ellipse 60% 55% at 70% 20%, rgba(255, 90, 54, .22), transparent 70%); }
  .hero .wrap { display: grid; grid-template-columns: 1.1fr .9fr; align-items: center; gap: 40px; padding-top: 72px; padding-bottom: 72px; }
  .eyebrow { font-family: 'Unbounded', sans-serif; font-weight: 800; font-size: 13px; letter-spacing: .08em; color: var(--accent); }
  .hero h1 { margin-top: 16px; font-size: clamp(36px, 6vw, 64px); font-weight: 900; line-height: 1.18; letter-spacing: -.03em; }
  .hero h1 em { font-style: normal; color: var(--accent); }
  .hero p.lead { margin-top: 20px; font-size: 18px; color: var(--sub); max-width: 520px; }
  .stores { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 32px; }
  .store { display: inline-flex; align-items: center; gap: 10px; height: 52px; padding: 0 20px; border-radius: 14px; border: 1px solid var(--line); background: var(--panel); text-decoration: none; font-weight: 700; font-size: 15px; }
  .store:hover { border-color: #4A4A50; }
  .store.primary { background: var(--accent); border-color: var(--accent); color: #0E0E0F; }
  .store small { display: block; font-size: 11px; font-weight: 500; opacity: .75; line-height: 1.2; }
  .store span { line-height: 1.25; }
  .store.soon { cursor: default; color: var(--sub); }
  .store svg { width: 22px; height: 22px; flex: none; }

  .phones { position: relative; height: 600px; }
  .phone { position: absolute; width: 260px; border-radius: 34px; border: 8px solid #1F1F22; box-shadow: 0 0 0 1px var(--line), 0 30px 80px rgba(0, 0, 0, .6); overflow: hidden; background: #000; }
  .phone img { display: block; width: 100%; }
  .phones .phone:nth-child(1) { left: 0; top: 70px; transform: rotate(-6deg); }
  .phones .phone:nth-child(2) { left: 50%; top: 0; transform: translateX(-50%); z-index: 2; width: 280px; }
  .phones .phone:nth-child(3) { right: 0; top: 70px; transform: rotate(6deg); }
  .phones .phone { max-height: 560px; }

  .pills { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 28px; }
  .pills span { padding: 6px 14px; border: 1px solid var(--line); border-radius: 999px; font-size: 13px; color: var(--sub); }

  section.feature { padding: 96px 0; border-top: 1px solid var(--line); }
  section.feature .wrap { display: grid; grid-template-columns: 1fr 1fr; align-items: center; gap: 64px; }
  section.feature:nth-of-type(even) .text { order: 2; }
  section.feature h2 { margin-top: 14px; font-size: clamp(30px, 4.4vw, 46px); font-weight: 900; line-height: 1.22; letter-spacing: -.02em; }
  section.feature p { margin-top: 18px; font-size: 17px; color: var(--sub); max-width: 460px; }
  section.feature .shot { display: flex; justify-content: center; }
  section.feature .phone { position: relative; width: 300px; max-height: 620px; }

  .artist { padding: 96px 0; border-top: 1px solid var(--line); background: radial-gradient(ellipse 50% 60% at 20% 50%, rgba(255, 90, 54, .14), transparent 70%); }
  .artist .wrap { display: grid; grid-template-columns: .9fr 1.1fr; align-items: center; gap: 64px; }
  .artist .phone { position: relative; width: 300px; max-height: 620px; margin: 0 auto; }
  .artist h2 { margin-top: 14px; font-size: clamp(30px, 4.4vw, 46px); font-weight: 900; line-height: 1.22; letter-spacing: -.02em; }
  .artist ul { margin-top: 24px; list-style: none; display: grid; gap: 12px; }
  .artist li { padding: 16px 18px; border: 1px solid var(--line); border-radius: 14px; background: var(--panel); }
  .artist li b { display: block; font-size: 16px; }
  .artist li span { font-size: 14px; color: var(--sub); }

  .all { padding: 96px 0; border-top: 1px solid var(--line); }
  .all h2 { margin-top: 14px; font-size: clamp(30px, 4.4vw, 46px); font-weight: 900; line-height: 1.22; letter-spacing: -.02em; }
  .all h3 { margin: 48px 0 14px; font-size: 15px; font-weight: 700; color: var(--accent); }
  .all .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 12px; }
  .all .item { padding: 18px 20px; border: 1px solid var(--line); border-radius: 14px; background: var(--panel); transition: border-color .2s, transform .2s; }
  .all .item:hover { border-color: #4A4A50; }
  .all .item b { display: block; font-size: 16px; }
  .all .item span { display: block; margin-top: 4px; font-size: 14px; line-height: 1.6; color: var(--sub); }
  @media (max-width: 860px) { .all { padding: 64px 0; } .all h3 { margin-top: 36px; } }

  .cta { padding: 110px 0; border-top: 1px solid var(--line); text-align: center; background: radial-gradient(ellipse 50% 70% at 50% 100%, rgba(255, 90, 54, .2), transparent 70%); }
  .cta h2 { font-size: clamp(30px, 5vw, 52px); font-weight: 900; line-height: 1.2; letter-spacing: -.02em; }
  .cta .stores { justify-content: center; }

  footer { border-top: 1px solid var(--line); padding: 36px 0 48px; color: var(--muted); font-size: 13px; }
  footer .wrap { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 16px; }
  footer .links { display: flex; flex-wrap: wrap; gap: 18px; }
  footer a { text-decoration: none; }
  footer a:hover { color: var(--text); }

  @media (max-width: 860px) {
    nav .links { display: none; }
    .hero .wrap, section.feature .wrap, .artist .wrap { grid-template-columns: 1fr; gap: 40px; }
    .hero .wrap { padding-top: 48px; padding-bottom: 32px; }
    section.feature:nth-of-type(even) .text { order: 0; }
    section.feature, .artist { padding: 64px 0; }
    .phones { height: 470px; max-width: 420px; width: 100%; margin: 0 auto; }
    .phones .phone { width: 190px; border-radius: 26px; border-width: 6px; max-height: 410px; }
    .phones .phone:nth-child(2) { width: 210px; }
    .phones .phone:nth-child(1), .phones .phone:nth-child(3) { top: 50px; }
    section.feature .phone, .artist .phone { width: 260px; max-height: 540px; }
  }
  @media (max-width: 420px) {
    .wrap { padding: 0 16px; }
    .phones { height: 400px; }
    .phones .phone { width: 150px; max-height: 330px; }
    .phones .phone:nth-child(2) { width: 175px; }
  }
  /* ── 스크롤 고정 화면 전환 ── */
  .story { display: none; }
  .fx .story { display: block; position: relative; height: calc(var(--n) * 85vh + 15vh); border-top: 1px solid var(--line); }
  .fx section.feature.plain { display: none; }
  .story .stage { position: sticky; top: 60px; height: calc(100vh - 60px); display: flex; align-items: center; overflow: hidden; }
  .story .stage > .wrap { width: 100%; display: grid; grid-template-columns: 1fr 1fr; align-items: center; gap: 64px; }
  .story .texts { position: relative; display: grid; }
  .story .step { grid-area: 1 / 1; opacity: 0; transform: translateY(36px); transition: opacity .55s, transform .7s cubic-bezier(.2, .7, .2, 1); pointer-events: none; }
  .story .step.on { opacity: 1; transform: none; pointer-events: auto; }
  .story .step.past { transform: translateY(-36px); }
  .story .num { color: var(--muted); margin-right: 6px; }
  .story h2 { margin-top: 14px; font-size: clamp(30px, 4.4vw, 46px); font-weight: 900; line-height: 1.22; letter-spacing: -.02em; }
  .story p { margin-top: 18px; font-size: 17px; color: var(--sub); max-width: 460px; }
  .story .dots { display: flex; gap: 8px; margin-top: 36px; }
  .story .dots i { width: 8px; height: 8px; border-radius: 999px; background: var(--line); transition: width .4s, background .4s; }
  .story .dots i.on { width: 28px; background: var(--accent); }
  .story .device { display: flex; justify-content: center; perspective: 1200px; }
  .story .phone { position: relative; width: 300px; aspect-ratio: 1206 / 2622; max-height: calc(100vh - 140px); transition: transform .9s cubic-bezier(.2, .7, .2, 1); transform: rotateX(var(--rx, 0deg)) rotateY(var(--ry, 0deg)); }
  .story .phone img { position: absolute; inset: 0; width: 100%; height: auto; opacity: 0; transform: scale(1.06); transition: opacity .6s, transform .9s cubic-bezier(.2, .7, .2, 1); }
  .story .phone img.on { opacity: 1; transform: none; }
  @media (max-width: 860px) {
    .story .stage > .wrap { grid-template-columns: 1fr; gap: 20px; align-content: center; height: 100%; padding-top: 20px; padding-bottom: 20px; }
    .story h2 { font-size: 26px; margin-top: 8px; }
    .story p { font-size: 15px; margin-top: 8px; }
    .story .dots { margin-top: 14px; }
    .story .phone { width: auto; height: calc(100vh - 60px - 250px); max-height: 560px; }
    .story .device { order: 2; }
  }
  @supports (height: 100svh) {
    .story .stage { height: calc(100svh - 60px); }
    @media (max-width: 860px) { .story .phone { height: calc(100svh - 60px - 250px); } }
  }

  /* ── 효과(JS가 html.fx 를 붙였을 때만 · 동작 줄이기면 붙이지 않음) ── */
  nav { transition: box-shadow .3s, background .3s; }
  nav.scrolled { box-shadow: 0 8px 30px rgba(0, 0, 0, .45); background: rgba(14, 14, 15, .94); }
  .fx .reveal { opacity: 0; transform: translateY(40px); transition: opacity .9s cubic-bezier(.2, .7, .2, 1), transform .9s cubic-bezier(.2, .7, .2, 1); transition-delay: var(--d, 0s); }
  .fx .reveal.in { opacity: 1; transform: none; }
  .fx .shot .phone, .fx .artist .phone { transition: transform .9s cubic-bezier(.2, .7, .2, 1), opacity .9s; }
  .fx .feature:not(.in) .shot .phone { transform: translateY(60px) scale(.94); opacity: 0; }
  .fx .artist:not(.in) .phone { transform: translateY(60px) scale(.94); opacity: 0; }
  .fx .feature.in .shot .phone, .fx .artist.in .phone { transform: translate3d(0, var(--py, 0px), 0) rotateX(var(--rx, 0deg)) rotateY(var(--ry, 0deg)); }
  .shot, .artist .wrap > :first-child { perspective: 1200px; }
  .fx .phones .phone { animation: rise 1.1s cubic-bezier(.2, .7, .2, 1) both; }
  .fx .phones .phone:nth-child(1) { animation-delay: .25s; }
  .fx .phones .phone:nth-child(2) { animation-delay: .1s; }
  .fx .phones .phone:nth-child(3) { animation-delay: .4s; }
  @keyframes rise { from { opacity: 0; translate: 0 80px; } to { opacity: 1; translate: 0 0; } }
  .phones { will-change: transform; }
  .fx .hero h1 .line { display: block; overflow: hidden; }
  .fx .hero h1 .line > span { display: inline-block; animation: up .9s cubic-bezier(.2, .7, .2, 1) both; animation-delay: var(--d); }
  @keyframes up { from { transform: translateY(105%); } to { transform: none; } }
  .glow { position: fixed; z-index: 0; width: 520px; height: 520px; border-radius: 50%; pointer-events: none; background: radial-gradient(circle, rgba(255, 90, 54, .12), transparent 65%); transform: translate(-50%, -50%); opacity: 0; transition: opacity .4s; }
  .fx .glow.on { opacity: 1; }
  .hero, main, .cta, footer { position: relative; z-index: 1; }
  .store { transition: transform .2s, border-color .2s, box-shadow .2s; }
  a.store:hover { transform: translateY(-2px); box-shadow: 0 10px 30px rgba(255, 90, 54, .3); }
  .progress { position: fixed; left: 0; top: 0; height: 2px; width: 100%; background: var(--accent); transform-origin: 0 50%; transform: scaleX(0); z-index: 20; }
  @media (prefers-reduced-motion: reduce) { html { scroll-behavior: auto; } .progress, .glow { display: none; } }
  @media (hover: none) { .glow { display: none; } }
</style>
</head>
<body>
@php
  $apple = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M16.37 12.6c-.02-2.33 1.9-3.45 1.99-3.5-1.08-1.59-2.77-1.8-3.37-1.83-1.43-.15-2.8.84-3.53.84-.73 0-1.85-.82-3.04-.8-1.56.02-3.01.91-3.81 2.31-1.63 2.82-.42 6.99 1.17 9.28.78 1.12 1.7 2.38 2.91 2.33 1.17-.05 1.61-.75 3.02-.75 1.41 0 1.81.75 3.04.73 1.26-.02 2.05-1.14 2.82-2.27.89-1.3 1.25-2.56 1.27-2.62-.03-.01-2.44-.94-2.47-3.72zM14.05 5.75c.64-.78 1.08-1.86.96-2.94-.93.04-2.05.62-2.72 1.4-.6.69-1.12 1.79-.98 2.85 1.04.08 2.1-.53 2.74-1.31z"/></svg>';
  $play = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M4.4 2.3c-.25.27-.4.68-.4 1.2v17c0 .52.15.93.4 1.2l.07.06L13.98 12v-.22L4.47 2.24l-.07.06zM17.15 15.17l-3.17-3.17v-.22l3.17-3.17.07.04 3.75 2.13c1.07.61 1.07 1.6 0 2.21l-3.75 2.13-.07.05zM17.22 15.12L13.98 11.9 4.4 21.48c.35.38.94.42 1.6.05l11.22-6.41M17.22 8.67L6 2.27c-.66-.38-1.25-.33-1.6.05l9.58 9.58 3.24-3.23z"/></svg>';
@endphp
@php
  $storeButtons = function (bool $primary) use ($ios, $android, $apple, $play) {
    $btn = function (string $url, string $icon, string $label) use ($primary) {
      if ($url === '') {
        return '<span class="store soon">'.$icon.'<span><small>출시 예정</small>'.$label.'</span></span>';
      }
      return '<a class="store'.($primary ? ' primary' : '').'" href="'.e($url).'" target="_blank" rel="noopener">'.$icon.'<span><small>다운로드</small>'.$label.'</span></a>';
    };
    return $btn($ios, $apple, 'App Store').$btn($android, $play, 'Google Play');
  };
@endphp

<div class="progress" aria-hidden="true"></div>
<div class="glow" aria-hidden="true"></div>
<nav>
  <div class="wrap">
    <a class="logo" href="{{ url('/') }}">STARTTOO<i>.</i></a>
    <div class="links">
      <a href="#features">기능</a>
      <a href="#all">모든 기능</a>
      <a href="#artist">작가님께</a>
      <a href="{{ url('support') }}">고객 지원</a>
    </div>
  </div>
</nav>

<header class="hero">
  <div class="wrap">
    <div>
      <div class="eyebrow"><b>STARTTOO.</b> TATTOO APP</div>
      <h1><span class="line"><span style="--d:.05s">타투 보고,</span></span><span class="line"><span style="--d:.18s">입혀보고,</span></span><span class="line"><span style="--d:.31s"><em>예약까지</em></span></span></h1>
      <p class="lead reveal" style="--d:.45s">마음에 드는 타투를 발견하고, AI로 내 몸에 미리 입혀보고, 인증 작가에게 바로 상담 · 예약하세요.</p>
      <div class="stores reveal" style="--d:.55s">{!! $storeButtons(true) !!}</div>
      <div class="pills reveal" style="--d:.65s"><span>타투 소셜 피드</span><span>AI 가상 피팅</span><span>작가 상담 · 예약</span></div>
    </div>
    <div class="phones" aria-hidden="true">
      {{-- 아래 기능 소개와 겹치지 않는 화면만(무빙 · 작가 상점 · 검색) --}}
      <div class="phone"><img src="{{ $img('04_artist_shop') }}" alt="" loading="eager"></div>
      <div class="phone"><img src="{{ $img('03_moving') }}" alt="" loading="eager"></div>
      <div class="phone"><img src="{{ $img('08_discover') }}" alt="" loading="eager"></div>
    </div>
  </div>
</header>

<main id="features">
  {{-- 스크롤 고정 화면 전환: 휴대폰은 화면에 고정되고 스크롤에 따라 화면 · 문구만 바뀐다(효과를 쓸 수 있을 때만) --}}
  <section class="story" style="--n: {{ count($features) }}" aria-label="주요 기능">
    <div class="stage">
      <div class="wrap">
        <div class="texts">
          @foreach ($features as $i => [$file, $eyebrow, $title, $body])
            <div class="step{{ $i === 0 ? ' on' : '' }}">
              <div class="eyebrow"><span class="num">{{ sprintf('%02d', $i + 1) }}</span> {{ $eyebrow }}</div>
              <h2>{!! $title !!}</h2>
              <p>{{ $body }}</p>
            </div>
          @endforeach
          <div class="dots" aria-hidden="true">
            @foreach ($features as $i => $f)<i class="{{ $i === 0 ? 'on' : '' }}"></i>@endforeach
          </div>
        </div>
        <div class="device">
          <div class="phone">
            @foreach ($features as $i => [$file, $eyebrow, $title])
              <img class="{{ $i === 0 ? 'on' : '' }}" src="{{ $img($file) }}" alt="{{ strip_tags($title) }} 화면" loading="{{ $i < 2 ? 'eager' : 'lazy' }}">
            @endforeach
          </div>
        </div>
      </div>
    </div>
  </section>

  {{-- 효과를 못 쓰는 환경(JS 꺼짐 · 동작 줄이기)에서는 기능을 한 칸씩 나열 --}}
  @foreach ($features as [$file, $eyebrow, $title, $body])
    <section class="feature plain">
      <div class="wrap">
        <div class="text">
          <div class="eyebrow reveal">{{ $eyebrow }}</div>
          <h2 class="reveal" style="--d:.1s">{!! $title !!}</h2>
          <p class="reveal" style="--d:.2s">{{ $body }}</p>
        </div>
        <div class="shot"><div class="phone"><img src="{{ $img($file) }}" alt="{{ strip_tags($title) }} 화면" loading="lazy"></div></div>
      </div>
    </section>
  @endforeach

  <section class="all" id="all">
    <div class="wrap">
      <div class="eyebrow reveal">ALL FEATURES</div>
      <h2 class="reveal" style="--d:.1s">스타투의 모든 기능</h2>
      @foreach ($allFeatures as $group => $items)
        <h3 class="reveal">{{ $group }}</h3>
        <div class="grid">
          @foreach ($items as $k => [$name, $desc])
            <div class="item reveal" style="--d:{{ number_format($k * 0.06, 2) }}s"><b>{{ $name }}</b><span>{{ $desc }}</span></div>
          @endforeach
        </div>
      @endforeach
    </div>
  </section>

  <section class="artist" id="artist">
    <div class="wrap">
      <div class="phone"><img src="{{ $img('10_studio') }}" alt="작가 스튜디오 화면" loading="lazy"></div>
      <div>
        <div class="eyebrow reveal">FOR ARTISTS</div>
        <h2 class="reveal" style="--d:.1s">작가라면,<br>스튜디오로 관리하세요</h2>
        <ul>
          <li class="reveal" style="--d:.2s"><b>포트폴리오 · 도안</b><span>작품과 예약 가능 도안을 올리고 피드로 새 고객을 만나요.</span></li>
          <li class="reveal" style="--d:.3s"><b>상담 · 견적</b><span>요청서를 받고 채팅 안에서 견적서를 보내요.</span></li>
          <li class="reveal" style="--d:.4s"><b>예약 관리</b><span>들어온 예약을 확인하고 확정하면 일정이 잡혀요.</span></li>
          <li class="reveal" style="--d:.5s"><b>광고</b><span>피드와 무빙에 내 작품을 노출해 더 많은 사람에게 알려요.</span></li>
        </ul>
      </div>
    </div>
  </section>
</main>

<section class="cta">
  <div class="wrap">
    <div class="eyebrow reveal">GET STARTTOO</div>
    <h2 class="reveal" style="margin-top: 14px; --d:.1s">당신의 다음 타투,<br>스타투에서 찾아보세요</h2>
    <div class="stores reveal" style="margin-top: 32px; --d:.2s">{!! $storeButtons(true) !!}</div>
  </div>
</section>

<footer>
  <div class="wrap">
    <div>
      <div class="logo" style="font-size: 16px; color: var(--text)">STARTTOO<i>.</i></div>
      <div style="margin-top: 6px">© {{ now()->year }} STARTTOO @if ($email !== '')· <a href="mailto:{{ $email }}">{{ $email }}</a>@endif</div>
    </div>
    <div class="links">
      <a href="{{ url('support') }}">고객 지원</a>
      <a href="{{ url('terms') }}">서비스 이용약관</a>
      <a href="{{ url('privacy') }}"><b>개인정보 처리방침</b></a>
      <a href="{{ url('child-safety') }}">아동 안전 표준</a>
    </div>
  </div>
</footer>
<script>
  // 스크롤 · 마우스 효과. JS가 꺼져 있거나 「동작 줄이기」면 모든 내용이 처음부터 그대로 보인다.
  (() => {
    const nav = document.querySelector('nav');
    const progress = document.querySelector('.progress');
    const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
    const onScroll = () => {
      const y = scrollY;
      nav.classList.toggle('scrolled', y > 8);
      const max = document.documentElement.scrollHeight - innerHeight;
      if (progress) progress.style.transform = `scaleX(${max > 0 ? y / max : 0})`;
    };
    addEventListener('scroll', onScroll, { passive: true });
    onScroll();
    if (reduce || !document.documentElement.classList.contains('fx')) return;

    // 나타나기: 글 · 섹션이 화면에 들어오면 한 번만
    const io = new IntersectionObserver((entries) => {
      for (const e of entries) {
        if (!e.isIntersecting) continue;
        e.target.classList.add('in');
        io.unobserve(e.target);
      }
    }, { threshold: 0.18, rootMargin: '0px 0px -40px 0px' });
    document.querySelectorAll('.reveal, .artist').forEach((el) => io.observe(el));

    // 첫 화면 휴대폰: 스크롤하면 천천히 올라가고, 마우스를 따라 살짝 기운다
    const phones = document.querySelector('.phones');
    const hero = document.querySelector('.hero');
    let mx = 0, my = 0, ticking = false;
    const shots = [...document.querySelectorAll('.artist .phone')];
    // 스크롤 고정 화면 전환: 구간을 기능 수로 나눠 지금 칸의 문구 · 화면 · 점을 켠다
    const story = document.querySelector('.story');
    const stage = story?.querySelector('.stage');
    const steps = story ? [...story.querySelectorAll('.step')] : [];
    const imgs = story ? [...story.querySelectorAll('.phone img')] : [];
    const dots = story ? [...story.querySelectorAll('.dots i')] : [];
    const storyPhone = story?.querySelector('.phone');
    let current = 0;
    const setStep = (i) => {
      if (i === current) return;
      current = i;
      steps.forEach((el, k) => { el.classList.toggle('on', k === i); el.classList.toggle('past', k < i); });
      imgs.forEach((el, k) => el.classList.toggle('on', k === i));
      dots.forEach((el, k) => el.classList.toggle('on', k === i));
    };
    const frame = () => {
      ticking = false;
      const y = scrollY;
      if (story) {
        const r = story.getBoundingClientRect();
        const run = r.height - stage.offsetHeight;
        const p = Math.min(Math.max(-r.top / run, 0), 0.9999);
        setStep(Math.floor(p * steps.length));
        storyPhone.style.setProperty('--rx', `${(my * -4).toFixed(2)}deg`);
        storyPhone.style.setProperty('--ry', `${(mx * 6).toFixed(2)}deg`);
      }
      if (phones && y < hero.offsetHeight) {
        phones.style.transform = `translate3d(${mx * 14}px, ${y * -0.12 + my * 10}px, 0)`;
      }
      // 기능 화면: 화면 가운데에서 멀수록 조금씩 떠 있고, 마우스 쪽으로 살짝 기운다
      const mid = innerHeight / 2;
      for (const el of shots) {
        const r = el.getBoundingClientRect();
        if (r.bottom < -100 || r.top > innerHeight + 100) continue;
        const off = (r.top + r.height / 2 - mid) / innerHeight;
        el.style.setProperty('--py', `${(off * -40).toFixed(1)}px`);
        el.style.setProperty('--rx', `${(my * -4).toFixed(2)}deg`);
        el.style.setProperty('--ry', `${(mx * 6).toFixed(2)}deg`);
      }
    };
    const request = () => { if (!ticking) { ticking = true; requestAnimationFrame(frame); } };
    addEventListener('scroll', request, { passive: true });
    addEventListener('resize', request);

    // 마우스 주변 은은한 주홍빛(마우스가 있는 기기만)
    const glow = document.querySelector('.glow');
    if (matchMedia('(hover: hover)').matches) {
      addEventListener('pointermove', (e) => {
        mx = e.clientX / innerWidth - 0.5;
        my = e.clientY / innerHeight - 0.5;
        glow.style.left = `${e.clientX}px`;
        glow.style.top = `${e.clientY}px`;
        glow.classList.add('on');
        request();
      }, { passive: true });
      document.addEventListener('pointerleave', () => glow.classList.remove('on'));
    }
    request();
  })();
</script>
</body>
</html>
