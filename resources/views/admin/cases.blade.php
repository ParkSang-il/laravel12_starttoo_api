@extends('admin.layouts.app')
@section('title', '노쇼 판정 · 시술 완료 확인')
@section('content')

  {{-- 디자인 AdminCases(M-NS-01). 「시술 불만 · 제재」 탭은 그 기능(Phase 4 · 5)과 함께 붙인다 --}}
  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">노쇼 판정 · 시술 완료 확인</h1>
        <p style="margin: 0; font-size: 14px; color: #66625B">이의 · 신고는 7영업일 안에 판정해요. 판정 전까지 관련 정산은 보류돼요.</p>
      </div>
    </header>

    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 2 1 420px; min-width: 0; overflow: hidden">
        <div role="tablist" style="padding: 14px 16px; display: flex; flex-wrap: wrap; gap: 6px; border-bottom: 1px solid #E4E0D8">
          @foreach ($tabs as $t)
            <a role="tab" href="{{ $t['href'] }}" class="btn-a" style="{{ $t['style'] }}">{{ $t['label'] }}</a>
          @endforeach
        </div>
        @forelse ($cases as $c)
          <a href="{{ $c['href'] }}" class="btn-a" style="width: 100%; box-sizing: border-box; padding: 14px 18px; border-bottom: 1px solid #F0EDE7; {{ $c['bg'] }}; display: flex; flex-direction: column; gap: 6px; text-align: left; color: #141413">
            <span style="display: flex; gap: 8px; align-items: center; width: 100%"><span style="{{ $c['pill'] }}">{{ $c['kind'] }}</span><span style="font-size: 12px; color: #66625B">{{ $c['id'] }}</span><span style="margin-left: auto; font-size: 12px; font-weight: 700; {{ $c['dueSt'] }}">{{ $c['due'] }}</span></span>
            <strong style="font-size: 14px">{{ $c['title'] }}</strong>
            <span style="font-size: 12px; color: #66625B">{{ $c['sub'] }}</span>
          </a>
        @empty
          <div style="padding: 32px 18px; font-size: 14px; color: #66625B; text-align: center">판정할 건이 없어요.</div>
        @endforelse
      </div>

      <div style="flex: 3 1 560px; min-width: 0; display: flex; flex-direction: column; gap: 14px">
        @if ($d)
          <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 18px; display: flex; flex-direction: column; gap: 12px">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap"><h2 style="margin: 0; font-size: 17px; font-weight: 700">{{ $d['title'] }}</h2>
              <span style="display: flex; gap: 6px; align-items: center"><span style="{{ \App\Support\AdminUi::pill('amber') }}">{{ $d['hold'] }}</span><a href="{{ $d['rsvHref'] }}" style="font-size: 13px; color: #55524C; text-decoration: underline">예약 상세</a></span></div>
            <div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px">
              @foreach ($d['facts'] as [$k, $v])
                <div style="padding: 10px 12px; border-radius: 10px; background: #F7F5F1; display: flex; flex-direction: column; gap: 3px"><span style="font-size: 12px; color: #66625B">{{ $k }}</span><strong style="font-size: 13px">{{ $v }}</strong></div>
              @endforeach
            </div>
            <div style="padding: 12px 14px; border-radius: 12px; border: 1px solid #E4E0D8; display: flex; flex-direction: column; gap: 6px">
              <span style="font-size: 13px; font-weight: 700; color: #3A3731">고객 이의</span>
              <span style="font-size: 14px; line-height: 1.6">{{ $d['claim'] }}</span>
              @if ($d['attachments'])
                <div style="display: flex; gap: 8px; flex-wrap: wrap">
                  @foreach ($d['attachments'] as $url)
                    <a href="{{ $url }}" target="_blank" rel="noopener"><img src="{{ $url }}" alt="증빙 사진" style="width: 88px; height: 88px; object-fit: cover; border-radius: 10px; border: 1px solid #E4E0D8"></a>
                  @endforeach
                </div>
              @endif
            </div>
            <div style="padding: 12px 14px; border-radius: 12px; border: 1px solid #E4E0D8; display: flex; flex-direction: column; gap: 6px">
              <span style="font-size: 13px; font-weight: 700; color: #3A3731">{{ $d['chatLabel'] }}</span>
              @forelse ($d['chat'] as $m)
                <div style="display: flex; gap: 10px; font-size: 13px"><span style="width: 48px; color: #66625B; flex-shrink: 0">{{ $m['t'] }}</span><span style="width: 40px; font-weight: 700; flex-shrink: 0">{{ $m['who'] }}</span><span style="overflow-wrap: anywhere">{{ $m['msg'] }}</span></div>
              @empty
                <span style="font-size: 13px; color: #66625B">시술 전후 채팅이 없어요.</span>
              @endforelse
            </div>
          </div>

          <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 18px; display: flex; flex-direction: column; gap: 12px">
            <h2 style="margin: 0; font-size: 17px; font-weight: 700">판정</h2>
            @if (!$d['pending'])
              <span style="font-size: 14px; line-height: 1.6">{{ $d['decision'] }}</span>
            @elseif (!$canDecide)
              <span style="font-size: 13px; color: #66625B">판정 권한이 없어요.</span>
            @else
              <form method="POST" action="{{ $d['decideAction'] }}" style="display: flex; flex-direction: column; gap: 12px">
                @csrf
                <div style="display: flex; flex-direction: column; gap: 8px">
                  @foreach ($d['verdicts'] as $v)
                    <label style="display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border-radius: 10px; border: 1px solid #E4E0D8; cursor: pointer">
                      <input type="radio" name="verdict" value="{{ $v['code'] }}" required @checked(old('verdict') === $v['code']) style="margin-top: 3px">
                      <span style="display: flex; flex-direction: column; gap: 3px"><strong style="font-size: 14px">{{ $v['label'] }}</strong><span style="font-size: 13px; line-height: 1.6; color: #3A3731">{{ $v['effect'] }}</span></span>
                    </label>
                  @endforeach
                </div>
                @if (collect($d['verdicts'])->contains('code', 'accept_adjust'))
                  <label style="display: flex; align-items: center; gap: 8px; font-size: 13px; color: #3A3731">인정 시간(분, 시간 조정 판정일 때)
                    <input type="number" name="minutes" min="1" max="1440" value="{{ old('minutes') }}" style="width: 110px; height: 36px; border-radius: 8px; border: 1px solid #D9D4CB; padding: 0 10px"></label>
                @endif
                <textarea id="case-memo" name="memo" rows="3" required maxlength="2000" placeholder="판정 근거(감사 로그 · 운영 조치에 남아요)" style="border-radius: 10px; border: 1px solid #D9D4CB; padding: 12px; font-size: 14px; line-height: 1.5; resize: vertical; color: #141413; box-sizing: border-box; width: 100%">{{ old('memo') }}</textarea>
                <div style="display: flex; gap: 6px; flex-wrap: wrap">
                  @foreach (['채팅 기록 확인', '증빙 사진 확인', '작가 응답 없음', '고객 연락 없음', '양쪽 통화 확인'] as $q)
                    <button type="button" onclick="var t=document.getElementById('case-memo');t.value=(t.value+' {{ $q }}.').trim()" style="height: 32px; padding: 0 12px; border-radius: 16px; border: 1px solid #D9D4CB; background: #FFFFFF; font-size: 13px">{{ $q }}</button>
                  @endforeach
                </div>
                <div style="display: flex; gap: 8px; flex-wrap: wrap">
                  <button type="submit" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; border: 0; background: #141413; color: #FFFFFF">판정 저장 · 양쪽 알림</button>
                  <button type="submit" form="case-extend" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">7영업일 기한 연장</button>
                </div>
              </form>
              <form id="case-extend" method="POST" action="{{ $d['extendAction'] }}" style="display: none">@csrf</form>
            @endif
          </div>
        @else
          <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 32px 18px; font-size: 14px; color: #66625B; text-align: center">왼쪽에서 건을 고르면 판정할 수 있어요.</div>
        @endif
      </div>
    </section>
    @include('admin.partials.terms')
  </div>
@endsection
