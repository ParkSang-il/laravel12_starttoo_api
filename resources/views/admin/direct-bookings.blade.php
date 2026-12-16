@extends('admin.layouts.app')
@section('title', '예약')
@section('content')
@php
  $th = 'text-align: left; padding: 12px 14px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap';
  $td = 'padding: 13px 14px; font-size: 13px; border-bottom: 1px solid #F0EDE7; white-space: nowrap';
@endphp
  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 22px">
    @include('admin.partials.flash')
    <header style="display: flex; flex-direction: column; gap: 6px">
      <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">예약</h1>
      <p style="margin: 0; font-size: 14px; color: #66625B">결제를 끈 동안 고객과 작가가 직접 거래한 예약이에요. 예약금은 작가가 직접 받고 돌려줘요. 노쇼 판정 · 시술 완료 확인 · 예약 제한 · 작가 취소 누적을 여기서 처리해요. 결제를 끈 동안 회사는 예약금(금전) 판정을 하지 않아요.</p>
    </header>

    <section style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px">
      @foreach ([['노쇼 판정(소명 들어옴)', $counts['noshow']], ['시술 완료 확인(작가 이의 · 7일 무응답)', $counts['done_claim']]] as [$label, $n])
        <a href="{{ \App\Support\AdminUi::url(['tab' => '오늘 처리할 일', 'sel' => null]) }}" style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 16px; display: flex; flex-direction: column; gap: 6px; color: #141413"><span style="font-size: 12px; color: #66625B">{{ $label }}</span><strong style="font-size: 24px; font-weight: 900">{{ $n }}건</strong></a>
      @endforeach
      {{-- 결제를 끈 동안 예약금 미반환 판정은 쓰지 않는다: 숨기지 않고 회색 + 안내로 둔다(2026-12-16) --}}
      @if ($depositOn)
        <a href="{{ \App\Support\AdminUi::url(['tab' => '오늘 처리할 일', 'sel' => null]) }}" style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 16px; display: flex; flex-direction: column; gap: 6px; color: #141413"><span style="font-size: 12px; color: #66625B">예약금 미반환 신고</span><strong style="font-size: 24px; font-weight: 900">{{ $counts['deposit'] }}건</strong></a>
      @else
        <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 16px; display: flex; flex-direction: column; gap: 6px; color: #141413; {{ \App\Support\AdminUi::PAYMENTS_OFF_STYLE }}"><span style="font-size: 12px; color: #66625B">예약금 미반환 신고</span><strong style="font-size: 24px; font-weight: 900">—</strong><span style="font-size: 12px; color: #66625B">{{ \App\Support\AdminUi::PAYMENTS_OFF_NOTE }}</span></div>
      @endif
    </section>

    @if ($restrictQueue || $plannedRestrictions || $activeRestrictions)
      <section style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 16px; display: flex; flex-direction: column; gap: 10px">
        <div style="display: flex; flex-direction: column; gap: 4px">
          <span style="font-size: 15px; font-weight: 800">예약 제한 후보(노쇼) · {{ count($restrictQueue) }}명</span>
          <span style="font-size: 12px; color: #66625B">서비스 이용약관 제40조 제2항. 자동 적용은 없어요. 최근 1년 인정 노쇼(자동 인정 포함) 2회면 30일, 3회 이상이면 90일 후보예요. 처리하면 바로 걸리지 않고 「적용 예정」이 돼요: 고객에게 사유 · 기간 · 소명 기한 · 소명 방법(고객센터 1:1 문의)이 가고, 소명 기한 뒤 아래에서 확정 · 철회해요.</span>
        </div>
        @foreach ($restrictQueue as $r)
          <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 10px 12px; border-radius: 10px; border: 1px solid #E4E0D8; font-size: 13px">
            <a href="{{ $r['href'] }}" style="font-weight: 700; color: #141413">{{ $r['customer'] }}</a>
            <span>노쇼 {{ $r['count'] }}회 · 마지막 인정 {{ $r['lastAt'] }}</span>
            <span style="{{ \App\Support\AdminUi::pill($r['days'] === 90 ? 'red' : 'amber') }}">{{ $r['days'] }}일 후보</span>
            @if ($r['planned_days']) <span style="{{ \App\Support\AdminUi::pill('gray') }}">{{ $r['planned_days'] }}일 적용 예정 있음 · 처리하면 「새 제재로 바뀜」</span> @endif
            @if ($canDecide)
              <form method="POST" action="{{ $r['action'] }}" style="display: flex; gap: 6px; margin-left: auto; flex-wrap: wrap" onsubmit="return confirm('선택한 처리를 할까요?')">@csrf
                <select name="days" style="height: 32px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px">
                  <option value="{{ $r['days'] }}">{{ $r['days'] }}일 제한 적용 예정</option>
                  @if ($r['days'] === 90)<option value="30">30일 제한 적용 예정</option>@endif
                  <option value="0">적용 안 함</option>
                </select>
                <input name="memo" required maxlength="300" placeholder="사유(감사 로그)" style="width: 160px; height: 32px; padding: 0 8px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px">
                <button type="submit" style="height: 32px; padding: 0 10px; border-radius: 8px; border: 0; background: #141413; color: #FFFFFF; font-size: 12px; font-weight: 700">처리</button>
              </form>
            @endif
          </div>
        @endforeach
        @if ($plannedRestrictions)
          <span style="font-size: 13px; font-weight: 700; margin-top: 6px">적용 예정(소명 대기 · 확정 대기) · {{ count($plannedRestrictions) }}건</span>
          @foreach ($plannedRestrictions as $r)
            <div style="display: flex; flex-direction: column; gap: 6px; padding: 10px 12px; border-radius: 10px; border: 1px solid #E4E0D8; font-size: 13px">
              <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px">
                <a href="{{ $r['href'] }}" style="font-weight: 700; color: #141413">{{ $r['customer'] }}</a>
                <span>{{ $r['what'] }}</span>
                <span style="{{ \App\Support\AdminUi::pill($r['appeal_open'] ? 'amber' : 'red') }}">{{ $r['state'] }}</span>
                @if ($r['liftCandidate'])<span style="{{ \App\Support\AdminUi::pill('blue') }}">노쇼 취소로 기준 미만 · 철회 후보</span>@endif
              </div>
              <span style="color: #66625B">운영 사유: {{ $r['reason'] }}</span>
              @forelse ($r['appeals'] as $a)
                <span style="white-space: pre-line">소명(1:1 문의 · {{ $a['at'] }}) <a href="{{ $a['href'] }}" style="color: #1F5FA8; font-weight: 700">{{ $a['title'] }}</a>@if ($a['body'])<br>{{ $a['body'] }}@endif</span>
              @empty
                <span style="color: #66625B">받은 소명 없음(예정 알림 뒤 1:1 문의)</span>
              @endforelse
              @if ($canDecide)
                <form method="POST" action="{{ $r['action'] }}" style="display: flex; gap: 6px; flex-wrap: wrap" onsubmit="return confirm('선택한 처리를 할까요?')">@csrf
                  <select name="decision" style="height: 32px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px">
                    @unless ($r['appeal_open'])<option value="confirm">확정(지금부터 적용)</option>@endunless
                    <option value="withdraw">철회</option>
                  </select>
                  <input name="memo" required maxlength="500" placeholder="소명 검토 메모(감사 로그)" style="width: 220px; height: 32px; padding: 0 8px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px">
                  <button type="submit" style="height: 32px; padding: 0 10px; border-radius: 8px; border: 0; background: #141413; color: #FFFFFF; font-size: 12px; font-weight: 700">처리</button>
                </form>
              @endif
            </div>
          @endforeach
        @endif
        @if ($activeRestrictions)
          <span style="font-size: 13px; font-weight: 700; margin-top: 6px">적용 중 · {{ count($activeRestrictions) }}건</span>
          @foreach ($activeRestrictions as $r)
            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 10px 12px; border-radius: 10px; border: 1px solid #E4E0D8; font-size: 13px">
              <a href="{{ $r['href'] }}" style="font-weight: 700; color: #141413">{{ $r['customer'] }}</a>
              <span>{{ $r['what'] }} · {{ $r['untilLabel'] }}{{ $r['until'] ? '까지' : '' }}</span>
              @if ($r['liftCandidate'])<span style="{{ \App\Support\AdminUi::pill('blue') }}">노쇼 취소로 기준 미만 · 해제 후보</span>@endif
              @if ($canDecide)
                <form method="POST" action="{{ $r['action'] }}" style="display: flex; gap: 6px; margin-left: auto" onsubmit="return confirm('제한을 해제할까요?')">@csrf
                  <input name="memo" required maxlength="300" placeholder="해제 사유" style="width: 160px; height: 32px; padding: 0 8px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px">
                  <button type="submit" style="height: 32px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9D4CB; background: #FFFFFF; font-size: 12px; font-weight: 700">해제</button>
                </form>
              @endif
            </div>
          @endforeach
        @endif
      </section>
    @endif

    @if ($cancelQueue)
      <section style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 16px; display: flex; flex-direction: column; gap: 10px">
        <div style="display: flex; flex-direction: column; gap: 4px">
          <span style="font-size: 15px; font-weight: 800">작가 취소 누적(최근 90일) · {{ count($cancelQueue) }}명</span>
          <span style="font-size: 12px; color: #66625B">작가 이용약관 제22조. 자동 제재는 없어요. 경고는 바로 기록되고 작가에게 소명 기간 안내가 가요. 노출 제한은 「적용 예정」으로 두고 작가에게 사유 · 소명 기한을 알린 뒤, 위 「적용 예정」에서 소명을 보고 확정해야 운영 숨김이 걸려요(해제도 위에서).</span>
        </div>
        @foreach ($cancelQueue as $c)
          <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 10px 12px; border-radius: 10px; border: 1px solid #E4E0D8; font-size: 13px">
            <a href="{{ $c['href'] }}" style="font-weight: 700; color: #141413">{{ $c['artist'] }}</a>
            <span>작가 취소 {{ $c['count'] }}건</span>
            <span style="{{ \App\Support\AdminUi::pill($c['level'] === 'limit' ? 'red' : 'amber') }}">{{ $c['label'] }}</span>
            @if ($canDecide)
              <form method="POST" action="{{ $c['action'] }}" style="display: flex; gap: 6px; margin-left: auto" onsubmit="return confirm('{{ $c['label'] }} 조치를 적용할까요?')">@csrf
                <input type="hidden" name="level" value="{{ $c['level'] }}">
                <input name="memo" required maxlength="300" placeholder="확인 메모" style="width: 160px; height: 32px; padding: 0 8px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px">
                <button type="submit" style="height: 32px; padding: 0 10px; border-radius: 8px; border: 0; background: #141413; color: #FFFFFF; font-size: 12px; font-weight: 700">{{ $c['level'] === 'limit' ? '노출 제한 적용 예정' : '경고 적용' }}</button>
              </form>
            @endif
          </div>
        @endforeach
      </section>
    @endif

    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 3 1 560px; min-width: 0; overflow: hidden">
        <div role="tablist" style="padding: 14px 16px; display: flex; flex-wrap: wrap; gap: 6px; border-bottom: 1px solid #E4E0D8">
          @foreach ($tabs as $t)<a href="{{ $t['href'] }}" class="btn-a" role="tab" style="{{ $t['style'] }}">{{ $t['label'] }}</a>@endforeach
          {{-- 회원 상세 「예약」에서 왔을 때: 결제 예약 화면과 같은 회원 필터 표시 · 해제 --}}
          @if ($member)
            <a href="{{ route('admin.direct-bookings', request()->except('member', 'page', 'sel')) }}" class="btn-a" style="margin-left: auto; height: 36px; padding: 0 14px; border-radius: 10px; background: #141413; color: #FFFFFF; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center">{{ \App\Support\AdminUi::ref('U', $member) }} 예약만 · 해제</a>
          @endif
        </div>
        <div style="overflow-x: auto">
          <table style="width: 100%; min-width: 760px; border-collapse: collapse">
            <thead><tr>@foreach (['예약', '시술 일시', '작업', '고객', '작가', '총액', '예약금', '상태'] as $c)<th style="{{ $th }}">{{ $c }}</th>@endforeach</tr></thead>
            <tbody>
              @forelse ($rows as $r)
                <tr style="{{ $r['rowStyle'] }}">
                  <td style="{{ $td }}; font-family: ui-monospace, Menlo, monospace"><a href="{{ $r['href'] }}" class="btn-a" style="padding: 0; border: 0; background: none; font-size: 13px; font-weight: 700; color: #141413">{{ $r['id'] }}</a></td>
                  <td style="{{ $td }}">{{ $r['when'] }}</td>
                  <td style="{{ $td }}">{{ $r['subject'] }}</td>
                  <td style="{{ $td }}">{{ $r['customer'] }}</td>
                  <td style="{{ $td }}">{{ $r['artist'] }}</td>
                  <td style="{{ $td }}">{{ $r['total'] }}</td>
                  <td style="{{ $td }}">{{ $r['deposit'] }}</td>
                  <td style="{{ $td }}"><span style="{{ $r['pill'] }}">{{ $r['state'] }}</span></td>
                </tr>
              @empty
                <tr><td colspan="8" style="padding: 32px 16px; font-size: 14px; color: #66625B; text-align: center">해당하는 예약이 없어요.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        <div style="padding: 12px 16px">@include('admin.partials.pages', ['pages' => $pages])</div>
      </div>

      @if ($sel)
      <aside style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 2 1 360px; min-width: 0; padding: 22px; display: flex; flex-direction: column; gap: 16px">
        <div style="display: flex; justify-content: space-between; align-items: center"><h2 style="margin: 0; font-size: 17px; font-weight: 700">예약 상세 · {{ $sel['id'] }}</h2><span style="{{ $sel['pill'] }}">{{ $sel['state'] }}</span></div>
        <dl style="margin: 0; display: grid; grid-template-columns: auto 1fr; gap: 8px 16px; font-size: 13px">
          <dt style="color: #66625B">작업</dt><dd style="margin: 0; font-weight: 700">{{ $sel['subject'] }}</dd>
          <dt style="color: #66625B">시술 일시</dt><dd style="margin: 0">{{ $sel['when'] }}</dd>
          <dt style="color: #66625B">고객</dt><dd style="margin: 0"><a href="{{ $sel['customerHref'] }}" style="color: #141413; text-decoration: underline">{{ $sel['customer'] }}</a> · 노쇼 {{ $sel['customerNoShows'] }}@if ($sel['restrictedUntil']) · <span style="color: #A3301A; font-weight: 700">{{ $sel['restrictedUntil'] }}</span>@endif</dd>
          <dt style="color: #66625B">작가</dt><dd style="margin: 0"><a href="{{ $sel['artistHref'] }}" style="color: #141413; text-decoration: underline">{{ $sel['artist'] }}</a> · 작가 취소 {{ $sel['artistCancels'] }}</dd>
          <dt style="color: #66625B">총액 · 예약금</dt><dd style="margin: 0">{{ $sel['total'] }} · {{ $sel['deposit'] }}</dd>
          <dt style="color: #66625B">예약금 받는 방법</dt><dd style="margin: 0">{{ $sel['method'] }}</dd>
          <dt style="color: #66625B">취소 · 환불 기준</dt><dd style="margin: 0; white-space: pre-line">{{ $sel['cancelTerms'] }}</dd>
          @if ($sel['cancel'])<dt style="color: #66625B">취소</dt><dd style="margin: 0">{{ $sel['cancel'] }}</dd>@endif
        </dl>
        @if ($sel['chatHref'])<a href="{{ $sel['chatHref'] }}" style="font-size: 13px; font-weight: 700; color: #141413; text-decoration: underline">상담 채팅 보기(열람 사유 필요)</a>@endif

        <div style="display: flex; flex-direction: column; gap: 10px">
          <span style="font-size: 14px; font-weight: 700">노쇼 판정 · 시술 완료 확인 기록</span>
          @forelse ($sel['cases'] as $c)
            <div style="padding: 12px; border-radius: 12px; border: 1px solid #E4E0D8; display: flex; flex-direction: column; gap: 6px; font-size: 13px">
              <div style="display: flex; justify-content: space-between; gap: 8px"><strong>{{ $c['kind_label'] }}</strong><span style="{{ \App\Support\AdminUi::pill(in_array($c['status'], ['accepted', 'unreturned']) ? 'red' : (in_array($c['status'], ['completed', 'returned', 'rejected']) ? 'gray' : 'amber')) }}">{{ $c['status_label'] }}</span></div>
              <span style="color: #66625B">{{ $c['at'] }} 접수@if ($c['due']) · 기한 {{ $c['due'] }}@endif</span>
              @if ($c['note'])<span style="white-space: pre-line">내용: {{ $c['note'] }}</span>@endif
              @if ($c['evidence_urls'])
                <span style="display: flex; gap: 6px; flex-wrap: wrap">증빙:
                  @foreach ($c['evidence_urls'] as $i => $u)<a href="{{ $u }}" target="_blank" rel="noopener" style="color: #1F5FA8; font-weight: 700">사진 {{ $i + 1 }}</a>@endforeach
                </span>
              @endif
              @if ($c['reply_note'])<span style="white-space: pre-line">작가 이의 사유: {{ $c['reply_note'] }}</span>@endif
              @if ($c['appeal_note'])<span style="white-space: pre-line">고객 소명: {{ $c['appeal_note'] }}</span>@endif
              @if (!empty($c['appeal_evidence_urls']))
                <span style="display: flex; gap: 6px; flex-wrap: wrap">소명 증빙:
                  @foreach ($c['appeal_evidence_urls'] as $i => $u)<a href="{{ $u }}" target="_blank" rel="noopener" style="color: #1F5FA8; font-weight: 700">사진 {{ $i + 1 }}</a>@endforeach
                </span>
              @endif
              @if ($c['decision_memo'])<span style="color: #66625B">처리 메모: {{ $c['decision_memo'] }}</span>@endif
              @if ($canDecide && $c['verdicts'])
                <form method="POST" action="{{ $c['action'] }}" style="display: flex; flex-direction: column; gap: 6px">@csrf
                  <div style="display: flex; flex-wrap: wrap; gap: 6px">
                    @foreach ($c['verdicts'] as $key => $label)<label style="height: 32px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px"><input type="radio" name="verdict" value="{{ $key }}" required>{{ $label }}</label>@endforeach
                  </div>
                  <textarea name="memo" rows="2" required maxlength="500" placeholder="처리 메모(채팅 안내 · 감사 로그에 남아요)" style="border-radius: 8px; border: 1px solid #D9D4CB; padding: 8px; font-size: 12px; resize: none"></textarea>
                  <button type="submit" style="height: 36px; border-radius: 8px; border: 0; background: #141413; color: #FFFFFF; font-size: 13px; font-weight: 700">처리</button>
                </form>
              @endif
              {{-- 운영 도구(F13): 인정된 노쇼 취소 · 작가 응답 / 고객 소명 기한 변경 --}}
              @if ($canDecide && $c['kind'] === 'noshow' && $c['status'] === 'accepted')
                <form method="POST" action="{{ $sel['toolAction'] }}" style="display: flex; gap: 6px" onsubmit="return confirm('노쇼 인정을 취소하고 예약을 확정 상태로 되돌릴까요?')">@csrf
                  <input type="hidden" name="tool" value="noshow_undo"><input type="hidden" name="case_id" value="{{ $c['id'] }}">
                  <input name="memo" required maxlength="300" placeholder="취소 사유" style="flex: 1; height: 32px; padding: 0 8px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px">
                  <button type="submit" style="height: 32px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9D4CB; background: #FFFFFF; font-size: 12px; font-weight: 700">노쇼 취소</button>
                </form>
              @endif
              @if ($canDecide && in_array($c['status'], ['waiting', 'appeal']))
                <form method="POST" action="{{ $sel['toolAction'] }}" style="display: flex; gap: 6px; flex-wrap: wrap">@csrf
                  <input type="hidden" name="tool" value="due"><input type="hidden" name="case_id" value="{{ $c['id'] }}">
                  <input type="datetime-local" name="due" required style="height: 32px; padding: 0 8px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px">
                  <input name="memo" required maxlength="300" placeholder="변경 사유" style="flex: 1; min-width: 100px; height: 32px; padding: 0 8px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px">
                  <button type="submit" style="height: 32px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9D4CB; background: #FFFFFF; font-size: 12px; font-weight: 700">{{ $c['kind'] === 'noshow' ? '소명 기한 변경' : '응답 기한 변경' }}</button>
                </form>
              @endif
            </div>
          @empty
            <span style="font-size: 13px; color: #66625B">기록이 없어요.</span>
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
  </div>
@endsection
