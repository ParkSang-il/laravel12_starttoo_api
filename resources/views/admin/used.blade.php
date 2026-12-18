@extends('admin.layouts.app')
@section('title', '중고거래')
@section('content')
@php
  $card = 'background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px';
  $th = 'text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap';
  $td = 'padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap';
  $btn = 'height: 36px; padding: 0 14px; border-radius: 10px; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; cursor: pointer';
  $empty = 'margin: 0; padding: 32px 16px; font-size: 14px; color: #66625B; text-align: center';
@endphp

  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">중고거래</h1>
        <p style="margin: 0; font-size: 14px; color: #66625B">작가 전용 장비 거래의 판매 글 · 검토 · 사기 의심 · 거래 채팅을 봐요. 검토 대기 {{ $pending }}건 · 신고(금지 품목 · 사기 포함)는 신고함에서 처리해요.</p>
      </div>
      <div style="display: flex; flex-wrap: wrap; gap: 8px">
        <a href="{{ route('admin.reports', ['tg' => '중고거래']) }}" style="{{ $btn }}; height: 40px; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">중고 신고 · 신고함</a>
      </div>
    </header>

    <section style="{{ $card }}; overflow: hidden">
      <div role="tablist" style="padding: 14px 16px; display: flex; flex-wrap: wrap; gap: 6px; border-bottom: 1px solid #E4E0D8">
        @foreach ($tabs as $t)<a href="{{ $t['href'] }}" class="btn-a" role="tab" style="{{ $t['style'] }}">{{ $t['label'] }}</a>@endforeach
      </div>

      @if ($tab === '판매 글')
        <div style="padding: 14px 16px; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; border-bottom: 1px solid #F0EDE7">
          <form method="GET" action="{{ route('admin.used') }}" style="display: flex; gap: 8px; flex: 1 1 260px">
            @foreach (['state', 'sort', 'author'] as $k) @if (request($k))<input type="hidden" name="{{ $k }}" value="{{ request($k) }}">@endif @endforeach
            <input type="search" name="q" value="{{ $q }}" maxlength="40" placeholder="제목, 판매자, #글번호" aria-label="판매 글 검색" style="flex: 1; min-width: 0; height: 36px; padding: 0 12px; border-radius: 10px; border: 1px solid #D9D4CB; font-size: 14px">
          </form>
          <div style="display: flex; flex-wrap: wrap; gap: 6px">
            @if ($author)<a href="{{ $authorClearHref }}" class="btn-a" style="height: 36px; padding: 0 12px; border-radius: 10px; background: #141413; color: #FFFFFF; font-size: 13px; font-weight: 700">{{ \App\Support\AdminUi::ref('U', $author) }} 글만 · 해제</a>@endif
            <a href="{{ $stateHref }}" class="btn-a" style="height: 36px; padding: 0 12px; border-radius: 10px; border: 1px solid #E4E0D8; background: #FFFFFF; font-size: 13px; font-weight: 500; color: #141413">{{ $stateLabel }}</a>
            <a href="{{ $sortHref }}" class="btn-a" style="height: 36px; padding: 0 12px; border-radius: 10px; border: 1px solid #E4E0D8; background: #FFFFFF; font-size: 13px; font-weight: 500; color: #141413">{{ $sortLabel }}</a>
          </div>
        </div>
        <form method="POST" action="{{ $bulkAction }}" style="display: contents" data-bulk-form>
          @csrf
          @if ($canHide || $canDelete)
            <div data-bulk-bar hidden style="margin: 14px 16px 0; padding: 12px 16px; border-radius: 12px; background: #141413; color: #FFFFFF; display: flex; flex-wrap: wrap; align-items: center; gap: 10px">
              <span data-bulk-count style="flex: 1; font-size: 14px; font-weight: 700">0개 선택됨</span>
              @if ($canHide)
                <button type="submit" name="action" value="hide" style="height: 36px; padding: 0 14px; border-radius: 8px; border: 1px solid #3A3A3E; background: none; color: #FFFFFF; font-size: 13px; font-weight: 700">숨김</button>
                <button type="submit" name="action" value="show" style="height: 36px; padding: 0 14px; border-radius: 8px; border: 1px solid #3A3A3E; background: none; color: #FFFFFF; font-size: 13px; font-weight: 700">다시 노출</button>
              @endif
              @if ($canDelete)
                <button type="submit" name="action" value="delete" data-confirm="선택한 판매 글을 삭제할까요? 앱에서 바로 사라지고, 되돌리기는 최고 관리자만 할 수 있어요." style="height: 36px; padding: 0 14px; border-radius: 8px; border: 0; background: #FF5A36; color: #0E0E0F; font-size: 13px; font-weight: 700">삭제</button>
              @endif
            </div>
          @endif
          <div style="padding: 16px; display: grid; grid-template-columns: repeat(auto-fill, minmax(min(220px, 100%), 1fr)); gap: 14px">
            @forelse ($items as $it)
              <article style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; overflow: hidden; display: flex; flex-direction: column">
                <div style="{{ $it['thumb'] }}">
                  <a href="{{ $it['href'] }}" aria-label="{{ $it['title'] }} 상세" style="position: absolute; inset: 0">@if ($it['image'])<img src="{{ $it['image'] }}" alt="" loading="lazy" style="width: 100%; height: 100%; object-fit: cover">@endif</a>
                  @if ($canHide || $canDelete)
                    <label style="position: absolute; top: 10px; left: 10px; width: 32px; height: 32px; border-radius: 8px; background: rgba(255,255,255,0.92); display: flex; align-items: center; justify-content: center">
                      <input type="checkbox" name="ids[]" value="{{ $it['id'] }}" data-bulk-check aria-label="{{ $it['aria'] }}" style="width: 18px; height: 18px; margin: 0; accent-color: #141413">
                    </label>
                  @endif
                  <span style="{{ $it['pill'] }}; position: absolute; top: 14px; right: 10px">{{ $it['state'] }}</span>
                </div>
                <div style="padding: 14px; display: flex; flex-direction: column; gap: 6px">
                  <span style="font-size: 12px; color: #66625B">{{ $it['kind'] }} · {{ $it['code'] }}</span>
                  <a href="{{ $it['href'] }}" style="font-size: 14px; font-weight: 700; line-height: 1.4; color: #141413; text-decoration: none">{{ $it['title'] }}</a>
                  <span style="font-size: 12px; color: #66625B"><a href="{{ $it['authorHref'] }}" style="color: #141413; font-weight: 700">{{ $it['author'] }}</a> · {{ $it['date'] }}</span>
                  <span style="font-size: 12px; color: #55524C">{{ $it['meta'] }} · @if ($it['reportsHref'])<a href="{{ $it['reportsHref'] }}" style="color: #55524C; font-weight: 700">신고 {{ $it['reports'] }}</a>@else 신고 {{ $it['reports'] }}@endif</span>
                  @if ($it['report'])<a href="{{ $it['report']['href'] }}" style="align-self: flex-start; height: 30px; padding: 0 12px; border-radius: 15px; background: #FDE4DE; color: #A3301A; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; text-decoration: none">{{ $it['report']['label'] }}</a>@endif
                </div>
              </article>
            @empty
              <p style="grid-column: 1 / -1; margin: 0; padding: 40px 16px; font-size: 14px; color: #66625B; text-align: center">조건에 맞는 판매 글이 없어요.</p>
            @endforelse
          </div>
        </form>
        <div style="padding: 0 20px 16px; display: flex; justify-content: space-between; align-items: center; font-size: 13px; color: #66625B"><span>{{ $totalLabel }}</span>@include('admin.partials.pages')</div>

      @elseif ($tab === '검토 필요')
        <p style="margin: 0; padding: 12px 20px; font-size: 13px; color: #66625B; border-bottom: 1px solid #F0EDE7">금지 품목 감지 단어가 들어갔거나, 7일 안에 같은 제목으로 다시 올린 글이에요. 자동으로 숨기지 않아요. 확인하고 「문제없음」 또는 「숨김」을 골라 주세요.</p>
        @forelse ($review as $r)
          <div style="padding: 16px 20px; border-bottom: 1px solid #F0EDE7; display: flex; gap: 14px; align-items: flex-start; flex-wrap: wrap">
            <div style="width: 72px; height: 72px; border-radius: 10px; background: #E4E0D8; overflow: hidden; flex-shrink: 0">@if ($r['image'])<img src="{{ $r['image'] }}" alt="" style="width: 100%; height: 100%; object-fit: cover">@endif</div>
            <div style="flex: 1 1 260px; min-width: 0; display: flex; flex-direction: column; gap: 4px">
              <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 6px"><span style="{{ $r['pill'] }}">{{ $r['flag'] }}</span><span style="font-size: 12px; color: #A3301A; font-weight: 700">{{ $r['note'] }}</span></div>
              <a href="{{ $r['contentHref'] }}" style="font-size: 15px; font-weight: 700; color: #141413">#{{ $r['id'] }} · {{ $r['title'] }}</a>
              <span style="font-size: 12px; color: #66625B">{{ $r['meta'] }} · 판매자 <a href="{{ $r['sellerHref'] }}" style="color: #141413; text-decoration: underline">{{ $r['seller'] }}</a></span>
              @if ($r['excerpt'] !== '')<span style="font-size: 13px; color: #55524C; line-height: 1.5">{{ $r['excerpt'] }}</span>@endif
            </div>
            @if ($canReview)
              <form method="POST" action="{{ $r['action'] }}" style="display: flex; gap: 6px">
                @csrf
                <button type="submit" name="decision" value="ok" style="{{ $btn }}; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">문제없음</button>
                <button type="submit" name="decision" value="hide" data-confirm="이 글을 숨길까요? 거래 채팅은 읽기 전용이 돼요." style="{{ $btn }}; border: 0; background: #A3301A; color: #FFFFFF">숨김</button>
              </form>
            @endif
          </div>
        @empty
          <p style="{{ $empty }}">검토할 글이 없어요.</p>
        @endforelse

      @elseif ($tab === '사기 의심')
        <p style="margin: 0; padding: 12px 20px; font-size: 13px; color: #66625B; border-bottom: 1px solid #F0EDE7">30일 안 사기 신고 2명 이상 · 승인 30일 안 작가의 50만 원 이상 글 · 최근 30일 거래 채팅에서 선입금 · 계좌 문구를 3번 이상 보낸 회원이에요. 신호일 뿐이니 거래 채팅을 확인하고 판단해 주세요.</p>
        <div style="overflow-x: auto"><table style="width: 100%; min-width: 720px; border-collapse: collapse">
          <thead><tr><th style="{{ $th }}">회원</th><th style="{{ $th }}">신호</th><th style="{{ $th }}">상태</th><th style="{{ $th }}">바로가기</th></tr></thead>
          <tbody>
            @forelse ($signals as $s)
              <tr>
                <td style="{{ $td }}; font-weight: 700"><a href="{{ $s['href'] }}" style="color: #141413; text-decoration: underline">{{ $s['nickname'] }}</a> <span style="color: #66625B; font-weight: 400">{{ \App\Support\AdminUi::ref('U', $s['user_id']) }}</span></td>
                <td style="{{ $td }}; white-space: normal">@foreach ($s['signals'] as $g)<span style="display: inline-block; margin: 2px 4px 2px 0; padding: 2px 8px; border-radius: 999px; background: #FBEBEB; color: #A3301A; font-size: 12px; font-weight: 700">{{ $g }}</span>@endforeach</td>
                <td style="{{ $td }}">@if ($s['banned'])<span style="padding: 2px 8px; border-radius: 999px; background: #F0EDE7; font-size: 12px; font-weight: 700">중고거래 정지 중</span>@else - @endif</td>
                <td style="{{ $td }}; font-size: 13px"><a href="{{ $s['chatsHref'] }}" style="color: #1F4F99; font-weight: 700">거래 채팅</a> · <a href="{{ $s['itemsHref'] }}" style="color: #1F4F99; font-weight: 700">판매 글</a> · <a href="{{ $s['reportsHref'] }}" style="color: #1F4F99; font-weight: 700">받은 신고</a>@if ($canBan) · <a href="{{ $s['href'] }}" style="color: #A3301A; font-weight: 700">이용 정지</a>@endif</td>
              </tr>
            @empty
              <tr><td colspan="4" style="{{ $empty }}">지금 걸린 신호가 없어요.</td></tr>
            @endforelse
          </tbody>
        </table></div>

      @elseif ($tab === '거래 채팅')
        <div style="display: flex; flex-wrap: wrap; align-items: flex-start">
          <div style="flex: 3 1 520px; min-width: 0; border-right: 1px solid #F0EDE7">
            <form method="GET" action="{{ route('admin.used') }}" style="padding: 14px 16px; display: flex; gap: 8px; border-bottom: 1px solid #F0EDE7">
              <input type="hidden" name="tab" value="거래 채팅">
              <input type="search" name="q" value="{{ $q }}" maxlength="40" placeholder="닉네임 · 글 제목 · 회원 #번호 · #글번호" aria-label="거래 채팅 검색"
                     style="flex: 1; min-width: 0; height: 40px; padding: 0 12px; border-radius: 10px; border: 1px solid #D9D4CB; font-size: 14px">
              <button type="submit" style="{{ $btn }}; height: 40px; border: 0; background: #141413; color: #FFFFFF">검색</button>
            </form>
            <div style="overflow-x: auto"><table style="width: 100%; min-width: 640px; border-collapse: collapse">
              <thead><tr><th style="{{ $th }}">거래 채팅</th><th style="{{ $th }}">글</th><th style="{{ $th }}">판매자</th><th style="{{ $th }}">문의자</th><th style="{{ $th }}">상태</th><th style="{{ $th }}">최근</th></tr></thead>
              <tbody>
                @forelse ($rooms as $r)
                  <tr style="{{ $r['rowStyle'] }}">
                    <td style="{{ $td }}; font-family: ui-monospace, Menlo, monospace; font-size: 13px"><a href="{{ $r['href'] }}" style="color: #141413; font-weight: 700">{{ $r['id'] }}</a>@if ($r['report']) <a href="{{ $r['report']['href'] }}" style="height: 24px; padding: 0 10px; border-radius: 12px; background: #FDE4DE; color: #A3301A; font-family: 'Noto Sans KR', system-ui, sans-serif; font-size: 11px; font-weight: 700; display: inline-flex; align-items: center; text-decoration: none">{{ $r['report']['label'] }}</a>@endif</td>
                    <td style="{{ $td }}"><a href="{{ $r['itemHref'] }}" style="color: #141413; text-decoration: underline">{{ $r['title'] }}</a></td>
                    <td style="{{ $td }}"><a href="{{ $r['sellerHref'] }}" style="color: #141413">{{ $r['seller'] }}</a></td>
                    <td style="{{ $td }}"><a href="{{ $r['buyerHref'] }}" style="color: #141413">{{ $r['buyer'] }}</a></td>
                    <td style="{{ $td }}; color: #66625B">{{ $r['status'] }}</td>
                    <td style="{{ $td }}; color: #66625B">{{ $r['last'] }}</td>
                  </tr>
                @empty
                  <tr><td colspan="6" style="{{ $empty }}">거래 채팅이 없어요.</td></tr>
                @endforelse
              </tbody>
            </table></div>
            <div style="padding: 14px 20px; display: flex; justify-content: space-between; align-items: center; font-size: 13px; color: #66625B"><span>{{ $totalLabel }}</span>@include('admin.partials.pages')</div>
          </div>
          @if ($sel)
            <div style="flex: 2 1 380px; min-width: 0; display: flex; flex-direction: column">
              <div style="padding: 18px 20px; border-bottom: 1px solid #E4E0D8; display: flex; flex-direction: column; gap: 4px">
                <span style="font-size: 13px; color: #66625B; font-family: ui-monospace, Menlo, monospace">{{ $sel['id'] }} · {{ $sel['title'] }}</span>
                <h2 style="margin: 0; font-size: 17px; font-weight: 700">판매자 {{ $sel['seller'] }} ↔ 문의자 {{ $sel['buyer'] }}</h2>
              </div>
              @if (! $opened)
                <div style="padding: 24px 20px; display: flex; flex-direction: column; gap: 14px">
                  <span style="font-size: 14px; font-weight: 700; color: #55524C">대화 내용은 잠겨 있어요</span>
                  <span style="font-size: 13px; color: #66625B; line-height: 1.6">메시지 {{ $sel['msgs'] }}개 · 사진 {{ $sel['files'] }}개. 열람 사유를 고르면 이 방의 대화(최근 500개)를 30분 동안 볼 수 있어요. 열람은 감사 로그에 남고, 계좌 · 전화번호는 가려져요.</span>
                  @if ($canChat)
                    <div style="display: flex; flex-wrap: wrap; gap: 6px">@foreach ($reasons as $o)<a href="{{ $o['href'] }}" class="btn-a" style="{{ $o['style'] }}">{{ $o['label'] }}</a>@endforeach</div>
                    <form method="POST" action="{{ $sel['openAction'] }}" style="display: contents">@csrf<input type="hidden" name="reason" value="{{ $reason }}"><button type="submit" style="{{ $btn }}; height: 40px; border: 0; background: #141413; color: #FFFFFF">사유 기록하고 열람</button></form>
                  @else
                    <span style="font-size: 12px; color: #66625B">열람은 운영자 이상만 할 수 있어요.</span>
                  @endif
                </div>
              @else
                <div style="padding: 10px 20px; background: #F4F2EE; font-size: 12px; color: #55524C">{{ $sel['grantText'] }}</div>
                <div style="padding: 16px 20px; display: flex; flex-direction: column; gap: 10px; background: #FBFAF8; max-height: 560px; overflow-y: auto">
                  @forelse ($msgs as $g)
                    <div style="{{ $g['wrap'] }}"><span style="font-size: 11px; color: #66625B">{{ $g['who'] }} · {{ $g['t'] }}</span><div style="{{ $g['bubble'] }}">{{ $g['text'] }}</div></div>
                  @empty
                    <p style="{{ $empty }}">메시지가 없어요.</p>
                  @endforelse
                </div>
              @endif
            </div>
          @endif
        </div>

      @else
        <div style="padding: 16px 20px; display: flex; flex-direction: column; gap: 12px">
          <p style="margin: 0; font-size: 13px; color: #66625B; line-height: 1.6">판매 글 제목 · 설명에 이 단어가 들어가면 「검토 필요」에 올라와요(글은 그대로 보여요). 앞으로 올라오거나 고친 글부터 적용돼요. 기획안 「거래 품목 기준」의 금지 품목과 맞춰 주세요.</p>
          @if ($canReview)
            <form method="POST" action="{{ $wordAction }}" style="display: flex; gap: 8px; flex-wrap: wrap">
              @csrf
              <input name="word" required maxlength="30" placeholder="예: 카트리지" aria-label="감지 단어" style="flex: 1 1 220px; min-width: 0; height: 40px; padding: 0 12px; border-radius: 10px; border: 1px solid #D9D4CB; font-size: 14px">
              <button type="submit" style="{{ $btn }}; height: 40px; border: 0; background: #141413; color: #FFFFFF">추가</button>
            </form>
          @endif
          <div style="display: flex; flex-wrap: wrap; gap: 8px">
            @forelse ($words as $w)
              <span style="height: 34px; padding: 0 6px 0 12px; border-radius: 17px; border: 1px solid #D9D4CB; display: inline-flex; align-items: center; gap: 6px; font-size: 14px">{{ $w['word'] }}
                @if ($canReview)<form method="POST" action="{{ $w['deleteAction'] }}" style="display: contents">@csrf<button type="submit" aria-label="{{ $w['word'] }} 빼기" style="width: 24px; height: 24px; border: 0; background: none; color: #66625B; cursor: pointer">✕</button></form>@endif
              </span>
            @empty
              <p style="{{ $empty }}">감지 단어가 없어요.</p>
            @endforelse
          </div>
        </div>
      @endif
    </section>
    @include('admin.partials.terms')
  </div>
@endsection
