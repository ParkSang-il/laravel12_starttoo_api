@extends('admin.layouts.app')
@section('title', '규칙값 · 휴일')
@section('content')

  {{-- 디자인 AdminRules. 규칙값(M-SYS-02) · 휴일(M-SYS-01). 결제를 끈 동안 결제 탭(박스페이 · 수수료 · 정산 · 적립금)은 회색 · 저장 막음 --}}
  @php($canEdit = $canRules && !$paymentsLocked)
  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">규칙값 · 휴일</h1>
        <p style="margin: 0; font-size: 14px; color: #66625B">기획안의 숫자 규칙은 모두 여기서 바꿔요. 바꾼 값은 적용 시작 시각 이후에 생기는 건에만 적용돼요.</p>
      </div>
      @if ($canRules)
        <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center">@if ($paymentsLocked)<span style="font-size: 12px; color: #66625B">{{ \App\Support\AdminUi::PAYMENTS_OFF_NOTE }}</span>@endif<button type="submit" form="rules-form" @disabled($paymentsLocked) style="{{ $paymentsLocked ? \App\Support\AdminUi::PAYMENTS_OFF_STYLE . '; ' : '' }}height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: 0; background: #141413; color: #FFFFFF">변경 저장</button></div>
      @endif
    </header>

    <form id="rules-form" method="POST" action="{{ route('admin.rules.save') }}" style="display: contents">@csrf</form>

    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 3 1 640px; min-width: 0; overflow: hidden">
        <div role="tablist" style="padding: 14px 16px; display: flex; flex-wrap: wrap; gap: 6px; border-bottom: 1px solid #E4E0D8">
          @foreach ($tabs as $t)
            <a role="tab" href="{{ $t['href'] }}" class="btn-a" @if ($t['title']) title="{{ $t['title'] }}" @endif style="{{ $t['style'] }}">{{ $t['label'] }}</a>
          @endforeach
        </div>
        @if ($paymentsLocked)
          <div style="padding: 12px 18px; border-bottom: 1px solid #F0EDE7; background: #F7F5F1; font-size: 13px; color: #55524C">{{ \App\Support\AdminUi::PAYMENTS_OFF_NOTE }} · 앱 결제를 끈 동안에는 이 탭의 값을 바꿀 수 없어요.</div>
        @endif
        @foreach ($rules as $r)
          <div style="padding: 14px 18px; border-bottom: 1px solid #F0EDE7; display: grid; grid-template-columns: 1.4fr 1fr 1fr; gap: 12px; align-items: center; {{ $paymentsLocked ? \App\Support\AdminUi::PAYMENTS_OFF_STYLE : '' }}">
            <span style="display: flex; flex-direction: column; gap: 3px">
              <strong style="font-size: 14px">{{ $r['label'] }}</strong>
              {{-- 약관 조항 키(SVC.QUOTE.VALID 등)는 내부 코드라 최고 관리자에게만 보인다 --}}
              <span style="font-size: 12px; color: #66625B">@if (\App\Support\AdminUi::showTech($admin)){{ $r['clause'] ?? '—' }}@endif @if ($r['next']) 예약됨: {{ is_bool($r['next']['value']) ? ($r['next']['value'] ? '켬' : '끔') : $r['next']['value'] }} ({{ $r['next']['from'] }}부터)@endif</span>
            </span>
            <div style="display: flex; gap: 6px; align-items: center">
              @if ($r['input'] === 'bool')
                <select form="rules-form" name="values[{{ $r['key'] }}]" aria-label="{{ $r['label'] }}" @disabled(!$canEdit) style="height: 40px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 12px; font-size: 14px; color: #141413; background: #FFFFFF; width: 100%">
                  <option value="1" @selected($r['value'])>켬</option><option value="0" @selected(!$r['value'])>끔</option>
                </select>
              @elseif ($r['input'] === 'int')
                <button type="button" aria-label="줄이기" onclick="var i=this.nextElementSibling;i.value=Math.max(0,(+i.value||0)-1)" @disabled(!$canEdit) style="width: 36px; height: 40px; border-radius: 10px; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413; font-size: 14px; font-weight: 700; flex-shrink: 0">−</button>
                <input form="rules-form" name="values[{{ $r['key'] }}]" value="{{ old('values.'.$r['key'], $r['value']) }}" inputmode="numeric" aria-label="{{ $r['label'] }}" @disabled(!$canEdit) style="height: 40px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 8px; font-size: 14px; color: #141413; background: #FFFFFF; box-sizing: border-box; flex: 1; min-width: 0; text-align: center">
                <button type="button" aria-label="늘리기" onclick="var i=this.previousElementSibling;i.value=(+i.value||0)+1" @disabled(!$canEdit) style="width: 36px; height: 40px; border-radius: 10px; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413; font-size: 14px; font-weight: 700; flex-shrink: 0">+</button>
                <span style="font-size: 12px; color: #66625B; white-space: nowrap">{{ $r['unit'] }}</span>
              @else
                <input form="rules-form" name="values[{{ $r['key'] }}]" value="{{ old('values.'.$r['key'], $r['value']) }}" aria-label="{{ $r['label'] }}" @disabled(!$canEdit) style="height: 40px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 12px; font-size: 14px; color: #141413; background: #FFFFFF; box-sizing: border-box; width: 100%">
              @endif
            </div>
            <span style="{{ $r['pill'] }}; justify-self: start">{{ $r['note'] }}</span>
          </div>
        @endforeach
        @if ($hasClause)
          <div style="padding: 14px 18px; display: flex; flex-direction: column; gap: 8px; background: #FFF8EC">
            <strong style="font-size: 14px; color: #7A4F00">약관에 적힌 값이에요 · 약관 개정이 필요해요</strong>
            <span style="font-size: 13px; color: #3A3731">「약관 값」 항목은 약관에 적힌 값이라 여기서만 바꾸면 약관과 달라져요. 약관 버전을 먼저 등록한 뒤 같은 적용 시작 시각으로 바꿔 주세요.</span>
          </div>
        @endif
      </div>

      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 2 1 340px; min-width: 0; padding: 18px; display: flex; flex-direction: column; gap: 12px">
        <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px">
          <h2 style="margin: 0; font-size: 17px; font-weight: 700">휴일 관리</h2>
          <span style="display: flex; gap: 4px">
            <a href="{{ request()->fullUrlWithQuery(['year' => $holidayYear - 1]) }}" class="btn-a" style="font-size: 12px; color: #66625B">{{ $holidayYear - 1 }}</a>
            <strong style="font-size: 12px">{{ $holidayYear }}</strong>
            <a href="{{ request()->fullUrlWithQuery(['year' => $holidayYear + 1]) }}" class="btn-a" style="font-size: 12px; color: #66625B">{{ $holidayYear + 1 }}</a>
          </span>
        </div>
        <span style="font-size: 13px; color: #66625B">모든 날이 영업일이에요. 지정한 날만 빠지고, 이미 계산된 기한은 다시 계산하지 않아요. 은행 휴일은 작가 지급 · 계좌 환불 기한에서 빠져요(주말은 자동).</span>
        @forelse ($holidays as $h)
          <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 8px 0; border-bottom: 1px solid #F0EDE7; font-size: 14px">
            <span><strong>{{ $h['day'] }}</strong> · {{ $h['name'] ?? $h['kind_label'] }} <span style="font-size: 12px; color: #66625B">({{ $h['kind_label'] }})</span></span>
            @if ($canHolidays)
              <form method="POST" action="{{ route('admin.rules.holidays.delete', $h['id']) }}" style="display: inline">@csrf<button type="submit" style="height: 30px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9D4CB; background: #FFFFFF; font-size: 12px">삭제</button></form>
            @endif
          </div>
        @empty
          <span style="font-size: 13px; color: #66625B; padding: 8px 0">{{ $holidayYear }}년에 지정한 휴일이 없어요.</span>
        @endforelse
        @if ($canHolidays)
          <form method="POST" action="{{ route('admin.rules.holidays.add') }}" style="display: flex; flex-wrap: wrap; gap: 8px">
            @csrf
            <input type="date" name="day" value="{{ old('day') }}" required aria-label="휴일 날짜" style="height: 40px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 12px; font-size: 14px; color: #141413; background: #FFFFFF; box-sizing: border-box; flex: 1 1 140px">
            <select name="kind" aria-label="휴일 종류" style="height: 40px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 10px; font-size: 14px; background: #FFFFFF">@foreach ($holidayKinds as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</select>
            <input name="name" value="{{ old('name') }}" maxlength="50" placeholder="이름(선택)" aria-label="휴일 이름" style="height: 40px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 12px; font-size: 14px; color: #141413; background: #FFFFFF; box-sizing: border-box; flex: 1 1 120px">
            <button type="submit" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; border: 0; background: #141413; color: #FFFFFF; flex-shrink: 0">휴일 추가</button>
          </form>
          <form method="POST" action="{{ route('admin.rules.holidays.today') }}" style="display: flex; gap: 6px; flex-wrap: wrap">@csrf<button type="submit" style="height: 32px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">임시 휴무 (오늘)</button></form>
        @endif

        @if ($canRules)
          <label style="display: flex; flex-direction: column; gap: 6px; padding-top: 6px; border-top: 1px solid #F0EDE7">
            <span style="font-size: 13px; font-weight: 700; color: #3A3731">적용 시작 시각 (KST)</span>
            <input form="rules-form" type="datetime-local" id="rules-from" name="effective_from" value="{{ old('effective_from', $quickFrom[1]['value']) }}" required style="height: 44px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 12px; font-size: 14px; color: #141413; background: #FFFFFF; box-sizing: border-box; width: 100%">
            <div style="display: flex; gap: 6px; flex-wrap: wrap">
              @foreach ($quickFrom as $q)
                <button type="button" onclick="document.getElementById('rules-from').value='{{ $q['value'] }}'" style="height: 32px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">{{ $q['label'] }}</button>
              @endforeach
            </div>
          </label>
          <label style="display: flex; flex-direction: column; gap: 6px">
            <span style="font-size: 13px; font-weight: 700; color: #3A3731">바꾸는 사유 (감사 로그에 남아요)</span>
            <input form="rules-form" name="reason" value="{{ old('reason') }}" required maxlength="500" style="height: 44px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 12px; font-size: 14px; color: #141413; background: #FFFFFF; box-sizing: border-box; width: 100%">
          </label>
        @endif
      </div>
    </section>
    @include('admin.partials.terms')
  </div>
@endsection
