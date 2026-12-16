@extends('admin.layouts.app')
@section('title', '콘텐츠 상세 · ' . $code)
@section('content')
@php
  $card = 'background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px';
  $btn = 'height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; cursor: pointer';
  $line = 'display: flex; gap: 12px; padding: 10px 0; border-bottom: 1px solid #F0EDE7; font-size: 14px';
  $key = 'flex: 0 0 120px; color: #66625B';
@endphp

  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 20px">
    <a href="{{ $backHref }}" style="font-size: 13px; font-weight: 700; color: #66625B; text-decoration: none">{{ $backLabel }}</a>
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px; min-width: 0">
        <span style="font-size: 13px; color: #66625B">{{ $kind }} · <span style="font-family: ui-monospace, Menlo, monospace">{{ $code }}</span></span>
        <h1 style="margin: 0; font-size: 24px; font-weight: 900; letter-spacing: -0.5px; overflow-wrap: anywhere">{{ $title }}</h1>
        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px"><span style="{{ $pill }}">{{ $state }}</span>@if ($removedAt)<span style="font-size: 12px; color: #66625B">삭제 {{ $removedAt }}</span>@endif</div>
      </div>
      <form method="POST" action="{{ $bulkAction }}" style="display: flex; flex-wrap: wrap; gap: 8px">
        @csrf
        <input type="hidden" name="ids[]" value="{{ $key }}">
        @if ($publicHref)<a href="{{ $publicHref }}" target="_blank" rel="noopener" style="{{ $btn }}; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">공개 페이지</a>@endif
        @if ($videoHref)<a href="{{ $videoHref }}" target="_blank" rel="noopener" style="{{ $btn }}; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">▶ 영상 보기</a>@endif
        @if ($can['hide'])
          @if ($hidden)
            @if ($can['restore'])<button type="submit" name="action" value="show" style="{{ $btn }}; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">다시 노출</button>@endif
          @else
            <button type="submit" name="action" value="hide" style="{{ $btn }}; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">숨김</button>
          @endif
        @endif
        @if ($can['recommend'])<button type="submit" name="action" value="unrecommend" style="{{ $btn }}; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">추천 제외</button>@endif
        @if ($can['delete'])<button type="submit" name="action" value="delete" data-confirm="이 콘텐츠를 삭제할까요? 앱에서 바로 사라지고, 되돌리기는 최고 관리자만 할 수 있어요." style="{{ $btn }}; border: 0; background: #FF5A36; color: #0E0E0F">삭제</button>@endif
      </form>
    </header>

    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      <div style="{{ $card }}; flex: 3 1 520px; min-width: 0; padding: 20px; display: flex; flex-direction: column; gap: 16px">
        @if ($images)
          <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(min(200px, 100%), 1fr)); gap: 10px">
            @foreach ($images as $src)
              <a href="{{ $src }}" target="_blank" rel="noopener" style="display: block; aspect-ratio: 1; border-radius: 12px; overflow: hidden; background: #E4E0D8"><img src="{{ $src }}" alt="" loading="lazy" style="width: 100%; height: 100%; object-fit: cover"></a>
            @endforeach
          </div>
        @endif
        <div style="font-size: 15px; line-height: 1.7; color: #141413; white-space: pre-line; overflow-wrap: anywhere">{{ $body !== '' ? $body : '(본문 없음)' }}</div>
      </div>

      <div style="flex: 2 1 340px; min-width: 0; display: flex; flex-direction: column; gap: 14px">
        <div style="{{ $card }}; padding: 8px 20px">
          <div style="{{ $line }}"><span style="{{ $key }}">작성자</span><span><a href="{{ $authorHref }}" style="color: #141413; font-weight: 700; text-decoration: underline">{{ $author }}</a> · <a href="{{ $authorItemsHref }}" style="color: #1F4F99; font-size: 13px">이 회원 글</a></span></div>
          <div style="{{ $line }}"><span style="{{ $key }}">등록</span><span>{{ $created }}@if ($updated) · 수정 {{ $updated }}@endif</span></div>
          @foreach ($meta as $k => $v)
            <div style="{{ $line }}"><span style="{{ $key }}">{{ $k }}</span><span style="min-width: 0; overflow-wrap: anywhere">@if (is_array($v))<a href="{{ $v['href'] }}" style="color: #1F4F99; font-weight: 700">{{ $v['label'] }}</a>@else{{ $v }}@endif</span></div>
          @endforeach
        </div>

        <div style="{{ $card }}; overflow: hidden">
          <h2 style="margin: 0; padding: 16px 20px; font-size: 15px; font-weight: 700; border-bottom: 1px solid #E4E0D8">받은 신고 {{ count($reports) }}건@if (count($reports) >= 20) <span style="font-size: 12px; color: #66625B; font-weight: 400">(최근 20건)</span>@endif</h2>
          @forelse ($reports as $r)
            <a href="{{ $r['href'] }}" style="display: flex; flex-direction: column; gap: 4px; padding: 12px 20px; border-bottom: 1px solid #F0EDE7; color: #141413; text-decoration: none">
              <span style="display: flex; flex-wrap: wrap; align-items: center; gap: 6px"><span style="{{ $r['pill'] }}">{{ $r['state'] }}</span><strong style="font-size: 14px">{{ $r['reason'] }}</strong></span>
              @if ($r['details'] !== '')<span style="font-size: 13px; color: #55524C">{{ $r['details'] }}</span>@endif
              <span style="font-size: 12px; color: #66625B">{{ $r['who'] }} · {{ $r['at'] }}</span>
            </a>
          @empty
            <p style="margin: 0; padding: 24px 20px; font-size: 14px; color: #66625B; text-align: center">받은 신고가 없어요.</p>
          @endforelse
        </div>
      </div>
    </section>
    @include('admin.partials.terms')
  </div>
@endsection
