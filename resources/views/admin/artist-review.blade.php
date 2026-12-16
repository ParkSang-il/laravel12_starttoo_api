@extends('admin.layouts.app')
@section('title', '작가 심사')
@section('content')

  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">작가 심사</h1>
        <p style="margin: 0; font-size: 14px; color: #66625B">포트폴리오 심사와 시술 자격증(면허) 검증을 나눠서 처리하고, 기능별 권한을 부여해요.</p>
      </div>
      <div style="display: flex; flex-wrap: wrap; gap: 8px"><span style="height: 40px; padding: 0 14px; border-radius: 10px; background: #ECEAE5; color: #55524C; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center">사업자 인증 미사용 · 열람 이력 감사 기록</span></div>
    </header>
    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 1 1 320px; min-width: 0; overflow: hidden">
        <div style="padding: 14px 16px; display: flex; flex-wrap: wrap; gap: 6px; border-bottom: 1px solid #E4E0D8">
          @foreach ($tabs as $t)
            <a href="{{ $t['href'] }}" class="btn-a" style="{{ $t['style'] }}">{{ $t['label'] }}</a>
          @endforeach
        </div>
        @forelse ($apps as $a)
          <a href="{{ $a['href'] }}" class="btn-a" style="{{ $a['rowStyle'] }}">
            @if ($a['avatar'])
              <img src="{{ $a['avatar'] }}" alt="" style="width: 40px; height: 40px; border-radius: 50%; object-fit: cover; flex-shrink: 0">
            @else
              <span style="width: 40px; height: 40px; border-radius: 50%; background: #D9D4CB; flex-shrink: 0"></span>
            @endif
            <span style="flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 3px; text-align: left">
              <span style="font-size: 14px; font-weight: 700; color: #141413">{{ $a['name'] }}</span>
              <span style="font-size: 12px; color: #66625B">{{ $a['region'] }} · 신청 {{ $a['date'] }}</span>
            </span>
            <span style="{{ $a['pill'] }}">{{ $a['status'] }}</span>
          </a>
        @empty
          <p style="margin: 0; padding: 32px 16px; font-size: 14px; color: #66625B; text-align: center">이 탭에 신청서가 없어요.</p>
        @endforelse
      </div>

      @if ($sel)
      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 2 1 560px; min-width: 0; padding: 24px; display: flex; flex-direction: column; gap: 20px">
        <div style="display: flex; flex-wrap: wrap; gap: 16px; align-items: center">
          @if ($sel['avatar'])
            <img src="{{ $sel['avatar'] }}" alt="" style="width: 60px; height: 60px; border-radius: 50%; object-fit: cover">
          @else
            <span style="width: 60px; height: 60px; border-radius: 50%; background: #D9D4CB"></span>
          @endif
          <div style="flex: 1; display: flex; flex-direction: column; gap: 4px">
            <h2 style="margin: 0; font-size: 22px; font-weight: 900">{{ $sel['name'] }}</h2>
            <span style="font-size: 14px; color: #66625B">실명 {{ $sel['real'] }}@if ($sel['devIdentity']) <span style="font-size: 12px; font-weight: 700; color: #8A5A00; background: #FFF1D6; border-radius: 6px; padding: 2px 6px">테스트 인증(실명 확인 전)</span>@endif · {{ $sel['region'] }} · <a href="{{ $sel['memberHref'] }}" style="color: #141413; text-decoration: underline; text-underline-offset: 3px">{{ $sel['uid'] }}</a>@if ($sel['shopHref']) · <a href="{{ $sel['shopHref'] }}" target="_blank" rel="noopener" style="color: #1F4F99; font-weight: 700">상점 공개 페이지</a>@endif</span>
          </div>
          <span style="{{ $sel['pill'] }}">{{ $sel['code'] }}</span>
        </div>

        <section style="display: flex; flex-direction: column; gap: 12px; padding: 18px; border-radius: 12px; border: 1px solid #E4E0D8">
          <div style="display: flex; justify-content: space-between; align-items: center"><h3 style="margin: 0; font-size: 15px; font-weight: 700">① 포트폴리오 심사</h3><span style="font-size: 12px; color: #66625B">상점 · 작품 공개 권한</span></div>
          <div style="display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 6px">
            @foreach ($sel['photos'] as $p)
              <a href="{{ $p }}" target="_blank" rel="noopener noreferrer" style="aspect-ratio: 1; border-radius: 8px; overflow: hidden; background: #D9D4CB; display: block"><img src="{{ $p }}" alt="포트폴리오 {{ $loop->iteration }}" loading="lazy" style="width: 100%; height: 100%; object-fit: cover; display: block"></a>
            @endforeach
          </div>
          <span style="font-size: 13px; color: #55524C">작품 {{ $sel['works'] }}점 · 링크 {{ $sel['link'] }} · 소개 “{{ $sel['bio'] }}”</span>
        </section>

        <section style="display: flex; flex-direction: column; gap: 12px; padding: 18px; border-radius: 12px; border: 1px solid #E4E0D8">
          <div style="display: flex; justify-content: space-between; align-items: center"><h3 style="margin: 0; font-size: 15px; font-weight: 700">② 시술 자격증(면허) 검증</h3><span style="{{ $sel['licPill'] }}">{{ $sel['licCode'] }}</span></div>
          @if (! $sel['licensed'])
            <p style="margin: 0; font-size: 14px; line-height: 1.6; color: #55524C">법정 면허 발급 · 검증 경로가 아직 없어 제출을 받지 않아요. 이 상태에서는 ‘확인 완료’ 배지와 시술 상담 · 예약 권한을 줄 수 없어요.</p>
          @else
            <dl style="margin: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(min(170px, 100%), 1fr)); gap: 14px">
              <div style="display: flex; flex-direction: column; gap: 4px"><dt style="font-size: 12px; color: #66625B">면허 번호</dt><dd style="margin: 0; font-size: 14px; font-weight: 700; font-variant-numeric: tabular-nums">{{ $sel['licNumber'] }}</dd></div>
            </dl>
            @if ($sel['licUrl'])
              <a href="{{ $sel['licUrl'] }}" target="_blank" rel="noopener noreferrer" style="display: block; max-width: 360px; border-radius: 10px; overflow: hidden; border: 1px solid #E4E0D8"><img src="{{ $sel['licUrl'] }}" alt="자격증 이미지" style="width: 100%; display: block"></a>
              <span style="font-size: 12px; color: #66625B">5분 동안만 열리는 주소예요 · 열람 기록이 감사 로그에 남았어요</span>
            @elseif ($sel['licHref'])
              <a href="{{ $sel['licHref'] }}" class="btn-a" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413; align-self: flex-start">자격증 이미지 열람 · 기록됨</a>
            @endif
          @endif
        </section>

        <section style="display: flex; flex-direction: column; gap: 10px">
          <h3 style="margin: 0; font-size: 15px; font-weight: 700">부여할 권한</h3>
          <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(160px, 100%), 1fr)); gap: 8px">
            @foreach ($sel['caps'] as $c)
              {{-- 결제를 끈 동안 「결제」 권한은 회색(note = 결제 켜면 사용) --}}
              <div style="padding: 12px 14px; border-radius: 10px; background: #F7F5F1; display: flex; align-items: center; gap: 10px{{ ($c['off'] ?? false) ? '; ' . \App\Support\AdminUi::PAYMENTS_OFF_STYLE : '' }}">
                <span style="flex: 1; display: flex; flex-direction: column; gap: 2px"><span style="font-size: 13px; font-weight: 700">{{ $c['label'] }}</span><span style="font-size: 11px; color: #66625B">{{ $c['note'] }}</span></span>
                <span role="switch" aria-checked="{{ $c['on'] ? 'true' : 'false' }}" aria-disabled="true" aria-label="{{ $c['label'] }}" style="{{ $c['track'] }}"><span style="width: 18px; height: 18px; border-radius: 50%; background: #FFFFFF; display: block"></span></span>
              </div>
            @endforeach
          </div>
        </section>

        @if ($sel['open'] && $canDecide)
          <form method="POST" action="{{ $sel['decideAction'] }}" style="display: contents">
          @csrf
          @if ($sel['devIdentity'])
            <div role="alert" style="padding: 12px 14px; border-radius: 10px; background: #FFF1D6; color: #8A5A00; font-size: 13px; line-height: 1.6">
              <strong>테스트 인증(실명 확인 전) 회원이에요.</strong> 실명인증 업체 연동 전 임시 인증이라 신청자가 입력한 실명 · 생년월일을 그대로 기록한 것이라 실제로 확인되지 않았어요.
            </div>
          @endif
          <label style="display: flex; flex-direction: column; gap: 8px; font-size: 14px; font-weight: 700">결정 사유 <span style="font-weight: 400; font-size: 12px; color: #66625B">필수 · 반려 · 보완 사유는 신청자에게 요약해 전달돼요</span>
            <textarea name="reason" required maxlength="1000" rows="2" placeholder="예: 포트폴리오 2점의 본인 작업 여부 확인 필요" style="border-radius: 10px; border: 1px solid #D9D4CB; padding: 12px; font-size: 14px; font-weight: 400; line-height: 1.5; resize: vertical; color: #141413">{{ old('reason') }}</textarea>
          </label>
          <div style="display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end">
            <button type="submit" name="decision" value="REJECTED" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; border: 1px solid #D9D4CB; background: #FFFFFF; color: #A3301A">반려</button>
            <button type="submit" name="decision" value="NEEDS_REVISION" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">보완 요청</button>
            <button type="submit" name="decision" value="APPROVED" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; border: 0; background: #141413; color: #FFFFFF">포트폴리오 작가 승인</button>
          </div>
          </form>
        @elseif ($sel['note'])
          <div style="padding: 14px; border-radius: 10px; background: #F7F5F1; display: flex; flex-direction: column; gap: 6px">
            <span style="font-size: 12px; color: #66625B">{{ $sel['revoked'] ? '철회 사유' : '결정 사유' }}</span>
            <p style="margin: 0; font-size: 14px; line-height: 1.6; white-space: pre-line">{{ $sel['note'] }}</p>
          </div>
        @endif

        {{-- 작가 자격 철회 = 소명 요청 → 7일 → 철회(작가 약관 제23조 제2항, 예외 없음).
             소명 중: 「소명 대기 · D-n」 · 사유 · 1:1 문의 링크 · 「철회 확정」 / 「철회 취소」. 이 기간에는 새 견적 · 결제만 막히고 나머지는 그대로 --}}
        @if ($sel['approved'] && $sel['revokePending'] && $canDecide)
          <div style="display: flex; flex-direction: column; gap: 10px; padding: 14px; border-radius: 10px; border: 1px solid #F1C9BF; background: #FFF8F6">
            <span style="font-size: 14px; font-weight: 700; color: #A3301A">{{ $sel['revokePending']['dday'] }} <span style="font-weight: 400; font-size: 12px; color: #66625B">{{ $sel['revokePending']['requested'] }} 요청 · {{ $sel['revokePending']['operator'] }} · {{ $sel['revokePending']['due'] }}까지 소명이 없으면 자동 철회</span></span>
            <p style="margin: 0; font-size: 14px; line-height: 1.6; white-space: pre-line">{{ $sel['revokePending']['reason'] }}</p>
            <p style="margin: 0; font-size: 12px; color: #66625B">소명 기간에는 새 견적 발송과 고객 결제만 막혀요. 확정된 예약 · 작품 노출 · 상담 채팅 · 광고는 철회가 확정될 때까지 그대로예요.</p>
            <a href="{{ $sel['revokePending']['inquiriesHref'] }}" style="align-self: flex-start; font-size: 14px; font-weight: 700; color: #141413">이 작가의 1:1 문의(소명) 보기 →</a>
            <form method="POST" action="{{ $sel['revokeCancelAction'] }}" style="display: flex; flex-direction: column; gap: 8px; padding-top: 10px; border-top: 1px solid #F1C9BF">
              @csrf
              <label style="display: flex; flex-direction: column; gap: 8px; font-size: 14px; font-weight: 700">철회 취소 <span style="font-weight: 400; font-size: 12px; color: #66625B">소명을 받아들이면 사유를 적고 취소해 주세요. 견적 · 결제 제한이 풀리고 작가에게 알림이 가요</span>
                <textarea name="cancel_note" required maxlength="1000" rows="2" placeholder="예: 원작자 동의서를 확인했어요" style="border-radius: 10px; border: 1px solid #D9D4CB; padding: 12px; font-size: 14px; font-weight: 400; line-height: 1.5; resize: vertical; color: #141413">{{ old('cancel_note') }}</textarea>
              </label>
              @error('cancel_note')<span style="font-size: 12px; color: #A3301A">{{ $message }}</span>@enderror
              <div style="display: flex; justify-content: flex-end">
                <button type="submit" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; border: 1px solid #D9D4CB; background: #FFFFFF; color: #141413">철회 취소</button>
              </div>
            </form>
            <form method="POST" action="{{ $sel['revokeConfirmAction'] }}" onsubmit="return confirm({{ \Illuminate\Support\Js::from($sel['name'] . "님의 자격 철회를 지금 확정할까요?\n작품 · 도안 숨김, 시술 전 예약 · 박스페이 전액 환불, 정산 보류, 상담 종료, 광고 중지, 중고 글 숨김이 바로 처리되고 작가에게 결과 알림이 가요.") }})" style="display: flex; flex-direction: column; gap: 8px; padding-top: 10px; border-top: 1px solid #F1C9BF">
              @csrf
              <label style="display: flex; flex-direction: column; gap: 8px; font-size: 14px; font-weight: 700">철회 확정 <span style="font-weight: 400; font-size: 12px; color: #66625B">소명을 받아들이지 않으면 기한 전이라도 확정할 수 있어요. 기한까지 소명이 없으면 자동으로 확정돼요</span>
                <textarea name="confirm_note" required maxlength="1000" rows="2" placeholder="예: 제출한 자료로는 도용이 아니라는 점이 확인되지 않았어요" style="border-radius: 10px; border: 1px solid #D9D4CB; padding: 12px; font-size: 14px; font-weight: 400; line-height: 1.5; resize: vertical; color: #141413">{{ old('confirm_note') }}</textarea>
              </label>
              @error('confirm_note')<span style="font-size: 12px; color: #A3301A">{{ $message }}</span>@enderror
              <div style="display: flex; justify-content: flex-end">
                <button type="submit" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; border: 0; background: #A3301A; color: #FFFFFF">철회 확정</button>
              </div>
            </form>
          </div>
        @elseif ($sel['approved'] && !$sel['open'] && $canDecide)
          <form method="POST" action="{{ $sel['revokeAction'] }}" onsubmit="return confirm({{ \Illuminate\Support\Js::from($sel['name'] . "님에게 자격 철회 소명 요청을 보낼까요?\n소명 기간 7일 동안 새 견적 발송과 고객 결제가 막혀요. 소명을 받아들이지 않으면 철회가 확정되고, 작품 · 도안이 숨겨지고, 시술 전 예약 · 박스페이는 전액 환불, 정산은 보류돼요.") }})" style="display: flex; flex-direction: column; gap: 10px; padding: 14px; border-radius: 10px; border: 1px solid #F1C9BF; background: #FFF8F6">
            @csrf
            <label style="display: flex; flex-direction: column; gap: 8px; font-size: 14px; font-weight: 700">작가 자격 철회 <span style="font-weight: 400; font-size: 12px; color: #66625B">먼저 소명 요청을 보내요(작가는 7일 안에 1:1 문의로 소명, 그동안 새 견적 · 결제는 막힘). 철회가 확정되면 작품 · 도안 숨김 · 시술 전 예약 · 박스페이 전액 환불 · 정산 보류 · 상담 종료 · 광고 중지 · 중고 글 숨김. 사유는 회원에게 보여요 · 다시 신청할 수 있어요</span>
              <textarea name="revoke_reason" required maxlength="1000" rows="2" placeholder="예: 타인 작품 도용이 확인되어 자격을 철회합니다" style="border-radius: 10px; border: 1px solid #D9D4CB; padding: 12px; font-size: 14px; font-weight: 400; line-height: 1.5; resize: vertical; color: #141413">{{ old('revoke_reason') }}</textarea>
            </label>
            @error('revoke_reason')<span style="font-size: 12px; color: #A3301A">{{ $message }}</span>@enderror
            <div style="display: flex; justify-content: flex-end">
              <button type="submit" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; border: 0; background: #A3301A; color: #FFFFFF">소명 요청 보내기</button>
            </div>
          </form>
        @endif
      </div>
      @endif
    </section>
    @include('admin.partials.terms')
  </div>
@endsection
