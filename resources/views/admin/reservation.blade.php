@extends('admin.layouts.app')
@section('title', $title)
@section('content')

  {{-- 디자인 AdminRsvDetail. 「채팅 열람(사유 필요)」 · 「예외 조치」 버튼은 그 기능(Phase 2 · 4)과 함께 붙인다 --}}
  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <a href="{{ route('admin.payments') }}" class="btn-a" style="font-size: 13px; color: #66625B">← 결제 예약</a>
        <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">{{ $title }}</h1>
        <p style="margin: 0; font-size: 14px; color: #66625B">{{ $sub }}</p>
      </div>
    </header>

    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      <div style="flex: 3 1 640px; min-width: 0; display: flex; flex-direction: column; gap: 14px">
        <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 18px; display: flex; flex-direction: column; gap: 14px">
          <div style="display: flex; align-items: center; justify-content: space-between"><h2 style="margin: 0; font-size: 17px; font-weight: 700">상태 타임라인</h2><span style="{{ $stPill }}">{{ $state }}</span></div>
          @foreach ($timeline as $t)
            <div style="display: grid; grid-template-columns: 120px 1fr 140px; gap: 12px; font-size: 13px; padding-bottom: 10px; border-bottom: 1px solid #F0EDE7"><span style="color: #66625B">{{ $t['at'] }}</span><span><strong>{{ $t['move'] }}</strong> <span style="color: #66625B">· {{ $t['why'] }}</span></span><span style="text-align: right; color: #66625B">{{ $t['who'] }}</span></div>
          @endforeach
        </div>

        <div style="display: flex; flex-wrap: wrap; gap: 14px">
          <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 1 1 300px; padding: 18px; display: flex; flex-direction: column; gap: 10px">
            <h2 style="margin: 0; font-size: 17px; font-weight: 700">견적 스냅샷</h2>
            @foreach ($snap as [$k, $v])
              <div style="display: flex; justify-content: space-between; gap: 12px; font-size: 13px"><span style="color: #66625B">{{ $k }}</span><strong style="text-align: right">{{ $v }}</strong></div>
            @endforeach
          </div>
          <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 1 1 300px; padding: 18px; display: flex; flex-direction: column; gap: 10px">
            <h2 style="margin: 0; font-size: 17px; font-weight: 700">타이머</h2>
            @forelse ($timers as [$k, $v, $st])
              <div style="display: flex; justify-content: space-between; gap: 12px; font-size: 13px"><span style="color: #66625B">{{ $k }}</span><strong style="text-align: right; {{ $st }}">{{ $v }}</strong></div>
            @empty
              <span style="font-size: 13px; color: #66625B">걸린 기한이 없어요.</span>
            @endforelse
          </div>
        </div>

        {{-- 기한 변경(기획 F13 M-ADJ-01). 모든 변경은 사유 필수 · 감사 로그에 바뀌기 전 · 뒤가 남는다. 기존 콘솔 카드 · 입력 모양을 그대로 쓴다 --}}
        @if ($adjust)
          @php($in = 'height: 40px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 12px; font-size: 14px; color: #141413; background: #FFFFFF; box-sizing: border-box; width: 100%')
          @php($lb = 'flex: 1 1 200px; display: flex; flex-direction: column; gap: 6px')
          @php($cap = 'font-size: 12px; font-weight: 700; color: #3A3731')
          @php($btn = 'height: 40px; padding: 0 16px; border-radius: 10px; border: none; background: #141413; color: #FFFFFF; font-size: 13px; font-weight: 700')
          <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 18px; display: flex; flex-direction: column; gap: 16px">
            <div style="display: flex; align-items: baseline; justify-content: space-between; gap: 8px">
              <h2 style="margin: 0; font-size: 17px; font-weight: 700">기한 변경</h2>
              <span style="font-size: 12px; color: #66625B">사유 필수 · 감사 로그에 남아요</span>
            </div>
            @error('adjust')<div style="font-size: 13px; color: #A3301A">{{ $message }}</div>@enderror

            @unless ($adjust['terminal'])
              <form method="POST" action="{{ route('admin.payments.adjust.schedule', $rid) }}" style="display: flex; flex-direction: column; gap: 10px">@csrf
                <strong style="font-size: 14px">예약 시각 옮기기</strong>
                <span style="font-size: 12px; color: #66625B">일정 변경 마감 · 노쇼 열림은 시작 시각에서 계산되고, 잔금 기한과 걸려 있는 예약 타이머도 같은 만큼 옮겨요. 종료를 비우면 소요 시간을 그대로 둬요.</span>
                <div style="display: flex; flex-wrap: wrap; gap: 10px">
                  <label style="{{ $lb }}"><span style="{{ $cap }}">시작</span><input type="datetime-local" name="starts_at" value="{{ old('starts_at', $adjust['starts_at']) }}" required style="{{ $in }}"></label>
                  <label style="{{ $lb }}"><span style="{{ $cap }}">종료</span><input type="datetime-local" name="ends_at" value="{{ old('ends_at') }}" style="{{ $in }}"></label>
                  <label style="flex: 2 1 260px; display: flex; flex-direction: column; gap: 6px"><span style="{{ $cap }}">사유</span><input type="text" name="reason" required maxlength="300" placeholder="예: 기기 확인 · 잔금 단계 테스트" style="{{ $in }}"></label>
                </div>
                <div><button type="submit" style="{{ $btn }}">시각 옮기기</button></div>
              </form>
            @endunless

            <form method="POST" action="{{ route('admin.payments.adjust.run', $rid) }}" style="display: flex; flex-direction: column; gap: 10px; padding-top: 14px; border-top: 1px solid #F0EDE7">@csrf
              <strong style="font-size: 14px">예약 작업 지금 실행</strong>
              <span style="font-size: 12px; color: #66625B">처리기가 상태를 다시 확인해요. 조건이 맞지 않으면(이의 대기 중 · 이미 끝남 등) 아무것도 바뀌지 않아요.</span>
              @foreach ($adjust['jobs'] as $j)
                <label style="display: flex; align-items: center; gap: 8px; font-size: 13px"><input type="radio" name="job" value="{{ $j['key'] }}" required> <strong>{{ $j['label'] }}</strong> <span style="color: #66625B">· {{ $j['due'] }}</span></label>
              @endforeach
              <div style="display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end">
                <label style="flex: 2 1 260px; display: flex; flex-direction: column; gap: 6px"><span style="{{ $cap }}">사유</span><input type="text" name="reason" required maxlength="300" style="{{ $in }}"></label>
                <button type="submit" style="{{ $btn }}">지금 실행</button>
              </div>
            </form>

            @if ($adjust['project'])
              <form method="POST" action="{{ route('admin.payments.adjust.project', $rid) }}" style="display: flex; flex-direction: column; gap: 10px; padding-top: 14px; border-top: 1px solid #F0EDE7">@csrf
                <strong style="font-size: 14px">박스페이 날짜 · {{ \App\Support\AdminUi::ref('P', $adjust['project']['id']) }}@if (\App\Support\AdminUi::showTech($admin)) <span style="font-weight: 400; color: #66625B">({{ $adjust['project']['status'] }})</span>@endif</strong>
                <span style="font-size: 12px; color: #66625B">마지막 시술일을 바꾸면 미예약 알림 · 해지 타이머를 그 날 기준으로 다시 걸어요. 해지는 「미예약 알림 시각 + 유예 일수」가 지나야 실행돼요.</span>
                <div style="display: flex; flex-wrap: wrap; gap: 10px">
                  <label style="{{ $lb }}"><span style="{{ $cap }}">마지막 시술일</span><input type="datetime-local" name="last_session_at" value="{{ $adjust['project']['last_session_at'] }}" style="{{ $in }}"></label>
                  <label style="{{ $lb }}"><span style="{{ $cap }}">미예약 알림 시각</span><input type="datetime-local" name="idle_notified_at" value="{{ $adjust['project']['idle_notified_at'] }}" style="{{ $in }}"></label>
                  <label style="flex: 2 1 260px; display: flex; flex-direction: column; gap: 6px"><span style="{{ $cap }}">사유</span><input type="text" name="reason" required maxlength="300" style="{{ $in }}"></label>
                </div>
                <label style="display: flex; align-items: center; gap: 8px; font-size: 13px"><input type="checkbox" name="clear_notified" value="1"> 미예약 알림 시각 지우기(알림 전 상태로)</label>
                <div><button type="submit" style="{{ $btn }}">날짜 바꾸기</button></div>
              </form>
            @endif
          </div>
        @endif

        <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; overflow: hidden">
          <div style="padding: 16px 18px"><h2 style="margin: 0; font-size: 17px; font-weight: 700">결제 · 환불</h2></div>
          <div style="overflow-x: auto">
            <table style="width: 100%; min-width: 700px; border-collapse: collapse">
              <thead><tr>@foreach (['시각', '구분', '수단', '금액', '결제 키', '상태'] as $h)<th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">{{ $h }}</th>@endforeach</tr></thead>
              <tbody>
                @forelse ($pays as $p)
                  <tr>
                    <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">{{ $p['at'] }}</td>
                    <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; font-weight: 700">{{ $p['kind'] }}</td>
                    <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">{{ $p['method'] }}</td>
                    <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; font-weight: 700">{{ $p['amt'] }}</td>
                    <td style="padding: 14px 16px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; font-family: monospace; font-size: 12px; color: #66625B">{{ $p['key'] }}</td>
                    <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap"><span style="{{ $p['pill'] }}">{{ $p['state'] }}</span>
                      @if (!empty($p['retry']))
                        <form method="POST" action="{{ $p['retry'] }}" style="display: inline">@csrf<button type="submit" style="margin-left: 6px; height: 28px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9D4CB; background: #FFFFFF; font-size: 12px">재시도</button></form>
                      @endif
                      {{-- 원결제 한도를 넘는 지연배상금: 고객 계좌로 송금한 뒤 기록 --}}
                      @if (!empty($p['transfer']))
                        <form method="POST" action="{{ $p['transfer'] }}" style="display: inline-flex; gap: 6px; margin-left: 6px">@csrf
                          <input name="memo" required maxlength="300" placeholder="은행 · 거래번호" style="height: 28px; padding: 0 8px; border-radius: 8px; border: 1px solid #D9D4CB; font-size: 12px; width: 140px">
                          <button type="submit" style="height: 28px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9D4CB; background: #FFFFFF; font-size: 12px">송금 완료</button>
                        </form>
                      @endif
                    </td>
                  </tr>
                @empty
                  <tr><td colspan="6" style="padding: 28px 16px; font-size: 14px; color: #66625B; text-align: center">결제 기록이 없어요.</td></tr>
                @endforelse
              </tbody>
            </table>
          </div>
        </div>

        <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; overflow: hidden">
          <div style="padding: 16px 18px"><h2 style="margin: 0; font-size: 17px; font-weight: 700">정산 줄</h2></div>
          <div style="overflow-x: auto">
            <table style="width: 100%; min-width: 700px; border-collapse: collapse">
              <thead><tr>@foreach (['유형', '금액', '수수료', 'PG 수수료', '지급액', '지급 기한', '상태'] as $h)<th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">{{ $h }}</th>@endforeach</tr></thead>
              <tbody>
                @forelse ($lines as $e)
                  <tr>
                    <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; font-weight: 700">{{ $e['kind'] }}</td>
                    <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">{{ $e['gross'] }}</td>
                    <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">{{ $e['fee'] }}</td>
                    <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">{{ $e['pg'] }}</td>
                    <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; font-weight: 700">{{ $e['net'] }}</td>
                    <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">{{ $e['due'] }}</td>
                    <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap"><span style="{{ $e['pill'] }}">{{ $e['state'] }}</span></td>
                  </tr>
                @empty
                  <tr><td colspan="7" style="padding: 28px 16px; font-size: 14px; color: #66625B; text-align: center">정산 줄은 시술 완료 뒤에 생겨요.</td></tr>
                @endforelse
              </tbody>
            </table>
          </div>
        </div>

        <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 18px; display: flex; flex-direction: column; gap: 8px">
          <h2 style="margin: 0; font-size: 17px; font-weight: 700">채팅 감지</h2>
          <span style="font-size: 13px; color: #66625B">메시지 내용은 복사하지 않고 감지 기록만 남겨요. 같은 방에서 3회면 채팅 감지에 올라가요.</span>
          @forelse ($detections as $d)
            <div style="display: flex; gap: 10px; font-size: 13px; flex-wrap: wrap"><span style="color: #66625B; width: 120px">{{ \App\Support\AdminUi::date($d['at'], 'm.d H:i') }}</span><span style="{{ \App\Support\AdminUi::pill('amber') }}">{{ implode(' · ', $d['kinds']) }}</span><span>{{ $d['who'] }}</span></div>
          @empty
            <span style="font-size: 13px; color: #66625B">감지된 기록이 없어요.</span>
          @endforelse
        </div>
      </div>

      <aside style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 1 1 300px; min-width: 0; padding: 18px; display: flex; flex-direction: column; gap: 12px; align-self: stretch">
        <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px"><h2 style="margin: 0; font-size: 17px; font-weight: 700">관련 약관</h2><span style="{{ \App\Support\AdminUi::pill('amber') }}">{{ $verLabel }}</span></div>
        @forelse ($clauses as $c)
          <div style="padding: 12px; border-radius: 12px; background: #F7F5F1; display: flex; flex-direction: column; gap: 6px"><span style="font-size: 12px; font-weight: 700; color: #A3301A">{{ $c['key'] }}</span><strong style="font-size: 14px">{{ $c['title'] }}</strong><span style="font-size: 13px; line-height: 1.6; color: #3A3731">{{ $c['body'] }}</span></div>
        @empty
          <span style="font-size: 13px; line-height: 1.6; color: #66625B">약관 버전과 조항 연결이 등록되면 이 예약에 적용된 조항이 여기에 나와요.</span>
        @endforelse
      </aside>
    </section>
    @include('admin.partials.terms')
  </div>
@endsection
