// STARTTOO 운영 콘솔 · 새로고침 없이 처리하기(모든 관리자 화면, 레이아웃의 data-async-root)
// - 영역 안의 폼 제출(POST · GET)과 같은 화면 안 링크(탭 · 칩 · 페이지 번호 등)를 fetch 로 보내고, 응답에서 같은 영역만 바꿔 끼운다.
// - 서버는 그대로(처리 → 리다이렉트 → 화면). 결과 · 오류 토스트도 응답에서 옮겨 온다.
// - 바꿔 끼운 뒤 화면 스크립트를 다시 실행하고 AdminConsole.init(새 영역)으로 확인 창 · 일괄 선택 등을 다시 붙인다.
// - 스크롤 위치를 지키고 주소는 history 로 맞춘다(뒤로 가기도 같은 방식).
// - 다른 화면으로 끝나면(처리 후 다른 메뉴로 이동 등) 그 주소로 이동해 사이드바까지 새로 그린다.
// - 로그인 만료처럼 영역이 없는 응답, fetch 실패, 사이드바 메뉴 · 다른 화면 링크 · 새 창 · 내려받기는 평소처럼.
// - 영역(또는 폼 · 링크)에 data-async="off" 를 달면 그 안은 평소처럼 동작한다.
(() => {
  const ROOT = '[data-async-root]';
  let busy = false;

  const root = () => document.querySelector(ROOT);
  const off = (el) => !!el.closest('[data-async="off"]');

  const showFlash = (doc) => {
    document.querySelectorAll('[data-flash]').forEach((f) => f.remove());
    const flash = doc.querySelector('[data-flash]');
    if (!flash) return;
    document.body.appendChild(document.importNode(flash, true));
    const added = document.querySelector('[data-flash]');
    setTimeout(() => added && added.remove(), 3500);
  };

  // 파서로 만든 <script> 는 실행되지 않으므로 새 요소로 바꿔 다시 실행한다(currentScript 도 그대로 쓸 수 있다)
  const runScripts = (scope) => {
    scope.querySelectorAll('script').forEach((old) => {
      const s = document.createElement('script');
      [...old.attributes].forEach((a) => s.setAttribute(a.name, a.value));
      if (!old.src) s.textContent = old.textContent;
      old.replaceWith(s);
    });
  };

  const swap = async (url, init, mode) => {
    if (busy) return;
    const current = root();
    if (!current) { location.href = url; return; }
    // 실패했을 때 갈 곳: POST 주소로 GET 이동하면 405 화면이 나오니 POST 는 지금 화면을 다시 연다
    const post = ((init && init.method) || 'GET').toUpperCase() === 'POST';
    const fallback = post ? location.href : url;
    busy = true;
    const content = current.firstElementChild || current;
    content.style.transition = 'opacity .12s';
    content.style.opacity = '0.55';
    current.setAttribute('aria-busy', 'true');
    try {
      const res = await fetch(url, {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' },
        ...init,
      });
      const finalUrl = res.url || url;
      const type = res.headers.get('content-type') || '';
      // 다른 화면으로 끝났거나 HTML 이 아니면(내려받기 등) 그 주소로 평소처럼 이동
      // 리다이렉트 없이 POST 주소에서 끝난 응답(세션 만료 419 · 오류 화면 등)은 지금 화면을 다시 연다
      const endedOnPost = post && !res.redirected;
      if (new URL(finalUrl, location.href).pathname !== location.pathname || !type.includes('text/html')) {
        location.href = endedOnPost ? fallback : finalUrl;
        return;
      }
      const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
      const next = doc.querySelector(ROOT);
      if (!next) { location.href = endedOnPost ? fallback : finalUrl; return; }
      const y = window.scrollY;
      const fresh = document.importNode(next, true);
      current.replaceWith(fresh);
      runScripts(fresh);
      if (window.AdminConsole) window.AdminConsole.init(fresh);
      showFlash(doc);
      if (doc.title) document.title = doc.title;
      if (mode === 'push') history.pushState({ async: true }, '', finalUrl);
      else if (mode === 'replace') history.replaceState({ async: true }, '', finalUrl);
      window.scrollTo(0, y);
    } catch (_) {
      location.href = fallback;
    } finally {
      busy = false;
      const r = root();
      if (r) {
        r.removeAttribute('aria-busy');
        const c = r.firstElementChild || r;
        c.style.opacity = '';
      }
    }
  };

  // 폼: POST 는 본문 그대로(파일 포함), GET 은 주소에 붙여서
  document.addEventListener('submit', (e) => {
    const form = e.target.closest(ROOT + ' form');
    if (!form || form.target || off(form) || e.defaultPrevented) return;
    const method = (form.getAttribute('method') || 'GET').toUpperCase();
    const action = new URL(form.getAttribute('action') || location.href, location.href);
    if (action.origin !== location.origin) return;
    e.preventDefault();
    if (busy) return;
    const data = new FormData(form, e.submitter || undefined);
    if (method === 'GET') {
      action.search = new URLSearchParams(data).toString();
      swap(action.toString(), {}, 'push');
    } else {
      swap(action.toString(), { method: 'POST', body: data }, 'replace');
    }
  });

  // 같은 화면 안 링크(탭 · 칩 · 페이지 번호 · 항목 고르기). 다른 화면 · 새 창 · 내려받기는 평소대로
  document.addEventListener('click', (e) => {
    const a = e.target.closest(ROOT + ' a[href]');
    if (!a || off(a) || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    if (a.target || a.hasAttribute('download')) return;
    const u = new URL(a.href, location.href);
    if (u.origin !== location.origin || u.pathname !== location.pathname) return;
    if (u.hash && u.search === location.search) return; // 같은 화면 안 이동(#)
    e.preventDefault();
    swap(u.toString(), {}, 'push');
  });

  // 뒤로 · 앞으로
  window.addEventListener('popstate', () => { if (root()) swap(location.href, {}, null); });
})();
