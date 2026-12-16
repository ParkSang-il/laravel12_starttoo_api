@extends('admin.layouts.app')
@section('title', '특집')
@section('content')
@php
  $card = 'background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px';
  $input = 'height: 38px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 12px; font-size: 14px; color: #141413; background: #FFFFFF; box-sizing: border-box; width: 100%; outline: none';
  $area = 'border-radius: 10px; border: 1px solid #D9D4CB; padding: 10px 12px; font-size: 14px; line-height: 1.5; color: #141413; resize: vertical; outline: none; width: 100%; box-sizing: border-box; font-family: inherit';
  $label = 'font-size: 12px; font-weight: 700; color: #55524C';
  $btn = 'height: 36px; padding: 0 14px; border-radius: 10px; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413; cursor: pointer';
  $btnInk = 'height: 36px; padding: 0 14px; border-radius: 10px; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; border: 0; background: #141413; color: #FFFFFF; cursor: pointer';
  $small = 'height: 30px; padding: 0 10px; border-radius: 8px; border: 1px solid #E4E0D8; background: #FFFFFF; color: #55524C; font-size: 12px; font-weight: 700; cursor: pointer';
  $muted = 'font-size: 12px; color: #66625B';
  $th = 'text-align: left; padding: 12px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap; font-weight: 500';
  $td = 'padding: 12px; font-size: 13px; border-bottom: 1px solid #EFECE6';
@endphp

  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 20px">
    @if (!$f)
      <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
        <div style="display: flex; flex-direction: column; gap: 6px">
          <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">특집</h1>
          <p style="margin: 0; font-size: 14px; color: #66625B">주제 하나로 작가 · 작품 · 도안 · 무빙을 묶어 발견 상단과 홈 피드에 보여줘요. 작가가 수락한 작품만 게시돼요.</p>
        </div>
      </header>

      @if ($can)
        <form method="POST" action="{{ route('admin.features.store') }}" style="{{ $card }}; padding: 16px; display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; align-items: end">
          @csrf
          <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">제목</span><input name="title" required maxlength="60" value="{{ old('title') }}" placeholder="겨울 커버업 특집" style="{{ $input }}"></label>
          <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">주소 (영문 · 숫자 · -)</span><input name="slug" required maxlength="60" value="{{ old('slug') }}" placeholder="winter-coverup" style="{{ $input }}"></label>
          <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">종류</span>
            <select name="kind" style="{{ $input }}">@foreach ($kinds as $k => $l)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $l }}</option>@endforeach</select></label>
          <button type="submit" style="{{ $btnInk }}; height: 38px">+ 새 특집</button>
        </form>
      @endif

      <section style="{{ $card }}; overflow: hidden">
        <div style="overflow-x: auto">
          <table style="width: 100%; min-width: 760px; border-collapse: collapse">
            <thead><tr><th style="{{ $th }}; padding-left: 16px; width: 110px">발견 순서</th><th style="{{ $th }}">특집</th><th style="{{ $th }}">종류</th><th style="{{ $th }}">기간</th><th style="{{ $th }}">상태</th><th style="{{ $th }}; padding-right: 16px">조회</th></tr></thead>
            <tbody>
              @forelse ($rows as $r)
                <tr>
                  <td style="{{ $td }}; padding-left: 16px; color: #66625B; white-space: nowrap">
                    <span style="display: inline-block; min-width: 18px">{{ $r['order'] ?? '—' }}</span>
                    @if ($can && $r['movable'])
                      <form method="POST" action="{{ route('admin.features.order', [$r['id'], 'up']) }}" style="display: inline">@csrf<button type="submit" aria-label="{{ $r['title'] }} 위로" style="width: 26px; height: 26px; border: 0; border-radius: 6px; background: none; color: #77736B; cursor: pointer">↑</button></form>
                      <form method="POST" action="{{ route('admin.features.order', [$r['id'], 'down']) }}" style="display: inline">@csrf<button type="submit" aria-label="{{ $r['title'] }} 아래로" style="width: 26px; height: 26px; border: 0; border-radius: 6px; background: none; color: #77736B; cursor: pointer">↓</button></form>
                    @endif
                  </td>
                  <td style="{{ $td }}; font-weight: 700"><a href="{{ $r['href'] }}" style="color: #141413; text-decoration: underline; text-underline-offset: 3px">{{ $r['title'] }}</a></td>
                  <td style="{{ $td }}; color: #55524C">{{ $r['kind'] }}</td>
                  <td style="{{ $td }}; color: #66625B; white-space: nowrap">{{ $r['period'] }}</td>
                  <td style="{{ $td }}"><span style="{{ $r['statusStyle'] }}">{{ $r['status'] }}</span></td>
                  <td style="{{ $td }}; padding-right: 16px; font-variant-numeric: tabular-nums">{{ $r['views'] }}</td>
                </tr>
              @empty
                <tr><td colspan="6" style="padding: 32px 16px; font-size: 14px; color: #66625B; text-align: center">아직 특집이 없어요. 위에서 첫 특집을 만들어보세요. 출시 특집은 「처음부터 함께한 작가들」을 추천해요.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </section>
      <p style="margin: 0; {{ $muted }}">발견 캐러셀에는 게시 중 · 예약 특집 가운데 「발견 캐러셀」을 켠 특집이 순서대로 최대 5개 나와요. 예약 특집은 시작일에, 기간이 끝난 특집은 10분 안에 자동으로 바뀌어요.</p>
    @else
      <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
        <div style="display: flex; flex-direction: column; gap: 6px">
          <span style="font-size: 13px; color: #66625B"><a href="{{ route('admin.features') }}" style="color: #66625B">특집</a> › {{ $f->title }}</span>
          <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px; display: flex; flex-wrap: wrap; align-items: center; gap: 10px">{{ $f->title }} <span style="{{ $statusStyle }}">{{ $statusLabel }}</span></h1>
          <p style="margin: 0; font-size: 14px; color: #66625B">{{ $kinds[$f->kind] ?? $f->kind }} 특집 · {{ \App\Services\Starttoo\Features::period($f) }} · www.starttoo.com/feature?id={{ $f->slug }}</p>
        </div>
        @if ($can)
          <div style="display: flex; flex-wrap: wrap; gap: 8px">
            {{-- 최종 보내기: 담아 둔 항목을 작가별로 모아 특집 제안을 한 번에 보낸다 --}}
            @if ($unsent > 0 && $f->status !== 'ended' && !$isSample)
              <form method="POST" action="{{ $sendAction }}">@csrf<input type="hidden" name="tab" value="{{ $tab === 'edit' ? '' : $tab }}"><input type="hidden" name="block" value="{{ $sel['id'] ?? '' }}">
                <button type="submit" data-confirm="작가 {{ $unsent }}명에게 담아 둔 항목을 모아 특집 제안을 보낼까요? 작가 앱에 알림이 가요." style="height: 36px; padding: 0 14px; border-radius: 10px; font-size: 13px; font-weight: 700; border: 0; background: #141413; color: #FFFFFF; cursor: pointer">최종 보내기 · 작가 {{ $unsent }}명</button>
              </form>
            @endif
            @if (in_array($f->status, ['scheduled', 'live'], true))
              <form method="POST" action="{{ route('admin.features.unpublish', $f->id) }}">@csrf<button type="submit" data-confirm="{{ $f->status === 'live' ? '특집을 내릴까요? 앱 목록에서 빠지고 링크로만 볼 수 있어요.' : '예약을 취소하고 기획으로 돌릴까요?' }}" style="{{ $btn }}">{{ $f->status === 'live' ? '게시 내리기' : '예약 취소' }}</button></form>
            @endif
            @if ($f->status === 'draft')
              <form method="POST" action="{{ route('admin.features.publish', $f->id) }}">@csrf
                <button type="submit" @disabled(!$allOk) data-confirm="게시 조건을 모두 채웠어요. {{ $f->starts_at && \Illuminate\Support\Carbon::parse($f->starts_at)->isFuture() ? \App\Support\AdminUi::date($f->starts_at, 'n월 j일 H:i').'에 게시되도록 예약할까요?' : '지금 바로 게시할까요?' }}"
                  style="height: 36px; padding: 0 14px; border-radius: 10px; font-size: 13px; font-weight: 700; border: 0; {{ $allOk ? 'background: #FF5A36; color: #0E0E0F; cursor: pointer' : 'background: #E4E0D8; color: #8A867F' }}">{{ $allOk ? ($f->starts_at && \Illuminate\Support\Carbon::parse($f->starts_at)->isFuture() ? '예약 게시 · '.\App\Support\AdminUi::date($f->starts_at, 'n.j H:i') : '바로 게시') : '예약 게시 (조건 미충족)' }}</button>
              </form>
            @endif
          </div>
        @endif
      </header>

      <nav style="display: flex; flex-wrap: wrap; gap: 4px; border-bottom: 1px solid #E4E0D8">
        <a href="{{ route('admin.features') }}" style="height: 42px; padding: 0 16px; display: flex; align-items: center; font-size: 14px; margin-bottom: -1px; color: #66625B; font-weight: 500; border-bottom: 2px solid transparent">목록</a>
        @foreach (['edit' => '편집', 'artists' => '작가 현황 · 대기 '.$pending, 'stats' => '성과'] as $t => $l)
          <a href="{{ $tabHref($t) }}" @if ($tab === $t) aria-current="page" @endif style="height: 42px; padding: 0 16px; display: flex; align-items: center; font-size: 14px; margin-bottom: -1px; {{ $tab === $t ? 'color: #141413; font-weight: 700; border-bottom: 2px solid #141413' : 'color: #66625B; font-weight: 500; border-bottom: 2px solid transparent' }}">{{ $l }}</a>
        @endforeach
      </nav>

      @if ($tab === 'edit')
        {{-- 특집 정보 --}}
        <form method="POST" action="{{ route('admin.features.meta', $f->id) }}" enctype="multipart/form-data" style="{{ $card }}; padding: 16px; display: flex; flex-direction: column; gap: 12px">
          @csrf
          <input type="hidden" name="block" value="{{ $sel['id'] ?? '' }}">
          <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px">
            <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">제목</span><input name="title" required maxlength="60" value="{{ old('title', $f->title) }}" style="{{ $input }}"></label>
            <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">주소 (영문 · 숫자 · -)</span><input name="slug" required maxlength="60" value="{{ old('slug', $f->slug) }}" style="{{ $input }}"></label>
            <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">종류</span><select name="kind" style="{{ $input }}">@foreach ($kinds as $k => $l)<option value="{{ $k }}" @selected(old('kind', $f->kind) === $k)>{{ $l }}</option>@endforeach</select></label>
            <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">시작 (예약 게시 시각)</span><input type="datetime-local" name="starts_at" value="{{ old('starts_at', $startsAt) }}" style="{{ $input }}"></label>
            <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">끝 (비우면 상시)</span><input type="datetime-local" name="ends_at" value="{{ old('ends_at', $endsAt) }}" style="{{ $input }}"></label>
            <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">태그</span><input name="tags" maxlength="200" value="{{ old('tags', $tags) }}" placeholder="#커버업 #블랙워크 #겨울" style="{{ $input }}"></label>
            <label style="display: flex; flex-direction: column; gap: 6px; grid-column: span 2"><span style="{{ $label }}">한 줄 소개</span><input name="subtitle" maxlength="120" value="{{ old('subtitle', $f->subtitle) }}" placeholder="지우고 싶은 그 타투, 겨울에 덮기 좋은 도안과 작가" style="{{ $input }}"></label>
            <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">히어로 보조 표시</span><input name="badge" maxlength="20" value="{{ old('badge', $f->badge) }}" placeholder="STARTTOO 첫 시즌" style="{{ $input }}"></label>
          </div>
          <div style="display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-end">
            <div style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">노출 위치</span>
              <div style="display: flex; flex-wrap: wrap; gap: 6px">
                @foreach ($placementLabels as $p => $l)
                  <label style="height: 32px; padding: 0 12px; border-radius: 16px; border: 1px solid #E4E0D8; display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 700; cursor: pointer"><input type="checkbox" name="placements[]" value="{{ $p }}" @checked(in_array($p, old('placements', $placements), true))>{{ $l }}</label>
                @endforeach
              </div>
            </div>
            <div style="display: flex; align-items: flex-end; gap: 10px">
              @if ($cover)<img src="{{ $cover }}" alt="대표 이미지" style="width: 48px; height: 60px; object-fit: cover; border-radius: 8px">@endif
              <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">대표 이미지 {{ $cover ? '(바꾸기)' : '(필수)' }}</span><input type="file" name="cover" accept="image/*" style="font-size: 12px"></label>
            </div>
            @if ($can)<button type="submit" style="{{ $btnInk }}; margin-left: auto">정보 저장</button>@endif
          </div>
        </form>

        <div style="display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-start">
          {{-- 블록 목록 --}}
          <section style="{{ $card }}; flex: 1 1 260px; max-width: 320px; padding: 12px; display: flex; flex-direction: column; gap: 6px">
            <div style="padding: 2px 4px 6px; font-size: 14px; font-weight: 700">블록 {{ count($blocks) }}개</div>
            @foreach ($blocks as $b)
              <div style="display: flex; align-items: center; gap: 4px; padding: 8px 4px 8px 8px; border-radius: 10px; {{ $b['on'] ? 'background: #F4F2EE; box-shadow: inset 3px 0 0 #FF5A36' : '' }}">
                <a href="{{ $b['href'] }}" style="flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; color: #141413">
                  <span style="font-size: 13px; font-weight: 700; {{ $b['hidden'] ? 'color: #A8A39A; text-decoration: line-through' : '' }}">{{ $b['name'] }}</span>
                  <span style="font-size: 11px; color: {{ $b['short'] ? '#A3301A' : '#77736B' }}">{{ $b['hidden'] ? '숨김 · ' : '' }}{{ $b['sub'] }}</span>
                </a>
                @if ($can)
                  <form method="POST" action="{{ route('admin.features.block', [$b['id'], 'up']) }}" style="display: contents">@csrf<button type="submit" aria-label="{{ $b['name'] }} 위로" style="width: 26px; height: 26px; border: 0; border-radius: 6px; background: none; color: #77736B; cursor: pointer">↑</button></form>
                  <form method="POST" action="{{ route('admin.features.block', [$b['id'], 'toggle']) }}" style="display: contents">@csrf<button type="submit" aria-label="{{ $b['name'] }} {{ $b['hidden'] ? '보이기' : '숨기기' }}" style="width: 34px; height: 26px; border: 0; border-radius: 6px; background: none; color: #77736B; font-size: 12px; font-weight: 700; cursor: pointer">{{ $b['hidden'] ? '보기' : '숨김' }}</button></form>
                @endif
              </div>
            @endforeach
            @if ($can)
              <form method="POST" action="{{ route('admin.features.blocks.add', $f->id) }}" style="display: flex; gap: 6px; padding-top: 6px; border-top: 1px solid #EFECE6">
                @csrf
                <select name="type" aria-label="추가할 블록" style="{{ $input }}; height: 32px; font-size: 13px">@foreach ($blockTypes as $t => $info)<option value="{{ $t }}">{{ $info[0] }}</option>@endforeach</select>
                <button type="submit" style="height: 32px; padding: 0 10px; border-radius: 8px; border: 0; background: #141413; color: #FFFFFF; font-size: 12px; font-weight: 700; white-space: nowrap; cursor: pointer">+ 블록</button>
              </form>
            @endif
          </section>

          {{-- 블록 설정 --}}
          <section style="{{ $card }}; flex: 999 1 380px; min-width: 0; padding: 18px; display: flex; flex-direction: column; gap: 14px">
            @if (!empty($sel))
              @php $s = $sel['settings']; @endphp
              <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px"><span style="font-size: 16px; font-weight: 900">{{ $sel['name'] }}</span><span style="{{ $muted }}">{{ $sel['rule'] }}</span></div>
              @if ($sel['type'] === 'hero')
                <p style="margin: 0; font-size: 13px; line-height: 1.6; color: #55524C">히어로는 위 「특집 정보」의 대표 이미지 · 제목 · 한 줄 소개 · 기간 · 보조 표시로 만들어져요.</p>
              @else
                <form method="POST" action="{{ route('admin.features.block', [$sel['id'], 'save']) }}" style="display: flex; flex-direction: column; gap: 12px">
                  @csrf
                  @if ($sel['type'] !== 'text')
                    <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">블록 제목</span><input name="title" maxlength="40" value="{{ $s['title'] ?? '' }}" style="{{ $input }}"></label>
                  @endif
                  @if ($sel['type'] === 'text')
                    <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">본문</span><textarea name="body" rows="8" maxlength="4000" style="{{ $area }}" placeholder="문단은 빈 줄로 나눠요.&#10;## 소제목&#10;> “인용” — 정하늘 · 잉크하우스">{{ $s['body'] ?? '' }}</textarea></label>
                  @elseif ($sel['type'] === 'button')
                    <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">설명</span><input name="body" maxlength="200" value="{{ $s['body'] ?? '' }}" style="{{ $input }}"></label>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px">
                      <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">버튼 문구</span><input name="label" maxlength="20" value="{{ $s['label'] ?? '상담 요청하기' }}" style="{{ $input }}"></label>
                      <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">연결</span><select name="action" style="{{ $input }}"><option value="consult" @selected(($s['action'] ?? 'consult') === 'consult')>상담 요청 (특집 작가 고르기)</option><option value="features" @selected(($s['action'] ?? '') === 'features')>특집 목록</option></select></label>
                    </div>
                  @elseif (in_array($sel['type'], ['works', 'stencils'], true))
                    <label style="display: flex; flex-direction: column; gap: 6px; max-width: 200px"><span style="{{ $label }}">열</span><select name="columns" style="{{ $input }}"><option value="2" @selected(($s['columns'] ?? 2) != 3)>2열</option><option value="3" @selected(($s['columns'] ?? 2) == 3)>3열</option></select></label>
                  @elseif ($sel['type'] === 'faq')
                    <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">항목 (한 줄에 「질문 | 답」, 12개까지)</span><textarea name="faq" rows="6" style="{{ $area }}" placeholder="커버업은 몇 회 걸리나요? | 보통 2~3회예요.">{{ $sel['faqText'] }}</textarea></label>
                  @elseif ($sel['type'] === 'related')
                    <label style="display: flex; flex-direction: column; gap: 6px"><span style="{{ $label }}">직접 고르기 (특집 주소, 띄어 써서 4개까지)</span><input name="slugs" value="{{ $sel['slugsText'] }}" placeholder="비우면 같은 종류 · 태그 자동" style="{{ $input }}"></label>
                  @endif
                  @if ($can)
                    <div style="display: flex; gap: 8px; justify-content: flex-end">
                      <button type="submit" style="{{ $btnInk }}">블록 저장</button>
                    </div>
                  @endif
                </form>
              @endif

              @if ($sel['hasItems'] && $f->status === 'ended')
                {{-- 끝난 특집: 새로 담으면 작가에게 제안이 가므로 막는다(서버도 막음). 담긴 항목 · 한마디 · 순서 · 빼기는 그대로 --}}
                <p style="margin: 0; padding: 10px 12px; border-radius: 10px; background: #F4F2EE; font-size: 13px; line-height: 1.5; color: #55524C">끝난 특집이라 작가 · 작품을 새로 담을 수 없어요(작가에게 특집 제안이 가지 않게). 담긴 항목의 순서 · 한마디 · 빼기와 글 · 블록 설정은 고칠 수 있어요.</p>
              @endif
              @if ($sel['hasItems'])
                @if ($f->status !== 'ended')
                <form method="GET" action="{{ route('admin.features') }}" style="display: flex; gap: 8px">
                  <input type="hidden" name="id" value="{{ $f->id }}"><input type="hidden" name="block" value="{{ $sel['id'] }}">
                  <label style="flex: 1; {{ $input }}; display: flex; align-items: center; gap: 8px"><span aria-hidden="true" style="color: #66625B">⌕</span><span style="position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0)">담을 항목 검색</span>
                    <input name="q" value="{{ $sel['q'] }}" placeholder="{{ $sel['type'] === 'artists' ? '작가 이름 · 상점 · 회원 번호' : ($sel['type'] === 'shorts' ? '작가 · 무빙 내용' : '작품 제목 · 설명 · 작가') }}" style="flex: 1; min-width: 0; border: 0; outline: none; font-size: 14px; color: #141413"></label>
                  <button type="submit" style="{{ $btn }}; height: 38px">검색</button>
                </form>
                @if (request()->has('q'))
                  <div style="display: flex; flex-direction: column; border: 1px dashed #D9D4CB; border-radius: 12px; overflow: hidden">
                    @forelse ($sel['candidates'] as $c)
                      <div style="display: flex; align-items: center; gap: 12px; padding: 8px 12px; border-bottom: 1px solid #EFECE6">
                        @if ($c['image'])<img src="{{ $c['image'] }}" alt="" style="width: 36px; height: 36px; object-fit: cover; border-radius: {{ $c['round'] ? '50%' : '8px' }}; flex-shrink: 0">@else<span style="width: 36px; height: 36px; border-radius: {{ $c['round'] ? '50%' : '8px' }}; background: #EFECE6; flex-shrink: 0"></span>@endif
                        <span style="flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px"><span style="font-size: 13px; font-weight: 700">{{ $c['name'] }}</span><span style="{{ $muted }}">{{ $c['sub'] }}</span></span>
                        @if ($can)
                          <form method="POST" action="{{ route('admin.features.items.add', $sel['id']) }}" style="display: contents">@csrf<input type="hidden" name="item" value="{{ $c['id'] }}"><input type="hidden" name="q" value="{{ $sel['q'] }}"><button type="submit" style="{{ $small }}; background: #141413; color: #FFFFFF; border-color: #141413">담기</button></form>
                        @endif
                      </div>
                    @empty
                      <span style="padding: 14px; {{ $muted }}">검색 결과가 없어요. 공개된 원본만 담을 수 있어요.</span>
                    @endforelse
                  </div>
                @endif
                @endif
                <div style="display: flex; flex-direction: column; border: 1px solid #EFECE6; border-radius: 12px; overflow: hidden">
                  @forelse ($sel['items'] as $it)
                    <div style="border-bottom: 1px solid #EFECE6">
                    <div style="display: flex; align-items: center; gap: 12px; padding: 10px 12px; {{ $it['missing'] ? 'opacity: 0.5' : '' }}">
                      @if ($it['image'])<img src="{{ $it['image'] }}" alt="" style="width: 40px; height: 40px; object-fit: cover; border-radius: {{ $it['round'] ? '50%' : '8px' }}; flex-shrink: 0">@else<span style="width: 40px; height: 40px; border-radius: {{ $it['round'] ? '50%' : '8px' }}; background: #EFECE6; flex-shrink: 0"></span>@endif
                      <span style="flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px"><span style="font-size: 13px; font-weight: 700">{{ $it['name'] }}</span><span style="{{ $muted }}">{{ $it['sub'] }}</span></span>
                      <span style="{{ $it['consentStyle'] }}">{{ $it['consent'] }}</span>
                      @if ($can)
                        <form method="POST" action="{{ $it['up'] }}" style="display: contents">@csrf<button type="submit" aria-label="위로" style="width: 26px; height: 26px; border: 0; border-radius: 6px; background: none; color: #77736B; cursor: pointer">↑</button></form>
                        <form method="POST" action="{{ $it['remove'] }}" style="display: contents">@csrf<button type="submit" style="{{ $small }}">빼기</button></form>
                      @endif
                    </div>
                    {{-- 작가 카드 한마디: 앱 작가 카드 아래 「“…”」(작가 1명이면 큰 카드) --}}
                    @if ($it['isArtist'])
                      @if ($can)
                        <form method="POST" action="{{ $it['noteAction'] }}" style="display: flex; gap: 6px; padding: 0 12px 10px 64px">
                          @csrf
                          <input name="note" maxlength="200" value="{{ $it['note'] }}" placeholder="작가 한마디 (선택 · 200자) 예: 레퍼런스 사진 세 장이면 상담이 10분 만에 끝나요." aria-label="{{ $it['name'] }} 한마디" style="{{ $input }}; height: 32px; font-size: 13px">
                          <button type="submit" style="{{ $small }}; height: 32px; white-space: nowrap">저장</button>
                        </form>
                      @elseif ($it['note'] !== '')
                        <p style="margin: 0; padding: 0 12px 10px 64px; font-size: 13px; color: #55524C">“{{ $it['note'] }}”</p>
                      @endif
                    @endif
                    </div>
                  @empty
                    <span style="padding: 16px; {{ $muted }}">아직 담긴 항목이 없어요. 위에서 검색해 담아주세요.</span>
                  @endforelse
                </div>
                <span style="{{ $muted }}">작가를 담으면 바로 특집 제안이 가요(앱 알림 + 스튜디오 카드, 5일 안에 답). 작가가 원본을 숨기거나 지우면 자동으로 빠지고, 동의 대기 항목은 게시 전까지 보이지 않아요.</span>
              @endif

              @if ($can && $sel['type'] !== 'hero')
                <form method="POST" action="{{ route('admin.features.block', [$sel['id'], 'delete']) }}" style="align-self: flex-end">@csrf<button type="submit" data-confirm="{{ $sel['name'] }} 블록을 지울까요? 담긴 항목도 함께 빠져요." style="{{ $small }}; color: #A3301A">블록 지우기</button></form>
              @endif
            @else
              <span style="{{ $muted }}">왼쪽에서 블록을 고르세요.</span>
            @endif
          </section>

          <div style="flex: 1 1 320px; max-width: 360px; display: flex; flex-direction: column; gap: 16px">
            {{-- 게시 조건 --}}
            <section style="{{ $card }}; padding: 16px; display: flex; flex-direction: column; gap: 10px">
              <span style="font-size: 14px; font-weight: 700">게시 조건</span>
              @foreach ($checks as $c)
                <div style="display: flex; align-items: flex-start; gap: 8px; font-size: 13px; line-height: 1.45">
                  <span style="width: 20px; height: 20px; border-radius: 50%; flex-shrink: 0; display: flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 900; {{ $c['ok'] ? 'background: #E3F4E9; color: #1D6B3A' : 'background: #FDE4DE; color: #A3301A' }}">{{ $c['ok'] ? '✓' : '!' }}</span>
                  <span style="flex: 1; display: flex; flex-direction: column; gap: 6px"><span>{{ $c['label'] }}</span>
                    @if (($c['send'] ?? false) && $can && $f->status !== 'ended')
                      @if ($isSample)
                        <span style="font-size: 12px; color: #77736B">샘플 특집은 실제 작가에게 보내지 않아요.</span>
                      @else
                        <form method="POST" action="{{ $sendAction }}" style="display: flex; flex-direction: column; gap: 6px">@csrf<input type="hidden" name="block" value="{{ $sel['id'] ?? '' }}">
                          <textarea name="message" rows="2" maxlength="500" placeholder="작가에게 보낼 한마디 (선택 · 비우면 기본 문구)" style="border-radius: 8px; border: 1px solid #D9D4CB; padding: 8px 10px; font-size: 12px; line-height: 1.5; resize: vertical; font-family: inherit; box-sizing: border-box; width: 100%"></textarea>
                          <span><button type="submit" data-confirm="작가 {{ $unsent }}명에게 담아 둔 항목을 모아 특집 제안을 보낼까요? 작가 앱에 알림이 가요." style="height: 28px; padding: 0 10px; border-radius: 8px; border: 0; background: #141413; color: #FFFFFF; font-size: 12px; font-weight: 700; cursor: pointer">최종 보내기</button></span>
                        </form>
                      @endif
                    @endif
                    @if ($c['fix'] && $can)
                      <span style="display: flex; flex-wrap: wrap; gap: 6px">
                        <form method="POST" action="{{ route('admin.features.drop', $f->id) }}">@csrf<input type="hidden" name="block" value="{{ $sel['id'] ?? '' }}"><button type="submit" data-confirm="답하지 않은 작가의 항목을 빼고 진행할까요? 그 작가 작품은 게시되지 않아요." style="height: 28px; padding: 0 10px; border-radius: 8px; border: 0; background: #141413; color: #FFFFFF; font-size: 12px; font-weight: 700; cursor: pointer">대기 항목 빼고 진행</button></form>
                        <a href="{{ $tabHref('artists') }}" style="height: 28px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center">작가 현황</a>
                      </span>
                    @endif
                  </span>
                </div>
              @endforeach
            </section>
            {{-- 폰 미리보기(대기 항목 포함, 숨긴 블록 제외) --}}
            <section style="{{ $card }}; padding: 14px; display: flex; flex-direction: column; align-items: center; gap: 8px; background: #EAE7E1">
              <span style="font-size: 12px; font-weight: 700; color: #55524C">폰 미리보기 · 대기 항목 포함</span>
              {{-- grid: 블록이 많아도 줄어들지 않고 스크롤된다(세로 flex 는 overflow:hidden 블록을 0 높이로 눌러 글이 사라졌다) --}}
              <div style="width: 300px; max-width: 100%; height: 600px; border-radius: 28px; background: #0E0E0F; padding: 10px; box-sizing: border-box; overflow-y: auto; display: grid; align-content: start; gap: 10px; color: #F2EFEA">
                @foreach ($preview as $p)
                  @continue($p['hidden'])
                  @php $on = isset($sel['id']) && $sel['id'] === $p['id']; $outline = $on ? 'outline: 2px solid #FF5A36; outline-offset: 1px; border-radius: 8px;' : ''; @endphp
                  @if ($p['type'] === 'hero')
                    <div style="{{ $outline }} min-height: 150px; border-radius: 10px; padding: 10px; position: relative; overflow: hidden; display: flex; flex-direction: column; justify-content: flex-end; gap: 4px; background: {{ $cover ? '#1A1A1C url('.$cover.') center/cover' : 'linear-gradient(160deg, #2C3440, #14181E)' }}">
                      <span style="position: absolute; inset: 0; background: linear-gradient(0deg, rgba(14,14,15,0.9), rgba(14,14,15,0) 70%)"></span>
                      <span style="position: relative; font-size: 10px; color: #FF8A6E; font-weight: 700">{{ $kinds[$f->kind] ?? '' }} 특집{{ $f->badge ? ' · '.$f->badge : '' }}</span>
                      <span style="position: relative; font-size: 16px; font-weight: 900; line-height: 1.25">{{ $f->title }}</span>
                      <span style="position: relative; font-size: 10px; color: #D6D2CB">{{ $f->subtitle }}</span>
                    </div>
                  @elseif ($p['type'] === 'text')
                    {{-- 앱과 같은 규칙: 빈 줄로 문단, 「## 」 소제목, 「> 」 인용(「— 」 말한 사람) --}}
                    <div style="{{ $outline }} padding: 4px; display: flex; flex-direction: column; gap: 8px">
                      @forelse (array_filter(array_map('trim', preg_split('/\n\s*\n/', str_replace("\r\n", "\n", (string) $p['body'])))) as $para)
                        @if (str_starts_with($para, '## '))
                          <span style="font-size: 12px; font-weight: 900; line-height: 1.4">{{ trim(substr($para, 3)) }}</span>
                        @elseif (str_starts_with($para, '>'))
                          @php $q = array_values(array_filter(array_map(fn ($l) => trim(preg_replace('/^>\s?/', '', $l)), explode("\n", $para)))); $by = $q && str_starts_with(end($q), '—') ? trim(ltrim(array_pop($q), '—')) : null; @endphp
                          <span style="padding-left: 8px; border-left: 2px solid #FF5A36; font-size: 11px; font-weight: 700; line-height: 1.5; white-space: pre-line">{{ implode("\n", $q) }}@if ($by)<span style="display: block; margin-top: 3px; font-size: 9px; font-weight: 500; color: #A19D96">{{ $by }}</span>@endif</span>
                        @else
                          <span style="font-size: 10px; line-height: 1.7; color: #E4E0D9; white-space: pre-line">{{ $para }}</span>
                        @endif
                      @empty
                        <span style="font-size: 10px; color: #A19D96">글 · 비어 있음</span>
                      @endforelse
                    </div>
                  @elseif ($p['type'] === 'button')
                    <div style="{{ $outline }} padding: 10px; border-radius: 10px; background: #1A1A1C; display: flex; flex-direction: column; gap: 6px"><span style="font-size: 11px; font-weight: 700">{{ $p['title'] }}</span><span style="height: 30px; border-radius: 8px; background: #FF5A36; color: #0E0E0F; font-size: 11px; font-weight: 700; display: flex; align-items: center; justify-content: center">{{ $p['label'] }}</span></div>
                  @elseif ($p['type'] === 'faq')
                    <div style="{{ $outline }} padding: 4px; font-size: 11px; font-weight: 700">{{ $p['title'] ?: 'FAQ' }} · {{ count($p['items']) }}</div>
                  @else
                    @php
                      $items = $p['items'] ?? [];
                      $cols = match ($p['type']) { 'artists' => 4, 'shorts' => 3, 'related' => 2, default => $p['columns'] ?? 2 };
                      $ratio = match ($p['type']) { 'artists' => '1 / 1', 'shorts' => '9 / 16', 'related' => '4 / 3', default => '4 / 5' };
                      // 앱과 같은 규칙: 작가 1명(FEAT-02C) · 작품 그리드 1개는 크게(도안 블록은 그대로 그리드)
                      $solo = count($items) === 1 && in_array($p['type'], ['artists', 'works'], true) ? $items[0] : null;
                      $soloDim = $solo && ($solo['consent'] ?? 'accepted') === 'pending' ? 'opacity: 0.4;' : '';
                      $soloBtn = 'flex: 1; height: 26px; border-radius: 7px; font-size: 10px; font-weight: 700; display: flex; align-items: center; justify-content: center';
                      $soloBg = fn ($url) => 'background: '.($url ? '#232326 url('.$url.') center/cover' : '#232326');
                    @endphp
                    @if ($solo && $p['type'] === 'artists')
                      @php
                        $soloWorks = $solo['works'] ?? [];
                        $soloMeta = implode(' · ', array_filter([$solo['place'] ?? '', isset($solo['rating']) ? '리뷰 '.number_format((float) $solo['rating'], 1).' ('.($solo['review_count'] ?? 0).')' : '']));
                      @endphp
                      <div style="{{ $outline }} padding: 4px; display: flex; flex-direction: column; gap: 5px">
                        <span style="font-size: 11px; font-weight: 700">{{ $p['title'] ?: '이번 특집의 작가' }}</span>
                        <div style="{{ $soloDim }} border-radius: 10px; overflow: hidden; background: #1A1A1C">
                          @if ($soloWorks)
                            {{-- 작품 콜라주: 큰 1 + 작은 2 --}}
                            <div style="height: 150px; display: grid; grid-template-columns: 2fr 1fr; grid-template-rows: 1fr 1fr; gap: 2px">
                              <span style="grid-row: span 2; {{ $soloBg($soloWorks[0]['image_url'] ?? null) }}"></span>
                              <span style="{{ $soloBg($soloWorks[1]['image_url'] ?? null) }}"></span>
                              <span style="position: relative; {{ $soloBg($soloWorks[2]['image_url'] ?? null) }}">@if (($solo['work_count'] ?? 0) > 0)<span style="position: absolute; right: 5px; bottom: 5px; padding: 2px 6px; border-radius: 99px; background: rgba(14,14,15,0.72); font-size: 9px; font-weight: 700">작품 {{ $solo['work_count'] }}</span>@endif</span>
                            </div>
                          @endif
                          <div style="padding: 10px; display: flex; flex-direction: column; gap: 8px">
                            <div style="display: flex; align-items: center; gap: 8px">
                              <span style="width: 34px; height: 34px; flex: none; border-radius: 50%; border: 2px solid #FF5A36; box-sizing: border-box; {{ $soloBg($solo['avatar_url'] ?? null) }}"></span>
                              <span style="flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px">
                                <span style="font-size: 12px; font-weight: 900; white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ $solo['nickname'] ?? '' }}{{ !empty($solo['studio_name']) ? ' · '.$solo['studio_name'] : '' }}</span>
                                @if ($soloMeta !== '')<span style="font-size: 9px; color: #A19D96">{{ $soloMeta }}</span>@endif
                              </span>
                              <span style="height: 22px; padding: 0 9px; border-radius: 11px; background: #FF5A36; color: #0E0E0F; font-size: 9px; font-weight: 700; display: flex; align-items: center">팔로우</span>
                            </div>
                            @if (!empty($solo['note']))<span style="font-size: 10px; line-height: 1.6; color: #D6D2CB">“{{ $solo['note'] }}”</span>@endif
                            <div style="display: flex; gap: 5px"><span style="{{ $soloBtn }}; border: 1px solid #3A3A3E">상점 보기</span><span style="{{ $soloBtn }}; background: #FF5A36; color: #0E0E0F">상담 요청</span></div>
                          </div>
                        </div>
                      </div>
                    @elseif ($solo)
                      @php $soloMeta = implode(' · ', array_filter([$solo['artist_name'] ?? '', ($solo['kind'] ?? '') === 'design' ? (($solo['price'] ?? null) === null ? '가격 문의' : number_format($solo['price']).'원') : ''])); @endphp
                      <div style="{{ $outline }} padding: 4px; display: flex; flex-direction: column; gap: 5px">
                        <span style="font-size: 11px; font-weight: 700">{{ $p['title'] ?: '작품' }}</span>
                        <div style="{{ $soloDim }} border-radius: 10px; overflow: hidden; background: #1A1A1C">
                          <span style="display: block; aspect-ratio: 4 / 5; {{ $soloBg($solo['image_url'] ?? null) }}"></span>
                          <div style="padding: 10px; display: flex; flex-direction: column; gap: 4px">
                            @if (($solo['title'] ?? '') !== '')<span style="font-size: 12px; font-weight: 900; line-height: 1.35; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden">{{ $solo['title'] }}</span>@endif
                            @if ($soloMeta !== '')<span style="font-size: 9px; color: #A19D96">{{ $soloMeta }}</span>@endif
                            <div style="display: flex; gap: 5px; margin-top: 6px"><span style="{{ $soloBtn }}; border: 1px solid #3A3A3E">{{ ($solo['kind'] ?? '') === 'design' ? '도안 보기' : '작품 보기' }}</span><span style="{{ $soloBtn }}; background: #FF5A36; color: #0E0E0F">이 작품으로 상담</span></div>
                          </div>
                        </div>
                      </div>
                    @else
                      <div style="{{ $outline }} padding: 4px; display: flex; flex-direction: column; gap: 5px">
                        <span style="font-size: 11px; font-weight: 700">{{ $p['title'] ?: $blockTypes[$p['type']][0] }} · {{ count($items) }}</span>
                        <span style="display: grid; grid-template-columns: repeat({{ $cols }}, minmax(0, 1fr)); gap: 3px">
                          @foreach (array_slice($items, 0, $cols * 2) as $x)
                            @php $img = $x['image_url'] ?? $x['avatar_url'] ?? $x['poster_url'] ?? $x['cover_url'] ?? null; @endphp
                            <span style="aspect-ratio: {{ $ratio }}; border-radius: {{ $p['type'] === 'artists' ? '50%' : '4px' }}; background: {{ $img ? '#232326 url('.$img.') center/cover' : '#232326' }}; {{ ($x['consent'] ?? 'accepted') === 'pending' ? 'opacity: 0.4' : '' }}"></span>
                          @endforeach
                        </span>
                      </div>
                    @endif
                  @endif
                @endforeach
              </div>
            </section>
          </div>
        </div>
      @elseif ($tab === 'artists')
        @if ($unsent > 0 && $f->status !== 'ended')
          <div role="status" style="{{ $card }}; padding: 12px 16px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; background: #FFF7E6; border-color: #F1DDB0">
            <span style="font-size: 13px; color: #6B4E12">아직 보내지 않은 특집 제안이 있어요 · 작가 {{ $unsent }}명. 다 담았으면 위의 「최종 보내기」를 눌러주세요.{{ $isSample ? ' (샘플 특집은 보내지 않아요)' : '' }}</span>
          </div>
        @endif
        <section style="{{ $card }}; overflow: hidden">
          <div style="overflow-x: auto">
            <table style="width: 100%; min-width: 720px; border-collapse: collapse">
              <thead><tr><th style="{{ $th }}; padding-left: 16px">작가</th><th style="{{ $th }}">담긴 항목</th><th style="{{ $th }}">제안</th><th style="{{ $th }}">동의</th><th style="{{ $th }}">SNS</th><th style="{{ $th }}; padding-right: 16px">처리</th></tr></thead>
              <tbody>
                @forelse ($invites as $a)
                  <tr>
                    <td style="{{ $td }}; padding-left: 16px; font-weight: 700">{{ $a['name'] }}</td>
                    <td style="{{ $td }}; color: #55524C">{{ $a['works'] }}</td>
                    <td style="{{ $td }}; color: #66625B; white-space: nowrap">{{ $a['sent'] }}<span style="display: block; font-size: 11px">{{ $a['due'] }}</span></td>
                    <td style="{{ $td }}"><span style="{{ $a['consentStyle'] }}">{{ $a['consent'] }}</span>@if ($a['reason'])<span style="display: block; margin-top: 4px; font-size: 11px; color: #77736B">{{ $a['reason'] }}</span>@endif</td>
                    <td style="{{ $td }}; color: #66625B">{{ $a['sns'] }}</td>
                    <td style="{{ $td }}; padding-right: 16px">
                      @if ($can && $a['canResend'])
                        <form method="POST" action="{{ $a['resend'] }}">@csrf<button type="submit" style="{{ $small }}">다시 요청</button></form>
                      @endif
                    </td>
                  </tr>
                @empty
                  <tr><td colspan="6" style="padding: 32px 16px; font-size: 14px; color: #66625B; text-align: center">아직 담은 작가가 없어요. 편집 탭에서 작가 · 작품을 담고 「최종 보내기」를 누르면 특집 제안이 가요.</td></tr>
                @endforelse
              </tbody>
            </table>
          </div>
        </section>
        <p style="margin: 0; {{ $muted }}">답이 없으면 기한(보낸 날 + 5일, 시작 전날 18시 중 빠른 때)에 자동으로 빠진 채 게시돼요. 작가가 게시 후 「특집에서 빼기」를 하면 블록 최소 개수를 다시 검사하고 사이드바에 알려드려요.</p>
      @else
        @php
          $k = [['조회', number_format($stats['views']), '본 사람 '.number_format($stats['uniques']), '#141413'],
            ['끝까지 본 비율', $stats['complete_rate'].'%', '마지막 블록까지', '#141413'],
            ['작가 상점 방문', number_format($stats['shop_visits']), '특집에서 들어감', '#141413'],
            ['상담 요청', number_format($stats['consults']), '7일 안 · 주 지표', '#FF5A36'],
            ['피팅 시작', number_format($stats['fittings']), '도안 블록', '#141413'],
            ['저장 · 공유', number_format($stats['saves']).' · '.number_format($stats['shares']), '특집 저장 · 링크 공유', '#141413']];
          $maxClick = max([1, ...array_values($stats['clicks'])]);
          $srcLabel = ['discover' => '발견', 'feed' => '홈 피드', 'list' => '특집 목록', 'push' => '알림', 'link' => '공유 링크', 'related' => '다른 특집', 'studio' => '스튜디오'];
        @endphp
        <section style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px">
          @foreach ($k as [$l, $v, $sub, $color])
            <div style="{{ $card }}; padding: 14px 16px; display: flex; flex-direction: column; gap: 4px"><span style="{{ $muted }}">{{ $l }}</span><strong style="font-family: Unbounded, 'Arial Black', sans-serif; font-size: 22px; font-weight: 700; color: {{ $color }}">{{ $v }}</strong><span style="font-size: 11px; color: #77736B">{{ $sub }}</span></div>
          @endforeach
        </section>
        <div style="display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-start">
          <section style="{{ $card }}; flex: 2 1 420px; padding: 18px; display: flex; flex-direction: column; gap: 10px">
            <span style="font-size: 14px; font-weight: 700">블록별 클릭</span>
            @forelse ($stats['clicks'] as $type => $n)
              <div style="display: grid; grid-template-columns: 120px 1fr 60px; align-items: center; gap: 10px; font-size: 13px"><span>{{ $blockTypes[$type][0] ?? $type }}</span><span style="height: 10px; border-radius: 5px; background: #EFECE6; overflow: hidden"><span style="display: block; height: 100%; border-radius: 5px; background: {{ $type === 'button' ? '#FF5A36' : '#141413' }}; width: {{ round($n / $maxClick * 100) }}%"></span></span><span style="text-align: right; font-weight: 700">{{ number_format($n) }}</span></div>
            @empty
              <span style="{{ $muted }}">아직 클릭 기록이 없어요.</span>
            @endforelse
          </section>
          <section style="{{ $card }}; flex: 1 1 260px; padding: 18px; display: flex; flex-direction: column; gap: 10px">
            <span style="font-size: 14px; font-weight: 700">들어온 곳 · 본 사람</span>
            @forelse ($stats['sources'] as $src => $n)
              <div style="display: flex; justify-content: space-between; font-size: 13px"><span>{{ $srcLabel[$src] ?? $src }}</span><span style="font-weight: 700">{{ number_format($n) }}</span></div>
            @empty
              <span style="{{ $muted }}">아직 기록이 없어요.</span>
            @endforelse
          </section>
        </div>
        <p style="margin: 0; {{ $muted }}">상담 요청은 특집을 본 회원이 7일 안에 이 특집의 작가에게 낸 상담 수예요. 날짜는 한국 시간 기준이에요.</p>
      @endif
    @endif
    @include('admin.partials.terms')
  </div>
@endsection
