@extends('admin.layouts.app')
@section('title', '예약 확인 건')
@section('content')
@php
  $th = 'text-align: left; padding: 12px 14px; font-size: 12px; font-weight: 500; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap';
  $td = 'padding: 12px 14px; font-size: 13px; border-bottom: 1px solid #F0EDE7; white-space: nowrap';
  $input = 'height: 32px; padding: 0 8px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px';
@endphp
  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 18px">
    @include('admin.partials.flash')
    <header style="display: flex; flex-direction: column; gap: 6px">
      <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">예약 확인 건</h1>
      <p style="margin: 0; font-size: 14px; color: #66625B">작가 응답 대기 → 고객 소명 대기 → 판정 대기 순서로 가요. 기한이 지나면 다음 단계로 넘어가요.</p>
    </header>
    <div role="tablist" style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center">
      @foreach ($tabs as $t)
        @if ($t['off'])
          <span role="tab" aria-disabled="true" style="{{ $t['style'] }}">{{ $t['label'] }}</span>
        @else
          <a href="{{ $t['href'] }}" class="btn-a" role="tab" aria-selected="{{ $t['label'] === $tab ? 'true' : 'false' }}" style="{{ $t['style'] }}">{{ $t['label'] }}</a>
        @endif
      @endforeach
      @unless ($payOn)<span style="font-size: 12px; color: #8A867F">예약금 반환은 결제를 켜면 쓸 수 있어요</span>@endunless
    </div>
    <div style="display: flex; flex-wrap: wrap; gap: 6px">
      @foreach ($states as $c)<a href="{{ $c['href'] }}" class="btn-a" aria-pressed="{{ $c['label'] === $st ? 'true' : 'false' }}" style="{{ $c['style'] }}">{{ $c['label'] }}</a>@endforeach
    </div>

    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 3 1 520px; min-width: 0; overflow: hidden">
        <div style="overflow-x: auto">
          <table style="width: 100%; min-width: 680px; border-collapse: collapse">
            <thead><tr>@foreach (['번호', '예약', '작가 · 고객', '상태', '기한'] as $c)<th style="{{ $th }}">{{ $c }}</th>@endforeach</tr></thead>
            <tbody>
              @foreach ($rows as $r)
                <tr style="{{ $r['rowStyle'] }}">
                  <td style="{{ $td }}"><a href="{{ $r['href'] }}" class="btn-a" style="padding: 0; border: 0; background: none; font-size: 14px; font-weight: 700; color: #141413">{{ $r['id'] }}</a></td>
                  <td style="{{ $td }}">{{ $r['booking'] }}</td>
                  <td style="{{ $td }}">{{ $r['people'] }}</td>
                  <td style="{{ $td }}"><span style="{{ $r['pill'] }}">{{ $r['state'] }}</span></td>
                  <td style="{{ $td }}; color: {{ $r['dueColor'] }}">{{ $r['due'] }}</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
        @if (!$rows)<p style="margin: 0; padding: 28px; text-align: center; font-size: 14px; color: #66625B">이 조건의 확인 건이 없어요</p>@endif
        <div style="padding: 12px 16px">@include('admin.partials.pages', ['pages' => $pages])</div>
      </div>

      @if ($sel)
      <aside aria-label="확인 건 상세" style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 2 1 340px; min-width: 0; padding: 18px; box-sizing: border-box; display: flex; flex-direction: column; gap: 14px">
        <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center"><span style="font-size: 12px; color: #66625B">{{ $sel['id'] }} · {{ $sel['type'] }}</span><span style="{{ $sel['pill'] }}">{{ $sel['state'] }}</span></div>
        <h2 style="margin: 0; font-size: 18px; font-weight: 700"><a href="{{ $sel['bookingHref'] }}" style="color: #141413">{{ $sel['booking'] }}</a></h2>
        <dl style="margin: 0; display: grid; grid-template-columns: 88px 1fr; gap: 8px 12px; font-size: 13px">
          <dt style="color: #66625B">작가</dt><dd style="margin: 0"><a href="{{ $sel['artistHref'] }}" style="color: #141413; text-decoration: underline">{{ $sel['artist'] }}</a></dd>
          <dt style="color: #66625B">고객</dt><dd style="margin: 0"><a href="{{ $sel['customerHref'] }}" style="color: #141413; text-decoration: underline">{{ $sel['customer'] }}</a>@if ($sel['customerNoShows']) · 노쇼 {{ $sel['customerNoShows'] }}@endif</dd>
          <dt style="color: #66625B">시술 일시</dt><dd style="margin: 0">{{ $sel['when'] }}</dd>
          <dt style="color: #66625B">기한</dt><dd style="margin: 0; font-weight: 700; color: #A3301A">{{ $sel['due'] ?? '-' }}</dd>
        </dl>
        <div style="display: flex; flex-direction: column">
          @foreach ($sel['tl'] as $i => $t)
            <div style="display: flex; gap: 10px">
              <span style="display: flex; flex-direction: column; align-items: center"><span style="width: 10px; height: 10px; border-radius: 50%; margin-top: 4px; background: {{ $t['step'] === 2 ? '#FF5A36' : ($t['step'] === 1 ? '#55524C' : '#D9D4CB') }}"></span><span style="width: 2px; flex: 1; background: {{ $loop->last ? 'transparent' : '#E4E0D8' }}"></span></span>
              <span style="display: flex; flex-direction: column; gap: 2px; padding-bottom: 12px"><span style="font-size: 13px; font-weight: 700; {{ $t['step'] === 0 ? 'color: #A8A39A' : '' }}">{{ $t['k'] }}</span><span style="font-size: 12px; color: #66625B">{{ $t['v'] }}</span></span>
            </div>
          @endforeach
        </div>

        <div style="display: flex; flex-direction: column; gap: 6px">
          <span style="font-size: 13px; font-weight: 700">{{ $sel['proofLabel'] }}</span>
          @if ($sel['proofImages'])
            <div style="display: flex; gap: 6px; flex-wrap: wrap">
              @foreach ($sel['proofImages'] as $i => $u)<a href="{{ $u }}" target="_blank" rel="noopener" aria-label="증빙 사진 {{ $i + 1 }} 크게 보기"><img src="{{ $u }}" alt="증빙 사진 {{ $i + 1 }}" style="width: 64px; height: 64px; border-radius: 8px; object-fit: cover; background: #D9D4CB; display: block"></a>@endforeach
            </div>
          @endif
          <span style="font-size: 12px; line-height: 1.6; color: #55524C; white-space: pre-line">{{ $sel['proofText'] ?: '적은 내용이 없어요' }}</span>
          @if ($sel['chatHref'])<a href="{{ $sel['chatHref'] }}" style="font-size: 12px; font-weight: 700; color: #1F4F99">상담 채팅 보기(열람 사유 필요)</a>@endif
        </div>
        @if ($sel['replyLabel'])
          <div style="padding: 12px; border-radius: 12px; background: #F4F2EE; display: flex; flex-direction: column; gap: 4px">
            <span style="font-size: 12px; color: #66625B">{{ $sel['replyLabel'] }}</span>
            <span style="font-size: 13px; line-height: 1.6; white-space: pre-line">{{ $sel['replyText'] ?: ($sel['status'] === 'appeal' ? '아직 소명이 없어요' : '적은 내용이 없어요') }}</span>
            @if ($sel['replyImages'])
              <div style="display: flex; gap: 6px; flex-wrap: wrap">
                @foreach ($sel['replyImages'] as $i => $u)<a href="{{ $u }}" target="_blank" rel="noopener" aria-label="소명 사진 {{ $i + 1 }} 크게 보기"><img src="{{ $u }}" alt="소명 사진 {{ $i + 1 }}" style="width: 64px; height: 64px; border-radius: 8px; object-fit: cover; background: #D9D4CB; display: block"></a>@endforeach
              </div>
            @endif
          </div>
        @endif
        @if ($sel['decisionMemo'])<span style="font-size: 12px; color: #66625B; white-space: pre-line">판정 사유: {{ $sel['decisionMemo'] }}</span>@endif

        {{-- 판정: 운영 차례(판정 대기)일 때만. 화면을 연 때의 상태(expect)와 지금 상태가 다르면 서버가 거절한다 --}}
        @if ($canDecide && $sel['verdicts'])
          <form method="POST" action="{{ $sel['decideAction'] }}" style="display: flex; flex-direction: column; gap: 8px" onsubmit="return confirm('이 판정으로 처리할까요? 양쪽 채팅에 안내가 남아요.')">@csrf
            <input type="hidden" name="expect" value="{{ $sel['status'] }}">
            <input type="hidden" name="tab" value="{{ $tab }}"><input type="hidden" name="st" value="{{ $st }}">
            @if ($page > 1)<input type="hidden" name="page" value="{{ $page }}">@endif
            <label style="display: flex; flex-direction: column; gap: 6px; font-size: 13px; font-weight: 700">판정 사유 <textarea name="memo" rows="2" required maxlength="500" placeholder="양쪽에게 보이는 사유예요" style="border-radius: 10px; border: 1px solid #D9D4CB; padding: 10px 12px; font-size: 13px; font-weight: 400; line-height: 1.5; resize: none">{{ old('memo') }}</textarea></label>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px">
              @foreach ($sel['verdicts'] as $key => $label)
                <button type="submit" name="verdict" value="{{ $key }}" style="height: 44px; border-radius: 10px; font-size: 14px; font-weight: 700; {{ $loop->last ? 'border: 0; background: #141413; color: #FFFFFF' : 'border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413' }}">{{ $label }}</button>
              @endforeach
            </div>
            <span style="font-size: 12px; color: #66625B">{{ $sel['after'] }}</span>
          </form>
        @elseif (in_array($sel['status'], ['waiting', 'appeal', 'requested']))
          <span style="font-size: 12px; color: #66625B">{{ $sel['status'] === 'appeal' ? '고객 소명 기한이 지나거나 소명이 들어오면 판정할 수 있어요(기한 안 소명이 없으면 노쇼로 인정돼요).' : '작가 응답 기한이 지나거나 작가가 분쟁을 접수하면 판정할 수 있어요.' }}</span>
        @endif
        @error('verdict')<span style="font-size: 12px; color: #A3301A">{{ $message }}</span>@enderror

        {{-- 운영 도구(F13): 인정된 노쇼 취소 · 작가 응답 / 고객 소명 기한 변경 --}}
        @if ($canDecide && $sel['canUndoNoShow'])
          <form method="POST" action="{{ $sel['toolAction'] }}" style="display: flex; gap: 6px" onsubmit="return confirm('노쇼 인정을 취소하고 예약을 확정 상태로 되돌릴까요?')">@csrf
            <input type="hidden" name="tool" value="noshow_undo"><input type="hidden" name="case_id" value="{{ $sel['rawId'] }}">
            <input name="memo" required maxlength="300" placeholder="취소 사유" style="flex: 1; {{ $input }}">
            <button type="submit" style="height: 32px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9D4CB; background: #FFFFFF; font-size: 12px; font-weight: 700">노쇼 취소</button>
          </form>
        @endif
        @if ($canDecide && $sel['canChangeDue'])
          <form method="POST" action="{{ $sel['toolAction'] }}" style="display: flex; gap: 6px; flex-wrap: wrap">@csrf
            <input type="hidden" name="tool" value="due"><input type="hidden" name="case_id" value="{{ $sel['rawId'] }}">
            <input type="datetime-local" name="due" required value="{{ $sel['dueInput'] }}" style="{{ $input }}">
            <input name="memo" required maxlength="300" placeholder="변경 사유" style="flex: 1; min-width: 100px; {{ $input }}">
            <button type="submit" style="height: 32px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9D4CB; background: #FFFFFF; font-size: 12px; font-weight: 700">{{ $sel['kind'] === 'noshow' ? '소명 기한 변경' : '응답 기한 변경' }}</button>
          </form>
        @endif
        @error('tool')<span style="font-size: 12px; color: #A3301A">{{ $message }}</span>@enderror
      </aside>
      @endif
    </section>
    @include('admin.partials.terms')
  </div>
@endsection
