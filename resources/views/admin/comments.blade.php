@extends('admin.layouts.app')
@section('title', '콘텐츠 · 댓글')
@section('content')

  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">콘텐츠</h1>
        <p style="margin: 0; font-size: 14px; color: #66625B">작품 · 도안 · 피팅 도안 · 커뮤니티 게시물 · 댓글의 노출 상태를 관리해요. 회원의 신체 사진은 저장 · 열람하지 않아요.</p>
      </div>
      <form method="GET" action="{{ route('admin.contents') }}" style="display: flex; flex-wrap: wrap; gap: 8px">
        <label style="height: 40px; min-width: 260px; border-radius: 10px; border: 1px solid #D9D4CB; background: #FFFFFF; display: flex; align-items: center; gap: 8px; padding: 0 12px; color: #66625B"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg><span style="position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0)">콘텐츠 검색</span><input type="search" name="q" maxlength="40" placeholder="제목 · 작성자 · #번호" style="flex: 1; min-width: 0; border: 0; outline: none; font-size: 14px; color: #141413"></label>
      </form>
    </header>
    <section style="display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between">
      <div style="display: flex; flex-wrap: wrap; gap: 6px">
        @foreach ($contentTabs as $t)
          <a href="{{ $t['href'] }}" class="btn-a" style="height: 36px; padding: 0 14px; box-sizing: border-box; border-radius: 18px; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; background: #FFFFFF; color: #55524C; border: 1px solid #E4E0D8">{{ $t['label'] }}</a>
        @endforeach
        <a href="{{ route('admin.contents.comments') }}" aria-current="page" class="btn-a" style="height: 36px; padding: 0 14px; box-sizing: border-box; border-radius: 18px; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; background: #141413; color: #FFFFFF; border: 1px solid #141413">댓글@if ($badge > 0)<span style="min-width: 20px; height: 18px; padding: 0 5px; box-sizing: border-box; border-radius: 9px; background: #FF5A36; color: #0E0E0F; font-size: 11px; display: inline-flex; align-items: center; justify-content: center">{{ $badge > 99 ? '99+' : $badge }}</span>@endif</a>
      </div>
      @if ($target || $author)
        <a href="{{ \App\Support\AdminUi::url(['target' => null, 'author' => null, 'page' => null]) }}" class="btn-a" style="height: 36px; padding: 0 14px; border-radius: 10px; background: #141413; color: #FFFFFF; font-size: 13px; font-weight: 700">{{ $target ? '이 댓글만' : \App\Support\AdminUi::ref('U', $author) . ' 댓글만' }} · 해제</a>
      @endif
    </section>

    <section style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px">
      @foreach ($stats as $k)
        <a href="{{ $k['href'] }}" style="{{ $k['style'] }}"><span style="font-size: 12px; color: #66625B">{{ $k['label'] }}</span><strong style="font-family: Unbounded, 'Arial Black', sans-serif; font-size: 22px; font-weight: 700; color: {{ $k['color'] }}">{{ $k['n'] }}</strong><span style="font-size: 11px; color: #77736B">{{ $k['sub'] }}</span></a>
      @endforeach
    </section>

    <section style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center">
      <span style="font-size: 13px; color: #55524C; font-weight: 700">위치</span>
      @foreach ($places as $p)<a href="{{ $p['href'] }}" class="btn-a" style="{{ $p['style'] }}">{{ $p['label'] }}</a>@endforeach
      <span style="flex: 1"></span>
      <form method="GET" action="{{ route('admin.contents.comments') }}" style="display: contents">
        @foreach (['f', 'place', 'author'] as $k) @if (request($k))<input type="hidden" name="{{ $k }}" value="{{ request($k) }}">@endif @endforeach
        <label style="height: 38px; min-width: 240px; border-radius: 10px; border: 1px solid #D9D4CB; background: #FFFFFF; display: flex; align-items: center; gap: 8px; padding: 0 12px; color: #66625B"><span style="position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0)">댓글 검색</span><input type="search" name="q" value="{{ $q }}" maxlength="40" placeholder="댓글 내용, 작성자, @멘션" style="flex: 1; min-width: 0; border: 0; outline: none; font-size: 14px; color: #141413"></label>
      </form>
    </section>

    <form method="POST" action="{{ $bulkAction }}" style="display: contents" data-bulk-form>
    @csrf
    @if ($can['any'])
      <section data-bulk-bar hidden style="padding: 12px 16px; border-radius: 12px; background: #141413; color: #FFFFFF; display: flex; flex-wrap: wrap; align-items: center; gap: 10px">
        <span data-bulk-count style="flex: 1; font-size: 14px; font-weight: 700">0개 선택됨</span>
        @if ($can['hide'])
          <button type="submit" name="action" value="show" style="height: 36px; padding: 0 14px; border-radius: 8px; border: 1px solid #3A3A3E; background: none; color: #FFFFFF; font-size: 13px; font-weight: 700">복구</button>
          <button type="submit" name="action" value="hide" style="height: 36px; padding: 0 14px; border-radius: 8px; border: 1px solid #3A3A3E; background: none; color: #FFFFFF; font-size: 13px; font-weight: 700">숨김</button>
        @endif
        @if ($can['delete'])
          <button type="submit" name="action" value="delete" data-confirm="선택한 댓글을 삭제할까요? 앱에서 바로 사라지고 작성자에게 삭제 안내가 가요. 되돌리기는 최고 관리자만 할 수 있어요." style="height: 36px; padding: 0 14px; border-radius: 8px; border: 0; background: #FF5A36; color: #0E0E0F; font-size: 13px; font-weight: 700">삭제 (작성자에게 알림)</button>
        @endif
      </section>
    @endif

    <section style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; overflow-x: auto">
      <table style="width: 100%; min-width: 980px; border-collapse: collapse; font-size: 13px">
        <thead><tr style="text-align: left; color: #66625B; border-bottom: 1px solid #E4E0D8">
          <th style="width: 44px; padding: 12px 0 12px 16px"><span style="position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0)">선택</span></th>
          <th style="padding: 12px">댓글</th><th style="padding: 12px; width: 120px">작성자</th><th style="padding: 12px; width: 210px">원글</th><th style="padding: 12px; width: 90px">신고</th><th style="padding: 12px; width: 92px">상태</th><th style="padding: 12px; width: 70px">작성</th><th style="padding: 12px 16px 12px 12px; width: 150px">처리</th>
        </tr></thead>
        <tbody>
          @foreach ($items as $r)
            <tr style="border-bottom: 1px solid #EFECE6; vertical-align: top">
              <td style="padding: 14px 0 14px 16px">@if ($can['any'])<input type="checkbox" name="ids[]" value="{{ $r['key'] }}" data-bulk-check aria-label="{{ $r['aria'] }}" style="width: 18px; height: 18px; margin: 0; accent-color: #141413">@endif</td>
              <td style="padding: 14px 12px">
                <div style="display: flex; flex-direction: column; gap: 6px">
                  <span style="line-height: 1.5; {{ $r['textStyle'] }}">@if ($r['mention'])<span style="color: #B93415; font-weight: 700">{{ '@' . $r['mention'] }} </span>@endif{{ $r['text'] }}</span>
                  @if ($r['flags'])<span style="display: flex; flex-wrap: wrap; gap: 4px">@foreach ($r['flags'] as $fl)<span style="{{ $fl['style'] }}">{{ $fl['label'] }}</span>@endforeach</span>@endif
                  <details>
                    <summary style="list-style: none; cursor: pointer; align-self: flex-start; height: 26px; display: inline-flex; align-items: center; color: #55524C; font-size: 12px; font-weight: 700">▸ {{ $r['ctxLabel'] }}</summary>
                    <div style="margin-top: 4px; padding: 10px 12px; border-radius: 10px; background: #F4F2EE; display: flex; flex-direction: column; gap: 6px; font-size: 12px; color: #55524C; line-height: 1.5">
                      @foreach ($r['ctx'] as $c)<span style="{{ $c['style'] }}"><strong style="color: #141413">{{ $c['who'] }}</strong> {{ $c['text'] }}</span>@endforeach
                    </div>
                  </details>
                </div>
              </td>
              <td style="padding: 14px 12px"><div style="display: flex; flex-direction: column; gap: 2px">@if ($r['authorHref'])<a href="{{ $r['authorHref'] }}" style="font-weight: 700">{{ $r['author'] }}</a>@else<span style="font-weight: 700">{{ $r['author'] }}</span>@endif<span style="{{ $r['authorSubStyle'] }}">{{ $r['authorSub'] }}</span></div></td>
              <td style="padding: 14px 12px"><div style="display: flex; flex-direction: column; gap: 3px"><span style="{{ $r['placeStyle'] }}">{{ $r['place'] }}</span>@if ($r['postHref'])<a href="{{ $r['postHref'] }}" style="font-size: 12px; color: #55524C; line-height: 1.4">{{ $r['post'] }}</a>@else<span style="font-size: 12px; color: #55524C; line-height: 1.4">{{ $r['post'] }}</span>@endif</div></td>
              <td style="padding: 14px 12px">@if ($r['reportsHref'])<a href="{{ $r['reportsHref'] }}" style="font-weight: 700; color: {{ $r['repColor'] }}">{{ $r['reports'] }}</a>@else<span style="font-weight: 700; color: {{ $r['repColor'] }}">{{ $r['reports'] }}</span>@endif</td>
              <td style="padding: 14px 12px"><span style="{{ $r['pill'] }}">{{ $r['state'] }}</span></td>
              <td style="padding: 14px 12px; color: #66625B">{{ $r['date'] }}</td>
              <td style="padding: 14px 16px 14px 12px"><div style="display: flex; gap: 6px; flex-wrap: wrap">
                @if ($r['flip'])
                  <button type="submit" name="row" value="{{ $r['flip']['action'] }}|{{ $r['key'] }}" style="height: 32px; padding: 0 12px; border-radius: 8px; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413; font-size: 12px; font-weight: 700">{{ $r['flip']['label'] }}</button>
                @endif
                @if ($r['canDelete'])
                  <button type="submit" name="row" value="delete|{{ $r['key'] }}" aria-label="{{ $r['delAria'] }}" data-confirm="이 댓글을 삭제할까요? 앱에서 바로 사라지고 작성자에게 삭제 안내가 가요." style="height: 32px; padding: 0 10px; border-radius: 8px; border: 0; background: #FDE4DE; color: #A3301A; font-size: 12px; font-weight: 700">삭제</button>
                @endif
              </div></td>
            </tr>
          @endforeach
        </tbody>
      </table>
      @if (!$items)<div style="padding: 48px; text-align: center; color: #66625B; font-size: 14px">조건에 맞는 댓글이 없어요</div>@endif
    </section>
    </form>

    <div style="display: flex; justify-content: space-between; align-items: center; font-size: 13px; color: #66625B">
      <span>{{ $totalLabel }}</span>
      @include('admin.partials.pages')
    </div>
    <p style="margin: 0; font-size: 12px; color: #77736B">숨김 · 삭제는 신고함의 처리 기록과 감사 로그에 남아요. 숨김 · 삭제하면 그 댓글의 미처리 신고도 함께 처리 완료돼요. 같은 작성자 댓글이 {{ \App\Http\Controllers\Admin\AdminCommentsController::WARN_HIDDEN }}번 숨김되면 회원 관리에서 경고 대상으로 표시돼요.</p>
    @include('admin.partials.terms')
  </div>
@endsection
