(() => {
  const page = document.querySelector('.settings-page');
  if (!page) return;

  const feedback = document.createElement('p');
  feedback.className = 'settings-feedback';
  feedback.setAttribute('role', 'status');
  let submitting = false;
  let submissionCount = 0;
  let activityTimer;
  let waitForStartUntil = 0;

  function showFeedback(panel, text, state) {
    const title = panel.querySelector(':scope > header');
    if (title) title.after(feedback);
    else panel.prepend(feedback);
    feedback.dataset.state = state;
    feedback.textContent = text;
  }

  async function loadSettings(url, options = {}) {
    const response = await fetch(url, { mode: 'same-origin', cache: 'no-store', ...options });
    if (!response.ok) throw new Error('设置请求失败');
    const documentFromServer = new DOMParser().parseFromString(await response.text(), 'text/html');
    if (!documentFromServer.querySelector('.settings-page')) throw new Error('无效的设置页响应');
    return documentFromServer;
  }

  function replacePart(updated, selector) {
    const current = document.querySelector(selector);
    const next = updated.querySelector(selector);
    if (!current || !next) return;
    const top = current.scrollTop;
    const left = current.scrollLeft;
    current.replaceWith(next);
    next.scrollTop = top;
    next.scrollLeft = left;
  }

  function refreshActivity(updated) {
    replacePart(updated, '#settings-tasks > header');
    replacePart(updated, '#settings-logs');
  }

  function refreshTokens(updated) {
    for (const selector of ['input[name="dingtalk_csrf"]', 'input[name="deepseek_csrf"]', '#stock-bulk-form input[name="csrf"]', '#fundamentals input[name="csrf"]']) {
      const next = updated.querySelector(selector);
      if (next) page.querySelectorAll(selector).forEach((field) => { field.value = next.value; });
    }
  }

  function scheduleActivity() {
    clearTimeout(activityTimer);
    activityTimer = setTimeout(async () => {
      if (submitting) {
        scheduleActivity();
        return;
      }
      const priorSubmissions = submissionCount;
      try {
        const updated = await loadSettings(window.location.href, { headers: { 'X-Settings-Async': 'activity' } });
        if (!submitting && priorSubmissions === submissionCount) refreshActivity(updated);
        if (updated.querySelector('.settings-status[data-state="running"]') || Date.now() < waitForStartUntil) {
          scheduleActivity();
        }
      } catch {
        if (page.querySelector('.settings-status[data-state="running"]') || Date.now() < waitForStartUntil) scheduleActivity();
      }
    }, 3000);
  }

  function updateStockPool(updated, clearSelection) {
    const checked = new Set([...document.querySelectorAll(`${stockCheckboxSelector}:checked`)].map((box) => box.value));
    replacePart(updated, '#settings-stock-pool .table-wrap');
    if (!clearSelection) {
      document.querySelectorAll(stockCheckboxSelector).forEach((box) => { box.checked = checked.has(box.value); });
    }
    updateStockSelection();

    const stock = page.querySelector('#fundamentals select[name="code"]');
    const freshStock = updated.querySelector('#fundamentals select[name="code"]');
    if (stock && freshStock) {
      const selected = stock.value;
      stock.replaceChildren(...freshStock.options);
      stock.value = selected;
    }
  }

  document.addEventListener('submit', async (event) => {
    const form = event.target;
    const filtering = form.matches('.top .filters');
    if (!filtering && !page.contains(form)) return;
    event.preventDefault();
    if (submitting) return;

    const submitter = event.submitter;
    const data = new FormData(form, submitter);
    const action = data.get('action');
    const panel = submitter?.closest('.panel, #settings-save, .top') || form.closest('.panel, .top') || page;
    const fields = (action === 'save_settings' || action === 'stock_bulk' ? [...form.elements] : [submitter])
      .filter((field) => field && !field.disabled);
    const url = new URL(window.location.href);
    url.hash = '';
    if (filtering) url.search = new URLSearchParams(data).toString();

    submitting = true;
    submissionCount++;
    form.setAttribute('aria-busy', 'true');
    fields.forEach((field) => { field.disabled = true; });
    const test = action === 'test_push' || action === 'test_dingtalk' || action === 'test_deepseek';
    showFeedback(panel, test ? '正在测试…' : '正在处理…', 'busy');

    try {
      const updated = await loadSettings(url, filtering ? {} : {
        method: 'POST', headers: { 'X-Settings-Async': '1' }, body: new URLSearchParams(data),
      });
      refreshActivity(updated);
      refreshTokens(updated);
      if (filtering) {
        history.replaceState(history.state, '', url);
        for (const name of ['date', 'scope']) {
          form.elements.namedItem(name).value = updated.querySelector(`.top .filters [name="${name}"]`).value;
        }
        const navSelector = '.side nav a, .tabbar a';
        const links = updated.querySelectorAll(navSelector);
        document.querySelectorAll(navSelector).forEach((link, index) => {
          if (links[index]) link.setAttribute('href', links[index].getAttribute('href'));
        });
        showFeedback(panel, '筛选已应用', 'ok');
        return;
      }

      const flash = updated.querySelector('.main > .flash');
      if (!flash) throw new Error('无操作结果');
      const failed = flash.classList.contains('err');
      if (!failed) {
        if (action === 'save_settings') replacePart(updated, '#settings-config');
        if (action === 'stock_save' || action === 'stock_toggle' || action === 'stock_bulk') {
          updateStockPool(updated, action === 'stock_bulk');
          if (action === 'stock_save') form.reset();
        }
        if (action === 'fundamentals_save') replacePart(updated, '#settings-fundamentals-data');
        if (action === 'run_pipeline') {
          waitForStartUntil = Date.now() + 15000;
          scheduleActivity();
        }
      }
      document.querySelector('.main > .flash')?.remove();
      showFeedback(panel.isConnected ? panel : document.getElementById(panel.id) || page, flash.textContent.trim(), failed ? 'error' : 'ok');
    } catch {
      showFeedback(panel.isConnected ? panel : page, '当前未能确认操作结果，请查看操作日志后再试。', 'error');
    } finally {
      submitting = false;
      form.removeAttribute('aria-busy');
      fields.forEach((field) => { field.disabled = false; });
      updateStockSelection();
    }
  });

  if (page.querySelector('.settings-status[data-state="running"]')) scheduleActivity();
})();
