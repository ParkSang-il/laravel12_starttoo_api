@extends('admin.layouts.app')
@section('title', '회원 상세 · ' . $m['nick'])
@section('content')
@php
  $card = 'background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 20px; box-sizing: border-box; display: flex; flex-direction: column; gap: 14px';
  $h2 = 'margin: 0; font-size: 16px; font-weight: 700';
  $th = 'text-align: left; padding: 10px 12px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap';
  $td = 'padding: 12px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap';
  $empty = 'margin: 0; font-size: 14px; color: #66625B';
  $link = 'color: #1F4F99; text-decoration: underline; text-underline-offset: 3px';
@endphp

  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 20px">
    <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('admin.members') }}" style="font-size: 13px; color: #66625B; text-decoration: none">← 회원 목록</a>

    {{-- 기본 정보 --}}
    <section style="{{ $card }}; flex-direction: row; flex-wrap: wrap; align-items: center; gap: 18px">
      @if ($m['avatar'])
        <img src="{{ $m['avatar'] }}" alt="" width="72" height="72" style="width: 72px; height: 72px; border-radius: 50%; object-fit: cover; background: #ECE8E1">
      @else
        <div aria-hidden="true" style="width: 72px; height: 72px; border-radius: 50%; background: #ECE8E1"></div>
      @endif
      <div style="flex: 1 1 240px; min-width: 0; display: flex; flex-direction: column; gap: 6px">
        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px">
          <h1 style="margin: 0; font-size: 24px; font-weight: 900; letter-spacing: -0.5px">{{ $m['nick'] }}</h1>
          <span style="{{ $m['typePill'] }}">{{ $m['type'] }}</span>
          <span style="{{ $m['statePill'] }}">{{ $m['state'] }}</span>
        </div>
        <span style="font-size: 13px; color: #66625B; font-variant-numeric: tabular-nums">{{ $m['id'] }} · {{ $m['via'] }} 가입 · {{ $m['joined'] }} · 최근 접속 {{ $m['last'] }}</span>
        @if ($m['suspendNote'])<span style="font-size: 13px; font-weight: 700; color: #A3301A">{{ $m['suspendNote'] }}</span>@endif
        @if ($m['withdrawn'])<span style="font-size: 13px; color: #66625B">{{ $m['withdrawn'] }}</span>@endif
      </div>
      <dl style="margin: 0; display: grid; grid-template-columns: auto auto; gap: 4px 14px; font-size: 13px">
        <dt style="color: #66625B">로그인 기기</dt><dd style="margin: 0; font-weight: 700">{{ $m['sessions'] }}개 세션</dd>
        <dt style="color: #66625B">푸시 기기</dt><dd style="margin: 0; font-weight: 700">{{ $m['devices'] }}</dd>
        <dt style="color: #66625B">본인인증</dt><dd style="margin: 0; font-weight: 700; color: {{ $m['identity'] === '테스트 인증(실명 확인 전)' ? '#8A5A00' : '#141413' }}">{{ $m['identity'] }}</dd>
        @if ($m['profileHref'])<dt style="color: #66625B">공개 페이지</dt><dd style="margin: 0"><a href="{{ $m['profileHref'] }}" target="_blank" rel="noopener" style="{{ $link }}">열기</a></dd>@endif
      </dl>
    </section>

    {{-- 활동 요약 --}}
    <section style="{{ $card }}">
      <h2 style="{{ $h2 }}">활동 요약</h2>
      <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(120px, 1fr)); gap: 10px">
        @foreach ($stats as [$label, $n, $href])
          @php $inner = '<span style="font-size: 12px; color: #66625B">' . e($label) . '</span><strong style="font-size: 20px; font-variant-numeric: tabular-nums">' . number_format($n) . '</strong>'; @endphp
          @if ($href && $n > 0)
            <a href="{{ $href }}" class="btn-a" style="padding: 12px; border-radius: 12px; background: #F7F5F1; display: flex; flex-direction: column; gap: 4px; color: #141413; text-decoration: none">{!! $inner !!}</a>
          @else
            <div style="padding: 12px; border-radius: 12px; background: #F7F5F1; display: flex; flex-direction: column; gap: 4px">{!! $inner !!}</div>
          @endif
        @endforeach
      </div>
      @if ($app)
        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 14px">
          <span style="color: #66625B">작가 신청</span>
          <span style="{{ $app['pill'] }}">{{ $app['state'] }}</span>
          @if ($app['name'] !== '')<strong>{{ $app['name'] }}</strong>@endif
          <span style="color: #66625B">{{ $app['submitted'] }}</span>
          <a href="{{ $app['href'] }}" style="{{ $link }}">심사 화면</a>
        </div>
      @endif
    </section>

    <div style="display: flex; flex-wrap: wrap; gap: 20px">
      {{-- 최근 예약 --}}
      <section style="{{ $card }}; flex: 1 1 420px; min-width: 0">
        <h2 style="{{ $h2 }}">최근 예약</h2>
        @if ($bookings)
          <div style="overflow-x: auto"><table style="width: 100%; border-collapse: collapse">
            <thead><tr><th style="{{ $th }}">예약</th><th style="{{ $th }}">역할</th><th style="{{ $th }}">상대</th><th style="{{ $th }}">일시</th><th style="{{ $th }}">상태</th></tr></thead>
            <tbody>
              @foreach ($bookings as $b)
                <tr>
                  <td style="{{ $td }}; color: #66625B">{{ $b['id'] }}</td>
                  <td style="{{ $td }}">{{ $b['role'] }}</td>
                  <td style="{{ $td }}">@if ($b['otherHref'])<a href="{{ $b['otherHref'] }}" style="{{ $link }}">{{ $b['other'] }}</a>@else{{ $b['other'] }}@endif</td>
                  <td style="{{ $td }}; color: #66625B">{{ $b['at'] }}</td>
                  <td style="{{ $td }}"><span style="{{ $b['pill'] }}">{{ $b['state'] }}</span></td>
                </tr>
              @endforeach
            </tbody>
          </table></div>
        @else
          <p style="{{ $empty }}">예약 내역이 없어요.</p>
        @endif
      </section>

      {{-- 받은 신고 --}}
      <section style="{{ $card }}; flex: 1 1 420px; min-width: 0">
        <h2 style="{{ $h2 }}">최근 받은 신고</h2>
        @if ($reports)
          <div style="overflow-x: auto"><table style="width: 100%; border-collapse: collapse">
            <thead><tr><th style="{{ $th }}">대상</th><th style="{{ $th }}">사유</th><th style="{{ $th }}">접수</th><th style="{{ $th }}">상태</th></tr></thead>
            <tbody>
              @foreach ($reports as $r)
                <tr>
                  <td style="{{ $td }}">@if ($r['targetHref'])<a href="{{ $r['targetHref'] }}" style="{{ $link }}">{{ $r['target'] }}</a>@else{{ $r['target'] }}@endif</td>
                  <td style="{{ $td }}; white-space: normal">{{ $r['reason'] }}</td>
                  <td style="{{ $td }}; color: #66625B">{{ $r['at'] }}</td>
                  <td style="{{ $td }}"><span style="{{ $r['pill'] }}">{{ $r['state'] }}</span></td>
                </tr>
              @endforeach
            </tbody>
          </table></div>
        @else
          <p style="{{ $empty }}">받은 신고가 없어요.</p>
        @endif
      </section>
    </div>

    {{-- 제재 --}}
    <section style="{{ $card }}">
      <h2 style="{{ $h2 }}">제재</h2>
      @if ($canWarn || $canSuspend)
        <form method="POST" action="{{ $sanctionAction }}" style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center">
          @csrf
          <select name="penalty" aria-label="제재 단계" style="height: 40px; padding: 0 10px; border-radius: 10px; border: 1px solid #D9D4CB; font-size: 14px; background: #FFFFFF">
            @foreach ($penalties as $p)
              @if ($p === '경고' ? $canWarn : $canSuspend)<option value="{{ $p }}">{{ $p }}</option>@endif
            @endforeach
            @if ($suspended && $canSuspend)<option value="정지 해제" selected>정지 해제</option>@endif
          </select>
          <input name="reason" required maxlength="500" placeholder="사유 (제재 이력 · 감사 로그에 남아요)" aria-label="사유"
                 style="flex: 1 1 280px; min-width: 0; height: 40px; padding: 0 12px; border-radius: 10px; border: 1px solid #D9D4CB; font-size: 14px">
          <button type="submit" style="height: 40px; padding: 0 18px; border-radius: 10px; border: 0; background: #A3301A; color: #FFFFFF; font-size: 14px; font-weight: 700; cursor: pointer">적용</button>
        </form>
        <p style="margin: 0; font-size: 12px; color: #66625B">정지하면 모든 기기에서 로그아웃되고 공개 목록에서 바로 사라져요. 더 긴 정지가 걸려 있으면 줄어들지 않아요.</p>
      @else
        <p style="{{ $empty }}">{{ $m['withdrawn'] ? '탈퇴한 회원은 제재할 수 없어요.' : '제재 권한이 없어요.' }}</p>
      @endif
      @if ($sanctions)
        <div style="overflow-x: auto"><table style="width: 100%; border-collapse: collapse">
          <thead><tr><th style="{{ $th }}">일시</th><th style="{{ $th }}">조치</th><th style="{{ $th }}">사유</th><th style="{{ $th }}">처리</th></tr></thead>
          <tbody>
            @foreach ($sanctions as $s)
              <tr>
                <td style="{{ $td }}; color: #66625B">{{ $s['at'] }}</td>
                <td style="{{ $td }}"><span style="{{ $s['pill'] }}">{{ $s['label'] }}</span>@if ($s['until'])<span style="display: block; margin-top: 4px; font-size: 12px; color: #66625B">{{ $s['until'] }}</span>@endif</td>
                <td style="{{ $td }}; white-space: normal">{{ $s['reason'] }}</td>
                <td style="{{ $td }}; color: #66625B">{{ $s['by'] }}</td>
              </tr>
            @endforeach
          </tbody>
        </table></div>
      @else
        <p style="{{ $empty }}">제재 이력이 없어요.</p>
      @endif
    </section>

    {{-- 중고거래 이용 정지(작가 전용 기능만 막는다 · 이력은 위 제재 표에 함께 남는다) --}}
    @if ($usedBan)
    <section id="used-ban" style="{{ $card }}">
      <h2 style="{{ $h2 }}">중고거래 이용 정지</h2>
      <p style="margin: 0; font-size: 14px">
        @if ($usedBan['until'])
          <span style="display: inline-block; padding: 2px 10px; border-radius: 999px; background: #FBEBEB; color: #A3301A; font-size: 12px; font-weight: 700">정지 중</span>
          {{ $usedBan['until'] }}까지 중고거래 글쓰기 · 거래 채팅을 할 수 없어요.
        @else
          지금은 중고거래를 이용할 수 있어요.
        @endif
      </p>
      @if ($usedBan['can'])
        <form method="POST" action="{{ $usedBan['action'] }}" style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center">
          @csrf
          <select name="days" aria-label="정지 기간" style="height: 40px; padding: 0 10px; border-radius: 10px; border: 1px solid #D9D4CB; font-size: 14px; background: #FFFFFF">
            @foreach ($usedBan['days'] as $d)<option value="{{ $d }}">{{ $d }}일 정지</option>@endforeach
            @if ($usedBan['until'])<option value="0" selected>정지 해제</option>@endif
          </select>
          <input name="reason" required maxlength="500" placeholder="사유 (예: 사기 신고 확인 · 금지 품목 반복)" aria-label="중고거래 정지 사유"
                 style="flex: 1 1 280px; min-width: 0; height: 40px; padding: 0 12px; border-radius: 10px; border: 1px solid #D9D4CB; font-size: 14px">
          <button type="submit" style="height: 40px; padding: 0 18px; border-radius: 10px; border: 0; background: #A3301A; color: #FFFFFF; font-size: 14px; font-weight: 700; cursor: pointer">적용</button>
        </form>
        @error('used_ban')<p style="margin: 0; font-size: 13px; color: #A3301A">{{ $message }}</p>@enderror
        <p style="margin: 0; font-size: 12px; color: #66625B">정지하면 중고거래 글쓰기 · 수정 · 거래 채팅 보내기가 막히고, 올린 판매 글은 정지 동안 숨겨져요(거래 채팅은 읽기 전용). 정지가 끝나면 자동으로 풀리고 글이 다시 보이며 회원에게 알림이 가요. 커뮤니티의 다른 카테고리 · 다른 기능은 그대로예요.</p>
      @else
        <p style="{{ $empty }}">중고거래 정지 권한이 없어요(운영자 이상).</p>
      @endif
    </section>
    @endif
    @include('admin.partials.terms')
  </div>
@endsection
