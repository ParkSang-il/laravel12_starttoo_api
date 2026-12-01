{{--
  STARTTOO 정책 문서 공통 틀(개인정보 처리방침 · 서비스 이용약관).
  $p = config('starttoo.privacy') — 운영자 정보가 비어 있으면 안내 문구를 띄운다.
--}}
@php
  $legalMissing = collect(['operator', 'officer', 'email'])->contains(fn ($k) => trim((string) ($p[$k] ?? '')) === '');
  $legalEffective = \Illuminate\Support\Carbon::parse(trim((string) ($p['effective'] ?? '')) ?: '2026-12-01');
@endphp
<!doctype html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>@yield('title') · STARTTOO</title>
<meta name="description" content="@yield('description')">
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
  .links { display: flex; flex-wrap: wrap; justify-content: center; gap: 14px; margin-top: 28px; font-size: 13px; }
  .links a { color: var(--sub); }
  footer { margin-top: 10px; color: var(--muted); font-size: 12px; text-align: center; }
  @media (max-width: 560px) { h1 { font-size: 23px; } nav.toc ol { columns: 1; } .card { padding: 18px 16px; } }
</style>
</head>
<body>
<div class="wrap">
  <header>
    <span class="brand">STARTTOO</span>
    <h1>@yield('title')</h1>
    <span class="meta">시행일 {{ $legalEffective->format('Y년 n월 j일') }}</span>
  </header>

  @if ($legalMissing)
    <div class="card warn" role="note">운영자 · 문의처 정보가 아직 등록되지 않았어요. 문의는 앱 「MY → 1:1 문의」로 남겨 주세요.</div>
  @endif

  @yield('content')

  <div class="links">
    <a href="{{ url('terms') }}">서비스 이용약관</a>
    <a href="{{ url('privacy') }}"><b>개인정보 처리방침</b></a>
  </div>
  <footer>© {{ now()->year }} STARTTOO</footer>
</div>
</body>
</html>
