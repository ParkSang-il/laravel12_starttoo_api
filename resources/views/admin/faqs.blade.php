@extends('admin.layouts.app')
@section('title', '공지 · 배너 · FAQ')
@section('content')

  <div style="flex: 999 1 560px; min-width: 0; padding: 28px clamp(16px, 3vw, 40px) 48px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
      <div style="display: flex; flex-direction: column; gap: 6px">
        <h1 style="margin: 0; font-size: 26px; font-weight: 900; letter-spacing: -0.5px">공지 · 배너 · FAQ</h1>
        <p style="margin: 0; font-size: 14px; color: #66625B">앱 MY 「자주 묻는 질문」에 보이는 질문을 관리해요. 게시 중인 질문만 앱에 보여요.</p>
      </div>
      @if ($canManage)
        <div style="display: flex; flex-wrap: wrap; gap: 8px"><a href="{{ $newHref }}" class="btn-a" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: 0; background: #141413; color: #FFFFFF">질문 등록</a></div>
      @endif
    </header>
    <section style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start">
      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 3 1 560px; min-width: 0; overflow: hidden">
        <div role="tablist" style="padding: 14px 16px; display: flex; flex-wrap: wrap; gap: 6px; border-bottom: 1px solid #E4E0D8">
          <a href="{{ $noticesHref }}" class="btn-a" role="tab" aria-selected="false" style="{{ \App\Support\AdminUi::tab(false) }}">공지사항</a>
          <span class="btn-a" role="tab" aria-selected="true" style="{{ \App\Support\AdminUi::tab(true) }}">FAQ</span>
        </div>
        <div style="overflow-x: auto">
          <table style="width: 100%; min-width: 680px; border-collapse: collapse">
            <thead><tr><th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">분류</th><th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">질문</th><th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">순서</th><th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">상태</th><th style="text-align: left; padding: 12px 16px; font-size: 12px; color: #66625B; border-bottom: 1px solid #E4E0D8; white-space: nowrap">게시</th></tr></thead>
            <tbody>
              @forelse ($rows as $f)
              <tr style="{{ $f['rowStyle'] }}">
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">{{ $f['category'] }}</td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7"><a href="{{ $f['href'] }}" class="btn-a" style="padding: 0; border: 0; background: none; font-size: 14px; font-weight: 700; color: #141413; text-align: left">{{ $f['question'] }}</a></td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap; color: #66625B">{{ $f['sort'] }}</td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap"><span style="{{ $f['pill'] }}">{{ $f['state'] }}</span></td>
                <td style="padding: 14px 16px; font-size: 14px; border-bottom: 1px solid #F0EDE7; white-space: nowrap">
                  @if ($canManage)
                    <form method="POST" action="{{ $f['action'] }}" style="display: contents">@csrf<button type="submit" role="switch" aria-checked="{{ $f['on'] ? 'true' : 'false' }}" aria-label="{{ $f['aria'] }}" style="{{ $f['track'] }}"><span style="{{ $knob }}"></span></button></form>
                  @else
                    <span role="switch" aria-checked="{{ $f['on'] ? 'true' : 'false' }}" aria-disabled="true" aria-label="{{ $f['aria'] }}" style="{{ $f['track'] }}"><span style="{{ $knob }}"></span></span>
                  @endif
                </td>
              </tr>
              @empty
              <tr><td colspan="5" style="padding: 32px 16px; font-size: 14px; color: #66625B; text-align: center">아직 등록한 질문이 없어요.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </div>
      <div style="background: #FFFFFF; border: 1px solid #E4E0D8; border-radius: 16px; flex: 2 1 360px; min-width: 0; padding: 20px; display: flex; flex-direction: column; gap: 14px">
        <div style="display: flex; justify-content: space-between; align-items: center"><h2 style="margin: 0; font-size: 17px; font-weight: 700">{{ $isNew ? '질문 등록' : '편집' }}</h2><span style="{{ $sel['pill'] }}">{{ $sel['state'] }}</span></div>
        <label style="display: flex; flex-direction: column; gap: 6px"><span style="font-size: 13px; font-weight: 700; color: #3A3731">분류 <span style="font-weight: 400; color: #66625B">· 1:1 문의 분류와 같아요</span></span>
          <select name="category" form="f-save" @disabled(! $canManage) style="height: 44px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 12px; font-size: 14px; color: #141413; background: #FFFFFF; box-sizing: border-box; width: 100%">
            @foreach ($categories as $value => $label)<option value="{{ $value }}" @selected(old('category', $sel['category']) === $value)>{{ $label }}</option>@endforeach
          </select>
        </label>
        <label style="display: flex; flex-direction: column; gap: 6px"><span style="font-size: 13px; font-weight: 700; color: #3A3731">질문</span><input name="question" form="f-save" required maxlength="{{ $questionMax }}" value="{{ old('question', $sel['question']) }}" @disabled(! $canManage) style="height: 44px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 12px; font-size: 14px; color: #141413; background: #FFFFFF; box-sizing: border-box; width: 100%"></label>
        <label style="display: flex; flex-direction: column; gap: 6px"><span style="font-size: 13px; font-weight: 700; color: #3A3731">답 <span style="font-weight: 400; color: #66625B">· 줄바꿈이 앱에 그대로 보여요</span></span><textarea name="answer" form="f-save" required maxlength="{{ $answerMax }}" rows="8" @disabled(! $canManage) style="border-radius: 10px; border: 1px solid #D9D4CB; padding: 12px; font-size: 14px; line-height: 1.5; resize: vertical; color: #141413; box-sizing: border-box; width: 100%">{{ old('answer', $sel['answer']) }}</textarea></label>
        <label style="display: flex; flex-direction: column; gap: 6px"><span style="font-size: 13px; font-weight: 700; color: #3A3731">순서 <span style="font-weight: 400; color: #66625B">· 같은 분류 안에서 작을수록 위</span></span><input type="number" name="sort" form="f-save" min="0" max="9999" value="{{ old('sort', $sel['sort']) }}" @disabled(! $canManage) style="height: 44px; border-radius: 10px; border: 1px solid #D9D4CB; padding: 0 12px; font-size: 14px; color: #141413; background: #FFFFFF; box-sizing: border-box; width: 100%"></label>
        <label style="display: flex; align-items: center; gap: 8px; font-size: 14px; font-weight: 700"><input type="hidden" name="active" value="0" form="f-save"><input type="checkbox" name="active" value="1" form="f-save" @checked(old('active', $sel['active'])) @disabled(! $canManage) style="width: 18px; height: 18px; margin: 0; accent-color: #141413">게시(끄면 앱에서 숨겨요)</label>
        @if ($canManage)
          <div style="display: flex; gap: 8px">
            <button type="submit" form="f-save" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: 0; background: #141413; color: #FFFFFF; flex: 1">{{ $saveLabel }}</button>
            @if ($sel['deleteAction'])
              <form method="POST" action="{{ $sel['deleteAction'] }}" style="display: contents" onsubmit="return confirm('이 질문을 지울까요? 되돌릴 수 없어요. 잠시 내리려면 「게시」를 끄세요.')">@csrf<button type="submit" style="height: 40px; padding: 0 16px; border-radius: 10px; font-size: 14px; font-weight: 700; border: 1px solid #F1C9BF; background: #FFFFFF; color: #B3261E">삭제</button></form>
            @endif
          </div>
        @endif
      </div>
    </section>
    @include('admin.partials.terms')
  </div>
    <form id="f-save" method="POST" action="{{ $saveAction }}" hidden>@csrf</form>
@endsection
