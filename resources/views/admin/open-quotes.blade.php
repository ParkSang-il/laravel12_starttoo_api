@extends('admin.layouts.app')
@section('title', '오픈견적')
@section('content')
@php
  $btn = 'height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; gap: 6px';
  $th = 'text-align: left; padding: 12px 14px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap';
  $td = 'padding: 13px 14px; font-size: 13px; border-bottom: 1px solid #F0EDE7; white-space: nowrap';
@endphp
  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 22px">
    @include('admin.partials.flash')
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">오픈견적</h1>
        <p style="margin: 0; font-size: 14px; color: #66625B">고객이 올린 오픈견적과 작가가 보낸 견적을 보고, 커버업 판정 · 숨김 · 마감을 처리해요. 신고는 신고함에서 처리해요.</p>
      </div>
      <div style="display: flex; flex-wrap: wrap; gap: 8px">
        <a href="{{ \App\Support\AdminUi::url(['days' => $days === 7 ? 30 : null]) }}" class="btn-a" style="{{ $btn }}; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">최근 {{ $days }}일 ▾</a>
        @if (Route::has('admin.rules'))<a href="{{ route('admin.rules') }}" class="btn-a" style="{{ $btn }}; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">오픈견적 설정값</a>@endif
      </div>
    </header>

    <section style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px">
      @foreach ($kpis as [$label, $value, $sub])
        <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 16px; display: flex; flex-direction: column; gap: 6px"><span style="font-size: 12px; color: #66625B">{{ $label }}</span><strong style="font-size: 24px; font-weight: 900">{{ $value }}</strong><span style="font-size: 12px; color: #66625B">{{ $sub }}</span></div>
      @endforeach
    </section>

    <section style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 16px 18px; display: flex; flex-direction: column; gap: 10px">
      <div style="display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: 6px"><h2 style="margin: 0; font-size: 16px; font-weight: 700">지역별 공급</h2><span style="font-size: 12px; color: #66625B">작가 수가 적은데 요청이 많은 지역은 작가 유치 대상이에요</span></div>
      <div style="display: flex; flex-wrap: wrap; gap: 8px">
        @forelse ($regions as $g)
          <span style="{{ $g['style'] }}"><strong style="font-size: 13px">{{ $g['name'] }}</strong><span style="font-size: 12px">요청 {{ $g['req'] }} · 작가 {{ $g['artists'] }} · 견적 받은 비율 {{ $g['rate'] }}</span></span>
        @empty
          <span style="font-size: 13px; color: #66625B">최근 {{ $days }}일 동안 올라온 오픈견적이 없어요.</span>
        @endforelse
      </div>
    </section>

    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 3 1 560px; min-width: 0; overflow: hidden">
        <div role="tablist" style="padding: 14px 16px; display: flex; flex-wrap: wrap; gap: 6px; border-bottom: 1px solid #E4E0D8">
          @foreach ($tabs as $t)<a href="{{ $t['href'] }}" class="btn-a" role="tab" style="{{ $t['style'] }}">{{ $t['label'] }}</a>@endforeach
        </div>
        <div style="overflow-x: auto">
          <table style="width: 100%; min-width: 760px; border-collapse: collapse">
            <thead><tr>@foreach (['올린 시각', '요청', '지역', '고객', '견적', '고객 반응', '남은 기간', '상태'] as $c)<th style="{{ $th }}">{{ $c }}</th>@endforeach</tr></thead>
            <tbody>
              @forelse ($rows as $r)
                <tr style="{{ $r['rowStyle'] }}">
                  <td style="{{ $td }}; color: #66625B">{{ $r['date'] }}</td>
                  <td style="{{ $td }}; font-size: 14px"><a href="{{ $r['href'] }}" class="btn-a" style="padding: 0; border: 0; background: none; font-size: 14px; font-weight: 700; color: #141413; text-align: left">{{ $r['title'] }}</a>@if ($r['report']) <a href="{{ $r['report']['href'] }}" style="height: 26px; padding: 0 10px; border-radius: 13px; background: #FDE4DE; color: #A3301A; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; text-decoration: none">{{ $r['report']['label'] }}</a>@endif @if ($r['urgent']) <span style="{{ $r['urgentPill'] }}">{{ $r['urgent'] }}</span>@endif</td>
                  <td style="{{ $td }}">{{ $r['region'] }}</td>
                  <td style="{{ $td }}">{{ $r['customer'] }}</td>
                  <td style="{{ $td }}">{{ $r['quotes'] }}</td>
                  <td style="{{ $td }}">{{ $r['reacted'] }}</td>
                  <td style="{{ $td }}">{{ $r['left'] }}</td>
                  <td style="{{ $td }}"><span style="{{ $r['pill'] }}">{{ $r['state'] }}</span></td>
                </tr>
              @empty
                <tr><td colspan="8" style="padding: 32px 16px; font-size: 14px; color: #66625B; text-align: center">해당하는 오픈견적이 없어요.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        <div style="padding: 12px 16px">@include('admin.partials.pages', ['pages' => $pages])</div>
      </div>

      @if ($sel)
      <aside style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 2 1 360px; min-width: 0; padding: 22px; display: flex; flex-direction: column; gap: 16px">
        <div style="display: flex; justify-content: space-between; align-items: center"><h2 style="margin: 0; font-size: 17px; font-weight: 700">오픈견적 상세 · {{ $sel['id'] }}</h2><span style="{{ $sel['pill'] }}">{{ $sel['state'] }}</span></div>
        <dl style="margin: 0; display: grid; grid-template-columns: auto 1fr; gap: 8px 16px; font-size: 13px">
          <dt style="color: #66625B">요청</dt><dd style="margin: 0; font-weight: 700">{{ $sel['title'] }}</dd>
          <dt style="color: #66625B">지역 · 예산</dt><dd style="margin: 0">{{ $sel['region'] }} · {{ $sel['budget'] }}</dd>
          <dt style="color: #66625B">고객</dt><dd style="margin: 0">@if ($sel['customerHref'])<a href="{{ $sel['customerHref'] }}" style="color: #141413; text-decoration: underline">{{ $sel['customer'] }}</a>@else{{ $sel['customer'] }} <span style="color: #66625B">(원문 보기는 사유 입력)</span>@endif</dd>
          <dt style="color: #66625B">기간</dt><dd style="margin: 0">{{ $sel['period'] }}</dd>
          @if ($sel['cover'])<dt style="color: #66625B">커버업 판정</dt><dd style="margin: 0">{{ $sel['cover'] }}</dd>@endif
          <dt style="color: #66625B">신고</dt><dd style="margin: 0">@if ($sel['report'])<a href="{{ $sel['report']['href'] }}" style="height: 30px; padding: 0 12px; border-radius: 15px; background: #FDE4DE; color: #A3301A; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; text-decoration: none">{{ $sel['report']['label'] }}</a>@else<span style="color: #66625B">없음</span>@endif</dd>
          @if ($sel['hiddenReason'])<dt style="color: #66625B">숨김 사유</dt><dd style="margin: 0">{{ $sel['hiddenReason'] }}</dd>@endif
        </dl>

        <div style="display: flex; flex-direction: column; gap: 8px">
          <span style="font-size: 12px; color: #66625B">요청 사진 · 내용</span>
          @if ($sel['opened'])
            <span style="padding: 8px 10px; border-radius: 8px; background: #F4F2EE; font-size: 12px; color: #55524C">{{ $sel['grantText'] }}</span>
            <div style="display: flex; flex-wrap: wrap; gap: 6px">
              @forelse ($sel['photos'] as $p)<a href="{{ $p }}" target="_blank" rel="noopener"><img src="{{ $p }}" alt="요청 사진" style="width: 64px; height: 64px; border-radius: 8px; object-fit: cover"></a>@empty<span style="font-size: 12px; color: #66625B">{{ $sel['photosDeleted'] ? '사진이 삭제됐어요' : '사진 없음' }}</span>@endforelse
            </div>
            <p style="margin: 0; padding: 12px; border-radius: 10px; background: #F7F5F1; font-size: 13px; line-height: 1.6; white-space: pre-line">{{ $sel['memo'] }}</p>
          @elseif ($canOpen)
            <span style="font-size: 13px; color: #66625B">사진 {{ $sel['photoCount'] }}장 · 내용은 잠겨 있어요. 열람 사유를 고르면 30분 동안 볼 수 있어요.</span>
            <form method="POST" action="{{ $sel['openAction'] }}" style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center">@csrf
              <select name="reason" style="height: 36px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 13px">@foreach ($viewReasons as $v)<option>{{ $v }}</option>@endforeach</select>
              <button type="submit" style="height: 36px; padding: 0 14px; border-radius: 8px; border: 0; background: #141413; color: #FFFFFF; font-size: 13px; font-weight: 700">사유 기록하고 열람</button>
            </form>
          @else
            <span style="font-size: 12px; color: #66625B">원문 열람은 운영자 이상만 할 수 있어요.</span>
          @endif
          <span style="font-size: 11px; color: #77736B">사진은 마감 30일 뒤 자동 삭제 · 열람은 감사 로그에 남아요</span>
        </div>

        <div style="display: flex; flex-direction: column; gap: 8px">
          <span style="font-size: 13px; font-weight: 700">받은 견적 {{ count($sel['quotes']) }}건</span>
          @foreach ($sel['quotes'] as $q)
            <div style="padding: 10px 12px; border-radius: 10px; border: 1px solid #E4E0D8; display: flex; align-items: center; gap: 10px; font-size: 13px">
              <span style="flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px"><strong>{{ $q['artist'] }}</strong><span style="color: #66625B">{{ $q['detail'] }}</span>
                @if ($q['chatHref'] || $q['bookingHref'])
                  <span style="display: flex; gap: 10px; font-size: 12px">
                    @if ($q['chatHref'])<a href="{{ $q['chatHref'] }}" style="color: #1F5FA8; font-weight: 700">연결 상담 채팅 보기</a>@endif
                    @if ($q['bookingHref'])<a href="{{ $q['bookingHref'] }}" style="color: #1F5FA8; font-weight: 700">예약 보기</a>@endif
                  </span>
                @endif
              </span>
              <span style="{{ $q['pill'] }}">{{ $q['state'] }}</span>
              @if ($canAct)
                <form method="POST" action="{{ $q['action'] }}" style="display: flex; gap: 4px">@csrf
                  <input type="hidden" name="action" value="{{ $q['hidden'] ? 'quote_unhide' : 'quote_hide' }}"><input type="hidden" name="quote_id" value="{{ $q['id'] }}">
                  <input name="reason" required maxlength="300" placeholder="사유" style="width: 90px; height: 30px; padding: 0 8px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px">
                  <button type="submit" style="height: 30px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9D4CB; background: #FFFFFF; font-size: 12px; font-weight: 700">{{ $q['hidden'] ? '해제' : '숨김' }}</button>
                </form>
              @endif
            </div>
          @endforeach
        </div>

        @if ($canAct)
        <form method="POST" action="{{ $sel['actAction'] }}" style="display: flex; flex-direction: column; gap: 8px">@csrf
          <span style="font-size: 14px; font-weight: 700">조치</span>
          <div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 6px">
            @foreach ($actions as $key => $label)
              <label style="min-height: 38px; padding: 0 8px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px; font-weight: 700; display: flex; align-items: center; gap: 6px"><input type="radio" name="action" value="{{ $key }}" required>{{ $label }}</label>
            @endforeach
          </div>
          <textarea name="reason" rows="2" required maxlength="300" placeholder="처리 사유(고객 · 작가에게 알림으로 보내요)" style="border-radius: 10px; border: 1px solid #D9D4CB; padding: 10px; font-size: 13px; resize: none"></textarea>
          <button type="submit" style="height: 42px; border-radius: 10px; border: 0; background: #141413; color: #FFFFFF; font-size: 14px; font-weight: 700">조치 적용</button>
          <span style="font-size: 12px; color: #66625B; line-height: 1.5">처리 결과는 고객 · 관련 작가에게 알림으로 가고 감사 로그에 남아요. 견적을 숨기면 고객 화면에서 내려가고 문의 · 예약을 막아요.</span>
        </form>
        @endif
      </aside>
      @endif
    </section>
    @include('admin.partials.terms')
  </div>
@endsection
