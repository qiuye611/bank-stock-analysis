(function () {
  const code = document.getElementById('tape-code');
  const armed = document.getElementById('tape-armed');
  const amount = document.getElementById('tape-amount');
  const spread = document.getElementById('tape-spread');
  if (!code || !armed || !amount || !spread) return;

  armed.checked = localStorage.getItem('tape-armed') === '1';
  armed.addEventListener('change', () => {
    localStorage.setItem('tape-armed', armed.checked ? '1' : '0');
    refresh(false);
  });
  code.addEventListener('change', () => {
    const params = new URLSearchParams(location.search);
    params.set('page', 'tape');
    params.set('code', code.value);
    location.search = params.toString();
  });
  document.getElementById('tape-once').addEventListener('click', () => refresh(true));

  function num(value, digits) {
    if (value === null || value === undefined || Number.isNaN(Number(value))) return '—';
    return Number(value).toLocaleString('zh-CN', { minimumFractionDigits: digits, maximumFractionDigits: digits });
  }

  function paint(data) {
    if (!data || !data.ok) {
      const note = document.getElementById('tape-note');
      note.textContent = data && data.error ? data.error : '行情暂时没有返回';
      return;
    }
    const quote = data.quote || {};
    const price = document.getElementById('tape-price');
    const pct = Number(quote.pct);
    price.className = 'tape-price num ' + (pct > 0 ? 'up' : pct < 0 ? 'down' : 'flat');
    document.getElementById('tape-last').textContent = num(quote.price, 2);
    document.getElementById('tape-pct').textContent = Number.isNaN(pct) ? '' : (pct > 0 ? '+' : '') + num(pct, 2) + '%';
    document.getElementById('tape-session').textContent = (data.session || '') + ' · ' + (data.name || '');
    document.getElementById('tape-decision').textContent = data.decision || '';
    document.getElementById('tape-note').textContent = data.note || '';
    document.getElementById('tape-bias').textContent = (data.macd && data.macd.bias_short) || '—';
    const macd = data.macd || {};
    document.getElementById('tape-macd').textContent = macd.dif === null || macd.dif === undefined
      ? '—'
      : num(macd.dif, 4) + ' / ' + num(macd.dea, 4) + ' · ' + (macd.source || '');
    const book = data.book || {};
    document.getElementById('tape-shares').textContent = (book.shares || 0) + ' / ' + (book.sellable || 0);
    const pnl = document.getElementById('tape-pnl');
    pnl.textContent = book.avg === null || book.avg === undefined
      ? '—'
      : num(book.avg, 3) + (book.pnl === null || book.pnl === undefined ? '' : ' / ' + num(book.pnl, 0));
    pnl.className = 'num ' + (book.pnl > 0 ? 'up' : book.pnl < 0 ? 'down' : '');
    fillPrints(data.prints || []);
    fillFills(data.fills || []);
    const resetCode = document.getElementById('tape-reset-code');
    if (resetCode) resetCode.value = data.code || code.value;
  }

  function fillPrints(rows) {
    const body = document.getElementById('tape-prints');
    body.replaceChildren();
    rows.forEach((row) => {
      const tr = document.createElement('tr');
      tr.append(cell(row.time, 'num'), cell(row.side_label, row.side === 'buy' ? 'up' : 'down'), cell(num(row.price, 2), 'num'), cell(num(row.amount / 10000, 1), 'num'));
      body.append(tr);
    });
  }

  function fillFills(rows) {
    const body = document.getElementById('tape-fills');
    body.replaceChildren();
    rows.forEach((row) => {
      const tr = document.createElement('tr');
      tr.append(cell(row.clock, 'num'), cell(row.side === 'buy' ? '买入' : '卖出'), cell(String(row.shares), 'num'), cell(num(row.price, 2), 'num'), cell(row.reason));
      body.append(tr);
    });
  }

  function cell(text, className) {
    const td = document.createElement('td');
    if (className) td.className = className;
    td.textContent = text == null ? '' : String(text);
    return td;
  }

  async function refresh(once) {
    const q = new URLSearchParams({
      page: 'api',
      action: 'tape',
      code: code.value,
      amount: amount.value || '500000',
      spread: spread.value || '0.3',
      armed: armed.checked ? '1' : '0',
      once: once ? '1' : '0',
    });
    try {
      const res = await fetch('index.php?' + q.toString(), { cache: 'no-store' });
      paint(await res.json());
    } catch (error) {
      document.getElementById('tape-note').textContent = '刷新失败';
    }
  }

  refresh(false);
  setInterval(() => refresh(false), 3000);
})();
