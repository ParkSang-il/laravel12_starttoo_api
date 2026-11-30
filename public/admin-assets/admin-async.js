// STARTTOO 운영 콘솔 · 새로고침 없이 처리하기(특집 관리 등, data-async-root 가 있는 화면)
// - 영역 안의 폼 제출(POST · GET)과 같은 화면 링크를 fetch 로 보내고, 응답 화면에서 같은 영역만 바꿔 끼운다.
// - 서버는 그대로(처리 → 리다이렉트 → 화면). 결과 토스트 · 오류 토스트도 응답에서 옮겨 온다.
// - 스크롤 위치를 지키고 주소는 history 로 맞춘다(뒤로 가기도 같은 방식).
// - 로그인 만료처럼 영역이 없는 응답이면 그 주소로 이동한다. fetch 가 실패하면 평소처럼 이동한다.
(() => {
  const ROOT = '[data-async-root]';
  let busy = false;

  const root = () => document.querySelector(ROOT);
  // 처음 화면의 확인 버튼은 admin.js 가 묶어 둔다. 바꿔 끼운 화면의 버튼만 여기서 확인한다.
  const markBound = () => document.querySelectorAll(ROOT + ' [data-confirm]').forEach((b) => { b.dataset.confirmBound = '1'; });

  const showFlash = (doc) => {
    document.querySelectorAll('[data-flash]').forEach((f) => f.remove());
    const flash = doc.querySelector('[data-flash]');
    if (!flash) return;
    document.body.appendChild(document.importNode(flash, true));
    const added = document.querySelector('[data-flash]');
    setTimeout(() => added && added.remove(), 3500);
  };

  const swap = async (url, init, mode) => {
    if (busy) return;
    const current = root();
    if (!current) { location.href = url; return; }
    busy = true;
    current.style.transition = 'opacity .12s';
    current.style.opacity = '0.55';
    current.setAttribute('aria-busy', 'true');
    try {
      const res = await fetch(url, {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' },
        ...init,
      });
      const html = await res.text();
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const next = doc.querySelector(ROOT);
      if (!next) { location.href = res.url || url; return; }
      const y = window.scrollY;
      current.replaceWith(document.importNode(next, true));
      showFlash(doc);
      if (doc.title) document.title = doc.title;
      const finalUrl = res.url || url;
      if (mode === 'push') history.pushState({ async: true }, '', finalUrl);
      else if (mode === 'replace') history.replaceState({ async: true }, '', finalUrl);
      window.scrollTo(0, y);
    } catch (_) {
      location.href = url;
    } finally {
      busy = false;
      const r = root();
      if (r) { r.style.opacity = ''; r.removeAttribute('aria-busy'); }
    }
  };

  // 바꿔 끼운 화면의 확인 창(처음 화면 것은 admin.js 가 처리)
  document.addEventListener('click', (e) => {
    const btn = e.target.closest(ROOT + ' [data-confirm]');
    if (!btn || btn.dataset.confirmBound) return;
    if (!window.confirm(btn.dataset.confirm)) { e.preventDefault(); e.stopPropagation(); }
  }, true);

  // 폼: POST 는 본문 그대로(파일 포함), GET 은 주소에 붙여서
  document.addEventListener('submit', (e) => {
    const form = e.target.closest(ROOT + ' form');
    if (!form || form.target || e.defaultPrevented) return;
    e.preventDefault();
    if (busy) return;
    const method = (form.getAttribute('method') || 'GET').toUpperCase();
    const data = new FormData(form, e.submitter || undefined);
    const action = form.getAttribute('action') || location.href;
    if (method === 'GET') {
      const u = new URL(action, location.href);
      u.search = new URLSearchParams(data).toString();
      swap(u.toString(), {}, 'push');
    } else {
      swap(action, { method: 'POST', body: data }, 'replace');
    }
  });

  // 같은 화면 안 링크(탭 · 블록 고르기 · 특집 열기): 다른 화면 · 새 창 · 내려받기는 평소대로
  document.addEventListener('click', (e) => {
    const a = e.target.closest(ROOT + ' a[href]');
    if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    if (a.target || a.hasAttribute('download')) return;
    const u = new URL(a.href, location.href);
    if (u.origin !== location.origin || u.pathname !== location.pathname) return;
    e.preventDefault();
    swap(u.toString(), {}, 'push');
  });

  // 뒤로 · 앞으로
  window.addEventListener('popstate', () => { if (root()) swap(location.href, {}, null); });

  document.addEventListener('DOMContentLoaded', markBound);
})();
