@extends('admin.layouts.app')
@section('title', '예약')
@section('content')
@php
  $th = 'text-align: left; padding: 12px 14px; font-size: 12px; font-weight: 500; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap';
  $td = 'padding: 12px 14px; font-size: 13px; border-bottom: 1px solid #F0EDE7; white-space: nowrap';
@endphp
  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 18px">
    @include('admin.partials.flash')
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">예약</h1>
        <p style="margin: 0; font-size: 14px; color: #66625B">대금은 고객과 작가가 직접 주고받아요. 노쇼 · 시술 완료 확인은 <a href="{{ route('admin.booking-checks') }}" style="color: #141413; font-weight: 700; text-decoration: underline">「예약 확인 건」</a>에서 처리해요.</p>
      </div>
      <form method="GET" action="{{ route('admin.direct-bookings') }}" style="display: flex">
        @if ($st !== '전체')<input type="hidden" name="st" value="{{ $st }}">@endif
        @if ($member)<input type="hidden" name="member" value="{{ $member }}">@endif
        <label style="height: 40px; min-width: 260px; padding: 0 12px; border-radius: 10px; border: 1px solid #D9D4CB; background: #FFFFFF; display: flex; align-items: center; gap: 8px">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#66625B" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
          <span style="position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0)">예약 검색</span>
          <input type="search" name="q" value="{{ $q }}" maxlength="40" placeholder="예약 # · 회원 # · 상점 이름" style="flex: 1; min-width: 0; border: 0; outline: none; background: none; font-size: 14px; color: #141413">
        </label>
      </form>
    </header>
    <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center">
      @foreach ($states as $c)<a href="{{ $c['href'] }}" class="btn-a" aria-pressed="{{ $c['label'] === $st ? 'true' : 'false' }}" style="{{ $c['style'] }}">{{ $c['label'] }}</a>@endforeach
      {{-- 회원 상세 「예약」에서 왔을 때: 회원 필터 표시 · 해제 --}}
      @if ($member)
        <a href="{{ route('admin.direct-bookings', request()->except('member', 'page', 'sel')) }}" class="btn-a" style="margin-left: auto; height: 32px; padding: 0 12px; border-radius: 16px; background: #141413; color: #FFFFFF; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center">{{ \App\Support\AdminUi::ref('U', $member) }} 예약만 · 해제</a>
      @endif
    </div>

    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 3 1 560px; min-width: 0; overflow: hidden">
        <div style="overflow-x: auto">
          <table style="width: 100%; min-width: 900px; border-collapse: collapse">
            <thead><tr>@foreach (['예약', '작업', '작가', '상점', '고객', '시술 일시', '상태', '확인 건'] as $c)<th style="{{ $th }}">{{ $c }}</th>@endforeach</tr></thead>
            <tbody>
              @foreach ($rows as $r)
                <tr style="{{ $r['rowStyle'] }}">
                  <td style="{{ $td }}"><a href="{{ $r['href'] }}" class="btn-a" style="padding: 0; border: 0; background: none; font-size: 14px; font-weight: 700; color: #141413">{{ $r['id'] }}</a></td>
                  <td style="{{ $td }}; white-space: normal">{{ $r['work'] }}</td>
                  <td style="{{ $td }}">{{ $r['artist'] }}</td>
                  <td style="{{ $td }}">{{ $r['shop'] }}</td>
                  <td style="{{ $td }}">{{ $r['customer'] }}</td>
                  <td style="{{ $td }}">{{ $r['when'] }}</td>
                  <td style="{{ $td }}"><span style="{{ $r['pill'] }}">{{ $r['state'] }}</span></td>
                  <td style="{{ $td }}">@if ($r['check'])<a href="{{ $r['checkHref'] }}" style="font-weight: 700; color: #1F4F99">{{ $r['check'] }}</a>@endif</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
        @if (!$rows)<p style="margin: 0; padding: 28px; text-align: center; font-size: 14px; color: #66625B">이 상태의 예약이 없어요</p>@endif
        <div style="padding: 12px 16px">@include('admin.partials.pages', ['pages' => $pages])</div>
      </div>

      @if ($sel)
      <aside style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 2 1 360px; min-width: 0; padding: 22px; box-sizing: border-box; display: flex; flex-direction: column; gap: 16px">
        <div style="display: flex; justify-content: space-between; align-items: center"><h2 style="margin: 0; font-size: 17px; font-weight: 700">예약 상세 · {{ $sel['id'] }}</h2><span style="{{ $sel['pill'] }}">{{ $sel['state'] }}</span></div>
        <dl style="margin: 0; display: grid; grid-template-columns: auto 1fr; gap: 8px 16px; font-size: 13px">
          <dt style="color: #66625B">작업</dt><dd style="margin: 0; font-weight: 700">{{ $sel['subject'] }}</dd>
          <dt style="color: #66625B">시술 일시</dt><dd style="margin: 0">{{ $sel['when'] }}</dd>
          <dt style="color: #66625B">고객</dt><dd style="margin: 0"><a href="{{ $sel['customerHref'] }}" style="color: #141413; text-decoration: underline">{{ $sel['customer'] }}</a> · 노쇼 {{ $sel['customerNoShows'] }}@if ($sel['restrictedUntil']) · <span style="color: #A3301A; font-weight: 700">{{ $sel['restrictedUntil'] }}</span>@endif</dd>
          <dt style="color: #66625B">작가</dt><dd style="margin: 0"><a href="{{ $sel['artistHref'] }}" style="color: #141413; text-decoration: underline">{{ $sel['artist'] }}</a> · 작가 취소 {{ $sel['artistCancels'] }}</dd>
          <dt style="color: #66625B">상점</dt><dd style="margin: 0">{{ $sel['shop'] }}</dd>
          <dt style="color: #66625B">총액 · 예약금</dt><dd style="margin: 0">{{ $sel['total'] }} · {{ $sel['deposit'] }}</dd>
          <dt style="color: #66625B">예약금 받는 방법</dt><dd style="margin: 0">{{ $sel['method'] }}</dd>
          <dt style="color: #66625B">취소 · 환불 기준</dt><dd style="margin: 0; white-space: pre-line">{{ $sel['cancelTerms'] }}</dd>
          @if ($sel['cancel'])<dt style="color: #66625B">취소</dt><dd style="margin: 0">{{ $sel['cancel'] }}</dd>@endif
        </dl>
        @if ($sel['chatHref'])<a href="{{ $sel['chatHref'] }}" style="font-size: 13px; font-weight: 700; color: #141413; text-decoration: underline">상담 채팅 보기(열람 사유 필요)</a>@endif

        {{-- 확인 건(노쇼 판정 · 시술 완료 확인)은 「예약 확인 건」에서 판정 · 기한 변경 · 노쇼 취소를 한다 --}}
        <div style="display: flex; flex-direction: column; gap: 8px">
          <span style="font-size: 14px; font-weight: 700">확인 건</span>
          @forelse ($sel['cases'] as $c)
            <a href="{{ $c['href'] }}" style="padding: 10px 12px; border-radius: 10px; border: 1px solid #E4E0D8; display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 13px; color: #141413">
              <strong>{{ $c['id'] }}</strong><span>{{ $c['type'] }}</span><span style="color: #66625B">{{ $c['at'] }} 접수</span><span style="margin-left: auto; {{ $c['pill'] }}">{{ $c['state'] }}</span>
            </a>
          @empty
            <span style="font-size: 13px; color: #66625B">확인 건이 없어요.</span>
          @endforelse
        </div>

        @if ($canDecide && $sel['canCancel'])
          <form method="POST" action="{{ $sel['toolAction'] }}" style="display: flex; flex-direction: column; gap: 6px" onsubmit="return confirm('이 예약을 운영 취소할까요? 고객 · 작가 채팅에 안내가 남아요.')">@csrf
            <span style="font-size: 14px; font-weight: 700">운영 취소</span>
            <input type="hidden" name="tool" value="cancel">
            <textarea name="memo" rows="2" required maxlength="300" placeholder="취소 사유(채팅 안내 · 감사 로그에 남아요)" style="border-radius: 8px; border: 1px solid #D9D4CB; padding: 8px; font-size: 12px; resize: none"></textarea>
            <button type="submit" style="height: 36px; border-radius: 8px; border: 1px solid #A3301A; background: #FFFFFF; color: #A3301A; font-size: 13px; font-weight: 700">예약 취소</button>
          </form>
        @endif
        @error('tool')<span style="font-size: 12px; color: #A3301A">{{ $message }}</span>@enderror
      </aside>
      @endif
    </section>
    @include('admin.partials.terms')
  </div>
@endsection
