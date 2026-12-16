@extends('admin.layouts.app')
@section('title', '검색 · 태그')
@section('content')
@php
  $input = 'height: 44px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 12px; font-size: 14px; color: #141413; background: #FFFFFF; box-sizing: border-box; width: 100%';
  $btn = 'height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413; flex-shrink: 0';
  $muted = 'font-size: 13px; color: #66625B';
@endphp

  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">검색 · 태그</h1>
        <p style="margin: 0; font-size: 14px; color: #66625B">발견 화면의 추천 검색어와 인기 검색어, 스타일 태그 사전, 금칙어를 관리해요.</p>
      </div>
      <div style="display: flex; flex-wrap: wrap; gap: 8px"><span style="height: 40px; padding: 0 14px; border-radius: 10px; background: #FFFFFF; border: 1px solid #E4E0D8; font-size: 13px; font-weight: 500; display: inline-flex; align-items: center; color: #55524C">인기 검색어 1시간마다 갱신</span></div>
    </header>

    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      {{-- 인기 검색어 --}}
      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 1 1 420px; min-width: 0; overflow: hidden">
        <div style="padding: 18px 20px 8px; display: flex; flex-direction: column; gap: 4px"><h2 style="margin: 0; font-size: 17px; font-weight: 700">인기 검색어 · 최근 24시간</h2><span style="{{ $muted }}">숨기면 발견 화면 순위에서 빠지고 다음 순위가 올라와요.</span></div>
        @forelse ($popular as $p)
          <div style="{{ $p['rowStyle'] }}">
            <span style="width: 24px; font-family: Unbounded, 'Arial Black', sans-serif; font-size: 14px; font-weight: 700">{{ $p['rank'] }}</span>
            <span style="flex: 1; font-size: 14px; font-weight: 700">{{ $p['word'] }}</span>
            <span style="font-size: 12px; color: #66625B; font-variant-numeric: tabular-nums">{{ $p['count'] }}</span>
            <span style="{{ $p['moveStyle'] }}">{{ $p['move'] }}</span>
            @if ($canManage)
              <form method="POST" action="{{ $p['action'] }}" style="display: contents">@csrf<button type="submit" style="height: 30px; padding: 0 10px; border-radius: 8px; border: 1px solid #E4E0D8; background: #FFFFFF; font-size: 12px; font-weight: 700; color: #55524C">{{ $p['btn'] }}</button></form>
            @endif
          </div>
        @empty
          <div style="padding: 16px 20px 20px; border-top: 1px solid #F0EDE7; {{ $muted }}">최근 24시간 검색 기록이 아직 없어요. 앱에서 검색이 쌓이면 1시간마다 순위가 갱신돼요.</div>
        @endforelse
      </div>

      <div style="flex: 1 1 420px; min-width: 0; display: flex; flex-direction: column; gap: 14px">
        {{-- 추천 검색어 --}}
        <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 20px; display: flex; flex-direction: column; gap: 12px">
          <div style="display: flex; justify-content: space-between; align-items: baseline"><h2 style="margin: 0; font-size: 17px; font-weight: 700">추천 검색어 · 검색창 아래 노출</h2><span style="{{ $muted }}">{{ count($recs) }} / {{ $recMax }}</span></div>
          <div style="display: flex; flex-wrap: wrap; gap: 6px">
            @forelse ($recs as $r)
              <span style="height: 32px; padding: 0 6px 0 12px; border-radius: 16px; background: #F4F2EE; display: inline-flex; align-items: center; gap: 4px; font-size: 13px; font-weight: 700">#{{ $r['word'] }}@if ($canManage)<form method="POST" action="{{ $r['removeAction'] }}" style="display: contents">@csrf<button type="submit" aria-label="{{ $r['aria'] }}" style="width: 22px; height: 22px; border: 0; border-radius: 50%; background: none; color: #66625B">✕</button></form>@endif</span>
            @empty
              <span style="{{ $muted }}">아직 없어요.</span>
            @endforelse
          </div>
          @if ($canManage)
            <form method="POST" action="{{ $addRecAction }}" style="display: flex; gap: 8px">@csrf<input name="word" required maxlength="20" placeholder="예: 미니 타투" aria-label="추천 검색어 추가" style="{{ $input }}"><button type="submit" style="{{ $btn }}">추가</button></form>
          @endif
        </div>

        {{-- 금칙어 --}}
        <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 20px; display: flex; flex-direction: column; gap: 12px">
          <div style="display: flex; justify-content: space-between; align-items: baseline"><h2 style="margin: 0; font-size: 17px; font-weight: 700">금칙어 · {{ number_format($banTotal) }}개</h2><span style="{{ $muted }}">검색 · 태그 · 닉네임 · 콘텐츠 · 댓글 · 채팅 공통</span></div>
          <form method="GET" action="{{ route('admin.search-tags') }}" style="display: flex; gap: 8px"><input name="ban" value="{{ $banQ }}" placeholder="금칙어 찾기" aria-label="금칙어 찾기" style="{{ $input }}"><button type="submit" style="{{ $btn }}">찾기</button></form>
          <span style="{{ $muted }}">{{ $banQ === '' ? '최근 추가한 순 ' . min(60, $banFound) . '개' : '‘' . $banQ . '’ ' . number_format($banFound) . '개' . ($banFound > 60 ? ' 중 60개' : '') }}</span>
          <div style="display: flex; flex-wrap: wrap; gap: 6px">
            @forelse ($bans as $b)
              <span style="{{ $b['style'] }}">{{ $b['word'] }}@if ($canManage)<form method="POST" action="{{ $b['removeAction'] }}" style="display: contents">@csrf<button type="submit" aria-label="{{ $b['aria'] }}" style="width: 22px; height: 22px; border: 0; border-radius: 50%; background: none; color: inherit">✕</button></form>@endif</span>
            @empty
              <span style="{{ $muted }}">아직 없어요.</span>
            @endforelse
          </div>
          @if ($canManage)
            <form method="POST" action="{{ $addBanAction }}" style="display: flex; gap: 8px">@csrf<input name="word" required maxlength="30" placeholder="예: 계좌 송금" aria-label="금칙어 추가" style="{{ $input }}"><button type="submit" style="{{ $btn }}">추가</button></form>
          @endif
          <span style="font-size: 12px; color: #66625B; line-height: 1.5">띄어쓰기 · 기호를 빼고 비교해요(‘계 좌 송 금’도 막혀요). 닉네임 · 글 · 댓글 · 채팅은 저장 · 전송을 막고 이유를 알려 주고, 검색은 결과가 없어요. 인기 태그 · 인기 검색어에서도 빠져요. 이미 올라간 글은 그대로예요.</span>
        </div>
      </div>
    </section>

    {{-- 스타일 태그 사전 --}}
    <section style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; overflow: hidden">
      <div style="padding: 18px 20px 8px; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 8px">
        <div style="display: flex; flex-direction: column; gap: 4px"><h2 style="margin: 0; font-size: 17px; font-weight: 700">스타일 태그 사전</h2><span style="{{ $muted }}">동의어를 묶으면 ‘미니멀’로 검색해도 ‘파인라인’ 콘텐츠가 함께 나와요. 숨기면 스타일 탐색 · 인기 태그에서 빠져요.</span></div>
        @if ($canManage)
          <details style="width: 100%">
            <summary style="{{ $btn }}; list-style: none; width: fit-content; cursor: pointer">태그 추가</summary>
            <form method="POST" action="{{ $addTagAction }}" style="margin-top: 10px; display: flex; flex-wrap: wrap; gap: 8px; align-items: center">@csrf
              <input name="tag" required maxlength="30" placeholder="대표 태그 예: 파인라인" aria-label="대표 태그" style="{{ $input }}; flex: 1 1 180px; width: auto">
              <input name="synonyms" maxlength="500" placeholder="동의어(쉼표로) 예: 미니멀, fineline, 얇은선" aria-label="동의어" style="{{ $input }}; flex: 3 1 320px; width: auto">
              <button type="submit" style="{{ $btn }}">추가</button>
            </form>
          </details>
        @endif
      </div>
      <div style="overflow-x: auto">
        <table style="width: 100%; min-width: 760px; border-collapse: collapse">
          <thead><tr>
            <th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">태그</th>
            <th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">동의어</th>
            <th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">콘텐츠 수</th>
            <th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">스타일 탐색 노출</th>
            <th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">노출</th>
            @if ($canManage)<th style="padding: 12px 16px; border-bottom: 1px solid #E4E0D8"></th>@endif
          </tr></thead>
          <tbody>
            @forelse ($tags as $t)
              <tr>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; font-weight: 700">#{{ $t['tag'] }}</td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; color: #66625B; white-space: normal">{{ $t['syn'] }}</td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; font-variant-numeric: tabular-nums">{{ $t['count'] }}</td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">{{ $t['where'] }}</td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">
                  @if ($canManage)
                    <form method="POST" action="{{ $t['action'] }}" style="display: contents">@csrf<button type="submit" role="switch" aria-checked="{{ $t['on'] ? 'true' : 'false' }}" aria-label="{{ $t['aria'] }}" style="{{ $t['track'] }}"><span style="{{ $knob }}"></span></button></form>
                  @else
                    <span role="switch" aria-checked="{{ $t['on'] ? 'true' : 'false' }}" aria-label="{{ $t['aria'] }}" style="{{ $t['track'] }}"><span style="{{ $knob }}"></span></span>
                  @endif
                </td>
                @if ($canManage)
                  <td style="padding: 14px 16px; font-size: 13px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">
                    <details>
                      <summary style="cursor: pointer; color: #141413; font-weight: 700; list-style: none">수정</summary>
                      <form method="POST" action="{{ $t['saveAction'] }}" style="margin-top: 8px; display: flex; flex-direction: column; gap: 6px; min-width: 260px">@csrf
                        <input name="tag" required maxlength="30" value="{{ $t['tag'] }}" aria-label="대표 태그" style="{{ $input }}">
                        <input name="synonyms" maxlength="500" value="{{ $t['synText'] }}" placeholder="동의어(쉼표로)" aria-label="동의어" style="{{ $input }}">
                        <button type="submit" style="{{ $btn }}">저장</button>
                      </form>
                      <form method="POST" action="{{ $t['deleteAction'] }}" style="margin-top: 6px" onsubmit="return confirm('#{{ $t['tag'] }} 를 사전에서 뺄까요? 콘텐츠에 붙은 태그는 그대로예요.')">@csrf<button type="submit" style="{{ $btn }}; color: #A3301A">사전에서 빼기</button></form>
                    </details>
                  </td>
                @endif
              </tr>
            @empty
              <tr><td colspan="6" style="padding: 18px 16px; {{ $muted }}">사전에 등록한 태그가 아직 없어요. ‘태그 추가’로 대표 태그와 동의어를 묶어 주세요.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </section>
    @include('admin.partials.terms')
  </div>
@endsection
