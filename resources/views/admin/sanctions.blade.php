@extends('admin.layouts.app')
@section('title', '제재 현황')
@section('content')
@php
  // 디자인 M-27 「제재 현황」(AdminSanctions). 처리 버튼은 권한이 있을 때만, 사유 · 메모는 필수
  $th = 'text-align: left; padding: 12px 14px; font-size: 12px; font-weight: 500; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap';
  $td = 'padding: 12px 14px; font-size: 13px; border-bottom: 1px solid #F0EDE7';
  $btn = fn (bool $primary) => 'height: 32px; padding: 0 12px; border-radius: 8px; font-size: 12px; font-weight: 700; cursor: pointer; '
    . ($primary ? 'border: 0; background: #141413; color: #FFFFFF' : 'border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413');
  $input = 'width: 140px; height: 32px; padding: 0 8px; box-sizing: border-box; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px';
  $allowed = ['decide' => $canDecide, 'suspend' => $canSuspend, 'used' => $canUsedBan];
@endphp
  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 18px">
    @include('admin.partials.flash')
    <header style="display: flex; flex-direction: column; gap: 6px">
      <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">제재 현황</h1>
      <p style="margin: 0; font-size: 14px; color: #66625B">예약 제한 · 노출 제한은 적용 예정(소명 대기) → 확정 대기 → 적용 중 순서로 가요. 다른 제재는 바로 적용되고, 소명은 1:1 문의로 받아요.</p>
    </header>

    <div role="tablist" style="display: flex; flex-wrap: wrap; gap: 6px">
      @foreach ($tabs as $t)<a href="{{ $t['href'] }}" class="btn-a" role="tab" @if ($t['on']) aria-selected="true" @endif style="{{ $t['style'] }}">{{ $t['label'] }}</a>@endforeach
    </div>
    <div style="display: flex; flex-wrap: wrap; gap: 6px">
      @foreach ($kinds as $k)<a href="{{ $k['href'] }}" class="btn-a" style="{{ $k['style'] }}">{{ $k['label'] }}</a>@endforeach
    </div>

    <section style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; overflow: hidden">
      <div style="overflow-x: auto">
        <table style="width: 100%; min-width: 900px; border-collapse: collapse">
          <thead><tr>@foreach (['회원', '종류', '사유', '기간', '소명', '상태', '처리'] as $c)<th style="{{ $th }}">{{ $c }}</th>@endforeach</tr></thead>
          <tbody>
            @foreach ($rows as $r)
              <tr>
                <td style="{{ $td }}; white-space: nowrap">
                  <span style="display: flex; flex-direction: column; gap: 2px">
                    <a href="{{ $r['href'] }}" style="font-size: 14px; font-weight: 700; color: #141413">{{ $r['who'] }}</a>
                    @if ($r['nick'])<span style="font-size: 12px; color: #66625B">{{ $r['nick'] }}</span>@endif
                  </span>
                </td>
                <td style="{{ $td }}; white-space: nowrap"><span style="{{ $r['kindPill'] }}">{{ $r['kind'] }}</span></td>
                <td style="{{ $td }}; line-height: 1.5; min-width: 220px">
                  <span style="display: flex; flex-direction: column; gap: 2px">
                    <span>{{ $r['reason'] }}</span>
                    @if ($r['note'])
                      @if ($r['reasonHref'])<a href="{{ $r['reasonHref'] }}" style="font-size: 12px; font-weight: 700; color: #1F4F99">{{ $r['note'] }}</a>
                      @else<span style="font-size: 12px; color: #66625B">{{ $r['note'] }}</span>@endif
                    @endif
                    @if ($r['tag'])<span style="{{ \App\Support\AdminUi::pill('blue') }}; align-self: flex-start">{{ $r['tag'] }}</span>@endif
                  </span>
                </td>
                <td style="{{ $td }}; white-space: nowrap">{{ $r['period'] }}</td>
                <td style="{{ $td }}; white-space: nowrap">
                  @if ($r['appealHref'])<a href="{{ $r['appealHref'] }}" style="font-weight: 700; color: #1F4F99">{{ $r['appeal'] }}</a>
                  @else<span style="color: #66625B">{{ $r['appeal'] }}</span>@endif
                </td>
                <td style="{{ $td }}; white-space: nowrap"><span style="{{ $r['pill'] }}">{{ $r['state'] }}</span></td>
                <td style="{{ $td }}; white-space: nowrap">
                  @if ($r['form'] && $allowed[$r['form']['perm']])
                    <form method="POST" action="{{ $r['form']['url'] }}" style="display: flex; gap: 6px; align-items: center">@csrf
                      @foreach ($r['form']['hidden'] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                      <input name="{{ $r['form']['input'] }}" data-no-enter required maxlength="{{ $r['form']['max'] }}" placeholder="{{ $r['form']['placeholder'] }}" aria-label="{{ $r['form']['placeholder'] }}" style="{{ $input }}">
                      @foreach ($r['form']['buttons'] as [$name, $value, $label, $primary, $ask])
                        <button type="submit" @if ($name) name="{{ $name }}" value="{{ $value }}" @endif onclick="return confirm(@js($ask))" style="{{ $btn($primary) }}">{{ $label }}</button>
                      @endforeach
                    </form>
                  @elseif ($r['link'])
                    <a href="{{ $r['link']['href'] }}" style="font-size: 12px; font-weight: 700; color: #1F4F99">{{ $r['link']['label'] }}</a>
                  @else
                    <span style="color: #66625B">—</span>
                  @endif
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      @if (!$rows)
        <p style="margin: 0; padding: 28px; text-align: center; font-size: 14px; color: #66625B">이 조건의 제재가 없어요</p>
      @endif
      @if ($showPages)
        <div style="padding: 14px 20px; display: flex; justify-content: flex-end">@include('admin.partials.pages')</div>
      @endif
    </section>

    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      @foreach ($cands as $c)
        <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 1 1 420px; min-width: 0; padding: 16px 18px; display: flex; flex-direction: column; gap: 10px">
          <div style="display: flex; align-items: baseline; justify-content: space-between; gap: 8px; flex-wrap: wrap">
            <h2 style="margin: 0; font-size: 16px; font-weight: 700">{{ $c['title'] }} <span style="color: #FF5A36">{{ $c['count'] }}</span></h2>
            <span style="font-size: 12px; color: #66625B">{{ $c['hint'] }}</span>
          </div>
          @forelse ($c['items'] as $i)
            <div style="padding: 12px; border-radius: 12px; background: #FBFAF8; border: 1px solid #ECE8E1; display: flex; flex-wrap: wrap; gap: 10px; align-items: center">
              <span style="flex: 1 1 220px; min-width: 0; display: flex; flex-direction: column; gap: 3px">
                <a href="{{ $i['href'] }}" style="font-size: 14px; font-weight: 700; color: #141413">{{ $i['who'] }}</a>
                <span style="font-size: 12px; color: #66625B">{{ $i['detail'] }}</span>
                @if ($i['extra'])<span style="font-size: 12px; color: #7A4F00">{{ $i['extra'] }}</span>@endif
              </span>
              @if ($canDecide)
                <form method="POST" action="{{ $i['url'] }}" style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center">@csrf
                  <input name="memo" data-no-enter required maxlength="300" placeholder="사유(감사 로그)" aria-label="사유" style="{{ $input }}">
                  @foreach ($i['buttons'] as [$name, $value, $label, $primary, $ask])
                    <button type="submit" @if ($name) name="{{ $name }}" value="{{ $value }}" @endif onclick="return confirm(@js($ask))" style="height: 34px; padding: 0 12px; border-radius: 9px; font-size: 13px; font-weight: 700; cursor: pointer; {{ $primary ? 'border: 0; background: #141413; color: #FFFFFF' : 'border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413' }}">{{ $label }}</button>
                  @endforeach
                </form>
              @endif
            </div>
          @empty
            <p style="margin: 0; font-size: 13px; color: #66625B">지금 후보가 없어요</p>
          @endforelse
        </div>
      @endforeach
    </section>

    <script>
      // 버튼이 여러 개인 폼이라 사유 칸 Enter 는 첫 버튼(철회 · 제안 안 함)으로 보내질 수 있다 → 막고 안내
      document.addEventListener('keydown', function (e) {
        var t = e.target;
        if (e.key !== 'Enter' || e.isComposing || !t.matches || !t.matches('[data-no-enter]')) return;
        e.preventDefault();
        t.setCustomValidity('사유를 적은 뒤 처리할 버튼을 눌러 주세요.');
        t.reportValidity();
        // 글을 고치거나 버튼을 누르러 칸을 벗어나면 안내를 지운다(남아 있으면 제출이 막힌다)
        var clear = function () { t.setCustomValidity(''); };
        t.addEventListener('input', clear, { once: true });
        t.addEventListener('blur', clear, { once: true });
      });
    </script>
    @includeIf('admin.partials.terms', ['screen' => 'sanctions'])
  </div>
@endsection
