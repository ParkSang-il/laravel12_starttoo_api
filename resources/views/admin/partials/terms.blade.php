{{--
  「이 화면의 용어」: 화면 맨 아래, 기본은 접힘. 문구는 config/admin_terms.php 한 곳(화면 키 = 라우트 이름).
  @include('admin.partials.terms') — screen 을 넘기지 않으면 지금 라우트 이름. 키가 없거나 비면 아무것도 그리지 않는다.
--}}
@php
  $termsKey = $screen ?? request()->route()?->getName();
  // 키에 점(admin.dashboard)이 있어 config('admin_terms.'.키) 점 표기로 찾지 않는다
  $termsRows = $termsKey ? (config('admin_terms')[$termsKey] ?? []) : [];
@endphp
@if (count($termsRows))
  <details data-admin-terms style="margin-top: 8px; border-top: 1px solid #E4E0D8; padding-top: 14px; font-size: 13px; color: #3A3731">
    <summary style="cursor: pointer; font-size: 13px; font-weight: 700; color: #3A3731">이 화면의 용어 ▾</summary>
    <dl style="margin: 12px 0 0; display: grid; grid-template-columns: minmax(140px, max-content) 1fr; gap: 8px 16px; line-height: 1.6">
      @foreach ($termsRows as [$path, $name, $desc])
        <dt style="font-weight: 700; color: #141413">@if ($path !== '' && $path !== null)<span style="font-weight: 400; color: #66625B">{{ $path }} / </span>@endif{{ $name }}</dt>
        <dd style="margin: 0; color: #3A3731">{{ $desc }}</dd>
      @endforeach
    </dl>
  </details>
@endif
