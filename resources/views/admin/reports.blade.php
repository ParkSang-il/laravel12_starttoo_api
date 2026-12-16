@extends('admin.layouts.app')
@section('title', '신고함')
@section('content')
@php
  $th = 'text-align: left; padding: 12px 14px; font-size: 12px; font-weight: 500; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap';
  $td = 'padding: 12px 14px; font-size: 13px; border-bottom: 1px solid #F0EDE7; white-space: nowrap';
  $redPill = \App\Support\AdminUi::pill('red');
@endphp
  {{-- 처리 방법(숨김 · 제재 · 조치 없음)에 따라 안내 · 제재 종류 · 알림 문구를 바꾼다(스크립트 없이 선택 상태로) --}}
  <style>
    .rp-act input { position: absolute; opacity: 0; pointer-events: none }
    .rp-act label { height: 36px; padding: 0 14px; border-radius: 18px; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center; cursor: pointer; background: #FFFFFF; color: #55524C; border: 1px solid #E4E0D8 }
    .rp-act input:checked + label { background: #141413; color: #FFFFFF; border-color: #141413 }
    .rp-act input:disabled + label { opacity: 0.45; cursor: not-allowed }
    .rp-act input:focus-visible + label { outline: 2px solid #FF5A36; outline-offset: 2px }
    .rp-when { display: none }
    .rp-form:has(#rp-act-hide:checked) .rp-when-hide,
    .rp-form:has(#rp-act-sanction:checked) .rp-when-sanction,
    .rp-form:has(#rp-act-dismiss:checked) .rp-when-dismiss,
    .rp-form:has(#rp-act-hide:checked) .rp-when-resolved,
    .rp-form:has(#rp-act-sanction:checked) .rp-when-resolved { display: block }
  </style>

  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 18px">
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">신고함</h1>
        <p style="margin: 0; font-size: 14px; color: #66625B">모든 신고를 한곳에서 처리해요. 미성년자 · 사진 · 개인정보 신고는 맨 위에, 24시간 기한과 함께 보여요.</p>
      </div>
      @if ($filtered)
        <div style="display: flex; flex-wrap: wrap; gap: 8px"><a href="{{ route('admin.reports') }}" class="btn-a" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">전체 신고 보기</a></div>
      @endif
    </header>
    <div role="tablist" aria-label="처리 상태" style="display: flex; flex-wrap: wrap; gap: 6px">
      @foreach ($states as $t)
        <a href="{{ $t['href'] }}" class="btn-a" role="tab" style="{{ $t['style'] }}">{{ $t['label'] }}</a>
      @endforeach
    </div>
    <div aria-label="대상 종류" style="display: flex; flex-wrap: wrap; gap: 6px">
      @foreach ($kinds as $k)
        <a href="{{ $k['href'] }}" class="btn-a" aria-pressed="{{ $k['on'] ? 'true' : 'false' }}" style="{{ $k['style'] }}">{{ $k['label'] }}</a>
      @endforeach
    </div>

    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 3 1 520px; min-width: 0; overflow: hidden">
        <div style="overflow-x: auto">
          <table style="width: 100%; min-width: 680px; border-collapse: collapse">
            <thead><tr>@foreach (['접수', '사유 · 대상', '대상 종류', '신고 수', '상태'] as $c)<th style="{{ $th }}">{{ $c }}</th>@endforeach</tr></thead>
            <tbody>
              @forelse ($rows as $r)
                <tr style="{{ $r['rowStyle'] }}">
                  <td style="{{ $td }}; color: #66625B">{{ $r['date'] }}</td>
                  <td style="padding: 12px 14px; border-bottom: 1px solid #F0EDE7">
                    <a href="{{ $r['href'] }}" class="btn-a" style="padding: 0; border: 0; background: none; text-align: left; display: flex; flex-direction: column; align-items: flex-start; gap: 4px; height: auto">
                      <span style="display: flex; gap: 6px; align-items: center; flex-wrap: wrap">
                        @if ($r['urgent'])<span style="{{ $redPill }}">{{ $r['urgent'] }}</span>@endif
                        <strong style="font-size: 14px; color: #141413">{{ $r['reason'] }}</strong>
                        @if ($r['badge'])<span style="{{ $redPill }}">{{ $r['badge'] }}</span>@endif
                      </span>
                      <span style="font-size: 12px; font-weight: 400; color: #66625B">{{ $r['target'] }}</span>
                      @if ($r['due'])<span style="font-size: 12px; font-weight: 700; color: {{ $r['due']['late'] ? '#A3301A' : '#66625B' }}">{{ $r['due']['label'] }}{{ $r['due']['late'] ? ' · 지남' : '' }}</span>@endif
                    </a>
                  </td>
                  <td style="{{ $td }}">{{ $r['kind'] }}</td>
                  <td style="{{ $td }}">{{ $r['count'] }}</td>
                  <td style="{{ $td }}"><span style="{{ $r['pill'] }}">{{ $r['state'] }}</span></td>
                </tr>
              @empty
                <tr><td colspan="5" style="padding: 32px 16px; font-size: 14px; color: #66625B; text-align: center">이 조건에 맞는 신고가 없어요.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        <div style="padding: 14px 20px; display: flex; justify-content: flex-end">@include('admin.partials.pages')</div>
      </div>

      @if ($sel)
      <aside aria-label="신고 상세" style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 2 1 340px; min-width: 0; padding: 18px; box-sizing: border-box; display: flex; flex-direction: column; gap: 14px">
        <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center">
          <span style="font-size: 12px; color: #66625B">{{ $sel['id'] }}</span>
          @if ($sel['urgent'])<span style="{{ $redPill }}">{{ $sel['urgent'] }}</span>@endif
          @if ($sel['badge'])<span style="{{ $redPill }}">{{ $sel['badge'] }}</span>@endif
          <span style="{{ $sel['pill'] }}">{{ $sel['state'] }}</span>
        </div>
        <h2 style="margin: 0; font-size: 18px; font-weight: 700">{{ $sel['reason'] }}</h2>
        @if ($sel['moneyNote'])<span style="font-size: 12px; color: #66625B; line-height: 1.5">{{ $sel['moneyNote'] }}</span>@endif
        <dl style="margin: 0; display: grid; grid-template-columns: 88px 1fr; gap: 8px 12px; font-size: 13px">
          <dt style="color: #66625B">대상</dt>
          <dd style="margin: 0; font-weight: 700; overflow-wrap: anywhere">{{ $sel['target'] }}<span style="display: block; font-weight: 400"><a href="{{ $sel['authorHref'] }}" style="color: #141413; text-decoration: underline; text-underline-offset: 3px">{{ $sel['author'] }}</a> · <a href="{{ $sel['authorReportsHref'] }}" style="color: #1F4F99; font-weight: 700">받은 신고 전체</a></span></dd>
          <dt style="color: #66625B">신고자</dt>
          <dd style="margin: 0"><a href="{{ $sel['reporterHref'] }}" style="color: #141413; text-decoration: underline; text-underline-offset: 3px">{{ $sel['reporter'] }}</a></dd>
          <dt style="color: #66625B">신고 내용</dt>
          <dd style="margin: 0; line-height: 1.6; white-space: pre-line; overflow-wrap: anywhere">{{ $sel['details'] }}</dd>
        </dl>

        <div style="padding: 12px; border-radius: 12px; background: #F4F2EE; display: flex; gap: 12px; align-items: flex-start">
          @if ($sel['images'])
            <a href="{{ $sel['images'][0] }}" target="_blank" rel="noopener" style="flex-shrink: 0"><img src="{{ $sel['images'][0] }}" alt="대상 사진" style="width: 64px; height: 64px; border-radius: 10px; object-fit: cover; display: block"></a>
          @endif
          <span style="display: flex; flex-direction: column; gap: 4px; min-width: 0; flex: 1">
            <span style="font-size: 12px; color: #66625B">대상 미리보기 · 접수 때 내용</span>
            @if ($sel['lock'])
              <span style="font-size: 13px; font-weight: 700; color: #55524C">{{ $sel['lock']['what'] }}은 잠겨 있어요</span>
              @if ($sel['lock']['can'])
                <span style="font-size: 12px; color: #66625B; line-height: 1.5">「신고 처리」 사유로 열람을 기록하면 30분 동안 볼 수 있어요(감사 로그 · 계좌 · 전화번호는 가려요).</span>
                <form method="POST" action="{{ $sel['lock']['action'] }}" style="display: contents">@csrf<input type="hidden" name="reason" value="신고 처리"><button type="submit" style="align-self: flex-start; height: 32px; padding: 0 12px; border-radius: 8px; border: 0; background: #141413; color: #FFFFFF; font-size: 12px; font-weight: 700">사유 기록하고 열람</button></form>
              @else
                <span style="font-size: 12px; color: #66625B">열람은 채팅 열람 권한이 있는 운영자만 할 수 있어요.</span>
              @endif
            @else
              <span style="font-size: 13px; line-height: 1.55; white-space: pre-line; overflow-wrap: anywhere">{{ $sel['excerpt'] }}</span>
              @if (count($sel['images']) > 1)
                <span style="display: flex; gap: 6px">@foreach (array_slice($sel['images'], 1) as $img)<a href="{{ $img }}" target="_blank" rel="noopener"><img src="{{ $img }}" alt="대상 사진" style="width: 40px; height: 40px; border-radius: 8px; object-fit: cover; display: block"></a>@endforeach</span>
              @endif
            @endif
            <span style="display: flex; flex-wrap: wrap; gap: 10px">
              @if ($sel['targetHref'])<a href="{{ $sel['targetHref'] }}" style="font-size: 12px; font-weight: 700; color: #B93415">원래 화면에서 보기</a>@endif
              @if ($sel['publicHref'])<a href="{{ $sel['publicHref'] }}" target="_blank" rel="noopener" style="font-size: 12px; font-weight: 700; color: #1F4F99">공개 페이지</a>@endif
            </span>
          </span>
        </div>

        {{-- 중고거래: 그 글의 거래 채팅 기록(분쟁 판단용) · 처리 기한 --}}
        @if ($sel['tradeLog'])
          <div style="padding: 12px; border-radius: 12px; background: #F7F5F1; display: flex; flex-direction: column; gap: 10px">
            <span style="font-size: 12px; color: #66625B">거래 채팅 기록 · 최근 방 5개 · 방마다 최근 20개 · 계좌 · 전화번호는 가려요</span>
            @foreach ($sel['tradeLog'] as $room)
              <div style="display: flex; flex-direction: column; gap: 4px">
                <span style="font-size: 13px; font-weight: 700">{{ $room['title'] }}</span>
                <p style="margin: 0; font-size: 13px; line-height: 1.6; white-space: pre-line; overflow-wrap: anywhere">{{ implode("\n", $room['lines']) ?: '(메시지 없음)' }}</p>
              </div>
            @endforeach
          </div>
        @endif
        @if ($sel['due'])
          <div style="padding: 12px 14px; border-radius: 10px; background: {{ $sel['due']['late'] ? '#FBEBEB' : '#F7F5F1' }}; font-size: 13px; line-height: 1.6">
            <strong style="color: {{ $sel['due']['late'] ? '#A3301A' : '#141413' }}">처리 {{ $sel['due']['label'] }}{{ $sel['due']['late'] ? ' · 지났어요' : '' }}</strong><br>
            절차: ① 거래 채팅 기록 확인 → ② 판매자 소명(회원에게 1:1 문의로 소명해 달라고 안내) → ③ 중고거래 정지 또는 조치 없음.
          </div>
        @endif

        <div style="display: flex; flex-direction: column; gap: 6px">
          <span style="font-size: 13px; font-weight: 700">같은 대상 다른 신고 {{ $sel['otherCount'] }}건</span>
          @foreach ($sel['others'] as $o)
            <span style="font-size: 12px; color: #55524C">{{ $o }}</span>
          @endforeach
          @if ($sel['otherCount'] > count($sel['others']))<span style="font-size: 12px; color: #66625B">외 {{ $sel['otherCount'] - count($sel['others']) }}건</span>@endif
        </div>

        @if (! $sel['open'])
          <span style="font-size: 12px; color: #66625B; line-height: 1.5">이미 처리된 신고예요. 처리 기록은 감사 로그에서 볼 수 있어요.</span>
        @elseif ($sel['block'])
          <span style="padding: 10px 12px; border-radius: 10px; background: #F4F2EE; font-size: 12px; color: #55524C; line-height: 1.5">{{ $sel['block'] }}</span>
        @elseif (! $sel['canAct'])
          <span style="padding: 10px 12px; border-radius: 10px; background: #F4F2EE; font-size: 12px; color: #55524C; line-height: 1.5">이 신고를 처리할 권한이 없어요.</span>
        @else
          <form method="POST" action="{{ $sel['resolveAction'] }}" class="rp-form" style="display: flex; flex-direction: column; gap: 14px">
            @csrf
            <fieldset style="border: 0; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 6px">
              <legend style="font-size: 13px; font-weight: 700; padding: 0; margin-bottom: 6px">처리</legend>
              <div class="rp-act" role="radiogroup" aria-label="처리 방법" style="display: flex; flex-wrap: wrap; gap: 6px">
                @foreach ($sel['acts'] as $a)
                  <input type="radio" name="act" id="rp-act-{{ $a['key'] }}" value="{{ $a['key'] }}" @checked($a['on']) @disabled(! $a['ok'])>
                  <label for="rp-act-{{ $a['key'] }}" title="{{ $a['ok'] ? '' : $a['off'] }}">{{ $a['label'] }}</label>
                @endforeach
              </div>
              @foreach ($sel['acts'] as $a)
                <span class="rp-when rp-when-{{ $a['key'] }}" style="font-size: 12px; color: #66625B; line-height: 1.5">{{ $a['hint'] }}</span>
              @endforeach
              @if ($sel['openNote'])<span style="font-size: 12px; color: #7A4F00; line-height: 1.5">{{ $sel['openNote'] }}</span>@endif
            </fieldset>
            <label class="rp-when rp-when-sanction" style="font-size: 13px; font-weight: 700">
              <span style="display: block; margin-bottom: 6px">제재 종류 · 기간</span>
              <select name="penalty" style="width: 100%; height: 40px; padding: 0 10px; border-radius: 10px; border: 1px solid #D9D4CB; font-size: 13px; font-weight: 400; background: #FFFFFF">
                @foreach ($sel['penalties'] as $p)
                  <option value="{{ $p['value'] }}" @disabled(! $p['ok'])>{{ $p['label'] }}{{ $p['ok'] ? '' : ' · 권한 없음' }}</option>
                @endforeach
              </select>
            </label>
            <label style="display: flex; flex-direction: column; gap: 6px; font-size: 13px; font-weight: 700">
              <span>사유 <span style="font-weight: 400; color: #A3301A">필수</span></span>
              <textarea name="reason" rows="2" required maxlength="500" placeholder="처리 사유를 적어 주세요(감사 로그에 남아요)" style="border-radius: 10px; border: 1px solid #D9D4CB; padding: 10px 12px; font-size: 13px; font-weight: 400; line-height: 1.5; resize: none">{{ old('reason') }}</textarea>
            </label>
            <label style="min-height: 40px; display: flex; gap: 10px; align-items: flex-start; font-size: 13px; color: #141413; cursor: pointer">
              <input type="checkbox" name="notify" value="1" checked style="width: 20px; height: 20px; margin: 0; flex-shrink: 0; accent-color: #141413">
              <span style="display: flex; flex-direction: column; gap: 2px">
                <span style="font-weight: 700">신고자에게 결과 알림</span>
                <span class="rp-when rp-when-resolved" style="color: #66625B">「{{ $sel['resultText']['resolved'] }}」</span>
                <span class="rp-when rp-when-dismiss" style="color: #66625B">「{{ $sel['resultText']['dismissed'] }}」</span>
              </span>
            </label>
            <button type="submit" data-confirm="같은 대상의 미처리 신고 {{ $sel['pendingCount'] }}건을 함께 처리할까요?" style="height: 44px; border-radius: 10px; border: 0; background: #141413; color: #FFFFFF; font-size: 14px; font-weight: 700">처리하기</button>
          </form>
        @endif
      </aside>
      @endif
    </section>
    @include('admin.partials.terms')
  </div>
@endsection
