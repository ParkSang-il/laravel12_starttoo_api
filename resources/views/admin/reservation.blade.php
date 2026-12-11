@extends('admin.layouts.app')
@section('title', $title)
@section('content')

  {{-- 디자인 AdminRsvDetail. 「채팅 열람(사유 필요)」 · 「예외 조치」 버튼은 그 기능(Phase 2 · 4)과 함께 붙인다 --}}
  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <a href="{{ route('admin.payments') }}" class="btn-a" style="font-size: 13px; color: #66625B">← 예약 · 결제</a>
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
              <thead><tr>@foreach (['유형', 'gross', '수수료', 'PG', 'net', '지급 기한', '상태'] as $h)<th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">{{ $h }}</th>@endforeach</tr></thead>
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
          <span style="font-size: 13px; color: #66625B">메시지 내용은 복사하지 않고 감지 기록만 남겨요. 같은 방 3회면 운영 큐에 자동 등록.</span>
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
  </div>
@endsection
