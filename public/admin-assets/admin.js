// STARTTOO 운영 콘솔 · 최소 동작 스크립트 (프레임워크 없음)
// AdminConsole.init(영역): 처음 열 때 문서 전체, 새로고침 없이 내용을 바꿔 끼운 뒤(admin-async.js)엔 새 영역에 다시 붙인다.
// 같은 요소에 두 번 붙지 않게 요소마다 표시(data-js-*)를 남긴다.
(() => {
  const once = (el, key) => {
    if (el.dataset[key]) return false;
    el.dataset[key] = '1';
    return true;
  };

  const init = (scope) => {
    const root = scope || document;

    // 콘텐츠 일괄 선택 바
    root.querySelectorAll('[data-bulk-form]').forEach((form) => {
      if (!once(form, 'jsBulk')) return;
      const bar = form.querySelector('[data-bulk-bar]');
      const count = form.querySelector('[data-bulk-count]');
      const update = () => {
        if (!bar) return;
        const n = form.querySelectorAll('[data-bulk-check]:checked').length;
        bar.hidden = n === 0;
        count.textContent = n + '개 선택됨';
      };
      form.addEventListener('change', update);
      update();
    });

    // 되돌리기 어려운 작업 확인
    root.querySelectorAll('[data-confirm]').forEach((btn) => {
      if (!once(btn, 'jsConfirm')) return;
      btn.addEventListener('click', (e) => {
        if (!window.confirm(btn.dataset.confirm)) e.preventDefault();
      });
    });

    // 같은 처리를 두 번 보내지 않게: 제출하면 그 폼의 버튼을 잠근다
    root.querySelectorAll('form[method="POST"], form[method="post"]').forEach((f) => {
      if (!once(f, 'jsLock')) return;
      f.addEventListener('submit', () => {
        setTimeout(() => {
          f.querySelectorAll('button[type="submit"]').forEach((b) => { b.disabled = true; });
          // 폼 밖에서 form="아이디" 로 연결한 버튼도
          if (f.id) document.querySelectorAll('button[form="' + f.id + '"]').forEach((b) => { b.disabled = true; });
        }, 0);
      });
    });

    // 작성 중 내용 지키기: 칩(받는 사람 · 유형)을 눌러 페이지가 다시 열려도 입력값을 되살린다.
    // data-draft="이름" 이 붙은 칸만, 이 탭(sessionStorage)에만 저장하고, 그 폼을 보내면 지운다.
    const draftKey = (el) => 'admin-draft:' + location.pathname + ':' + el.dataset.draft;
    root.querySelectorAll('[data-draft]').forEach((el) => {
      if (!once(el, 'jsDraft')) return;
      try {
        const saved = sessionStorage.getItem(draftKey(el));
        // 글 칸은 비어 있을 때만(서버가 되돌려 준 입력이 우선), 선택 칸은 저장한 값이 목록에 있으면
        if (saved !== null && el.tagName === 'SELECT') {
          if ([...el.options].some((o) => o.value === saved)) el.value = saved;
        } else if (saved !== null && el.value.trim() === '') el.value = saved;
      } catch (_) { /* 저장소를 못 쓰면 그냥 넘어간다 */ }
      const save = () => { try { sessionStorage.setItem(draftKey(el), el.value); } catch (_) {} };
      el.addEventListener('input', save);
      el.addEventListener('change', save);
      const owner = el.form || (el.getAttribute('form') && document.getElementById(el.getAttribute('form')));
      if (owner) owner.addEventListener('submit', () => { try { sessionStorage.removeItem(draftKey(el)); } catch (_) {} });
    });

    // 푸시 미리보기: 제목 · 내용을 입력하는 대로 잠금 화면 카드에 보여 준다
    root.querySelectorAll('[data-preview]').forEach((input) => {
      if (!once(input, 'jsPreview')) return;
      const key = input.dataset.preview;
      const out = document.querySelector('[data-preview-out="' + key + '"]');
      if (!out) return;
      // 앞에 붙는 글자(광고성: 「(광고) 」 · 「STARTTOO 」, 정보성: 없음)는 화면이 data-prefix 로 알려 준다
      const prefix = out.dataset.prefix || '';
      const fallback = key === 'title' ? '제목' : '내용';
      const update = () => { out.textContent = prefix + (input.value.trim() || fallback); };
      input.addEventListener('input', update);
      input.addEventListener('change', update);
      update();
    });

    // 처리 결과 토스트 자동 숨김
    document.querySelectorAll('[data-flash]').forEach((flash) => {
      if (!once(flash, 'jsFlash')) return;
      setTimeout(() => flash.remove(), 3500);
    });
  };

  window.AdminConsole = { init };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => init(document));
  else init(document);
})();
