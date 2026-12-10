@extends('admin.layouts.app')
@section('title', '결제 예약 ' . $r['id'])
@section('content')

  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <a href="{{ route('admin.payments', ['section' => '결제 예약']) }}" class="btn-a" style="font-size: 13px; color: #66625B">← 결제 예약 목록</a>
        <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px; display: flex; align-items: center; gap: 10px; flex-wrap: wrap">{{ $r['id'] }} <span style="{{ $r['pill'] }}">{{ $r['state'] }}</span></h1>
        <p style="margin: 0; font-size: 14px; color: #66625B">{{ $r['subject'] }} · {{ $r['payType'] }}</p>
      </div>
    </header>

    <section style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 20px; display: grid; grid-template-columns: repeat(auto-fit, minmax(min(220px, 100%), 1fr)); gap: 16px">
      @foreach ([
        ['고객', $r['customer'], $r['customerHref']], ['작가', $r['artist'], $r['artistHref']], ['시술 일시', $r['when'], null], ['상담', $r['room'], null],
        ['총액', $r['total'], null], ['예약금', $r['deposit'], null], ['잔금', $r['balance'], null], ['수수료율', $r['fee'], null],
        ['예약 확정', $r['confirmed'], null], ['예약 확인서 발송', $r['receipt'], null],
      ] as [$label, $value, $href])
        <div style="display: flex; flex-direction: column; gap: 4px; min-width: 0">
          <span style="font-size: 12px; color: #66625B">{{ $label }}</span>
          @if ($href)
            <a href="{{ $href }}" style="font-size: 15px; font-weight: 700; color: #141413; text-decoration: underline; text-underline-offset: 3px">{{ $value }}</a>
          @else
            <span style="font-size: 15px; font-weight: 700; font-variant-numeric: tabular-nums">{{ $value }}</span>
          @endif
        </div>
      @endforeach
    </section>

    <section style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; overflow: hidden">
      <h2 style="margin: 0; padding: 16px 20px; font-size: 17px; font-weight: 700; border-bottom: 1px solid #E4E0D8">결제</h2>
      <div style="overflow-x: auto">
        <table style="width: 100%; min-width: 900px; border-collapse: collapse">
          <thead><tr>@foreach (['결제 ID', '구분', '수단', '금액', '상태', '결제 시각', '고지 동의', '사유'] as $h)<th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">{{ $h }}</th>@endforeach</tr></thead>
          <tbody>
            @forelse ($payments as $p)
              <tr>
                <td style="padding: 14px 16px; font-size: 13px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; color: #66625B">{{ $p['order'] }}</td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">{{ $p['kind'] }}</td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">{{ $p['method'] }}</td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; font-variant-numeric: tabular-nums">{{ $p['amount'] }}</td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap"><span style="{{ $p['pill'] }}">{{ $p['state'] }}</span></td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; font-variant-numeric: tabular-nums">{{ $p['paid'] }}</td>
                <td style="padding: 14px 16px; font-size: 13px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; color: #66625B">{{ $p['consent'] }}</td>
                <td style="padding: 14px 16px; font-size: 13px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; color: #66625B">{{ $p['reason'] }}</td>
              </tr>
            @empty
              <tr><td colspan="8" style="padding: 28px 16px; font-size: 14px; color: #66625B; text-align: center">결제가 없어요.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </section>

    <section style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; overflow: hidden">
      <h2 style="margin: 0; padding: 16px 20px; font-size: 17px; font-weight: 700; border-bottom: 1px solid #E4E0D8">상태 이력</h2>
      <div style="overflow-x: auto">
        <table style="width: 100%; min-width: 640px; border-collapse: collapse">
          <thead><tr>@foreach (['시각', '변경', '원인', '처리자'] as $h)<th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">{{ $h }}</th>@endforeach</tr></thead>
          <tbody>
            @foreach ($events as $e)
              <tr>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; font-variant-numeric: tabular-nums; color: #66625B">{{ $e['at'] }}</td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; font-weight: 700">{{ $e['change'] }}</td>
                <td style="padding: 14px 16px; font-size: 13px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; color: #66625B">{{ $e['cause'] }}</td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">{{ $e['actor'] }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </section>

    <section style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; padding: 20px; display: flex; flex-direction: column; gap: 10px">
      <h2 style="margin: 0; font-size: 17px; font-weight: 700">확정 때 저장된 규칙 · 약관</h2>
      <p style="margin: 0; font-size: 13px; color: #66625B">이 예약은 규칙값이 바뀌어도 아래 값으로 처리돼요.</p>
      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(240px, 100%), 1fr)); gap: 8px 16px">
        @foreach ($rules as $rule)
          <div style="display: flex; justify-content: space-between; gap: 8px; padding: 8px 0; border-bottom: 1px solid #F0EDE7; font-size: 13px"><span style="color: #66625B">{{ $rule['label'] }}</span><span style="font-weight: 700; white-space: nowrap">{{ $rule['value'] }}</span></div>
        @endforeach
      </div>
      <p style="margin: 6px 0 0; font-size: 13px; color: #66625B">약관 버전: {{ $policies ? implode(' · ', $policies) : '-' }}</p>
    </section>
  </div>
@endsection
