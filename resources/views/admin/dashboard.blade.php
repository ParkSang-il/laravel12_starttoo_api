@extends('admin.layouts.app')
@section('title', '오늘 할 일')
@section('content')
  {{-- 디자인 M-25 AdminToday: 오늘 지표 5칸 + 급한 순서 7묶음. 처리할 일이 없는 묶음은 접는다(숫자는 사이드바 배지와 같은 계산) --}}
  @php
    $dot = ['red' => '#D9442A', 'amber' => '#E0A100', 'blue' => '#3B74D4', 'gray' => '#9C978F'];
    $pill = fn (string $bg, string $fg) => "display: inline-flex; align-items: center; height: 24px; padding: 0 9px; border-radius: 12px; font-size: 12px; font-weight: 700; white-space: nowrap; background: {$bg}; color: {$fg}";
  @endphp
  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 22px">
    <header style="display: flex; flex-direction: column; gap: 6px">
      <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">오늘 할 일</h1>
      <p style="margin: 0; font-size: 14px; color: #66625B">급한 순서로 묶었어요. 처리할 일이 없는 묶음은 접혀요.</p>
    </header>

    <section aria-label="오늘 지표" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px">
      @foreach ($kpis as $k)
        <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 16px; display: flex; flex-direction: column; gap: 6px">
          <span style="font-size: 12px; color: #66625B">{{ $k['label'] }}</span>
          <strong style="font-size: 24px; font-weight: 900">{{ $k['value'] }}</strong>
          <span style="font-size: 12px; color: #66625B">{{ $k['sub'] }}</span>
        </div>
      @endforeach
    </section>

    @foreach ($groups as $g)
      @php $open = $g['total'] > 0; @endphp
      <section aria-label="{{ $g['title'] }}" style="background: #FFFFFF; border: 1px solid {{ $open && $g['tone'] === 'red' ? '#F2B8AA' : '#E4E0D8' }}; border-radius: 16px; padding: {{ $open ? '16px 18px' : '12px 18px' }}; display: flex; flex-direction: column; gap: 12px">
        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px">
          <span aria-hidden="true" style="width: 10px; height: 10px; border-radius: 50%; background: {{ $open ? $dot[$g['tone']] : '#C9C4BB' }}"></span>
          <h2 style="margin: 0; font-size: 16px; font-weight: 700">{{ $g['title'] }}</h2>
          @if ($open)
            <span style="{{ $g['tone'] === 'red' ? $pill('#FDE4DE', '#A3301A') : $pill('#ECEAE5', '#55524C') }}">{{ $g['total'] }}건</span>
            @if ($g['due'])<span style="{{ $pill('#FDE4DE', '#A3301A') }}">{{ $g['due'] }}</span>@endif
            @if ($g['hint'])<span style="margin-left: auto; font-size: 12px; color: #66625B">{{ $g['hint'] }}</span>@endif
          @else
            <span style="{{ $pill('#E3F4E9', '#1D6B3A') }}">처리할 일 없음</span>
          @endif
        </div>
        @if ($open)
          <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 8px">
            @foreach ($g['rows'] as $r)
              <a href="{{ $r['href'] }}" style="min-height: 64px; padding: 12px 14px; border-radius: 12px; border: 1px solid #ECE8E1; background: #FBFAF8; display: flex; align-items: center; gap: 12px">
                <span style="flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 4px">
                  <span style="font-size: 14px; font-weight: 700">{{ $r['label'] }}</span>
                  @if ($r['sub'])<span style="font-size: 12px; color: #66625B">{{ $r['sub'] }}</span>@endif
                  @if ($r['chips'])
                    <span style="display: flex; flex-wrap: wrap; gap: 4px">
                      @foreach ($r['chips'] as $c)
                        <span style="height: 22px; padding: 0 8px; border-radius: 11px; background: #F4F2EE; font-size: 11px; font-weight: 700; color: #55524C; display: inline-flex; align-items: center">{{ $c }}</span>
                      @endforeach
                    </span>
                  @endif
                </span>
                <strong style="font-size: 20px; font-weight: 900; color: {{ $g['tone'] === 'red' ? '#A3301A' : '#141413' }}">{{ $r['count'] }}</strong>
              </a>
            @endforeach
          </div>
        @endif
      </section>
    @endforeach
    @includeIf('admin.partials.terms', ['screen' => 'dashboard'])
  </div>
@endsection
