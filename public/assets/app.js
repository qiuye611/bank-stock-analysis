document.querySelectorAll('.tip').forEach((button) => {
  const box = button.querySelector('.tip-box');
  if (!box) return;
  const place = () => {
    const rect = button.getBoundingClientRect();
    const width = 256;
    box.style.left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8)) + 'px';
    box.style.top = (rect.bottom + 6) + 'px';
  };
  button.addEventListener('mouseenter', place);
  button.addEventListener('focus', place);
  button.addEventListener('click', (event) => event.stopPropagation());
});

const navToggle = document.getElementById('nav-toggle');
if (navToggle) {
  navToggle.addEventListener('click', () => {
    const side = document.querySelector('.side');
    if (side) side.classList.toggle('open');
  });
}

function tokenColor(name) {
  const raw = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  const canvas = document.createElement('canvas');
  canvas.width = 1;
  canvas.height = 1;
  const ctx = canvas.getContext('2d');
  ctx.fillStyle = '#000';
  ctx.fillStyle = raw;
  ctx.fillRect(0, 0, 1, 1);
  const px = ctx.getImageData(0, 0, 1, 1).data;
  return 'rgb(' + px[0] + ', ' + px[1] + ', ' + px[2] + ')';
}

document.querySelectorAll('.js-expand').forEach((row) => {
  row.addEventListener('click', (event) => {
    if (event.target.closest('a,button,form')) return;
    const detail = row.nextElementSibling;
    if (detail && detail.classList.contains('detail')) detail.classList.toggle('open');
  });
});

document.querySelectorAll('table.js-table').forEach((table) => {
  const heads = table.querySelectorAll('thead th');
  heads.forEach((th, index) => {
    th.addEventListener('click', (event) => {
      if (event.target.closest('.tip')) return;
      const tbody = table.querySelector('tbody');
      const rows = Array.from(tbody.querySelectorAll('tr')).filter((tr) => !tr.classList.contains('detail'));
      const dir = th.dataset.dir === 'asc' ? 'desc' : 'asc';
      heads.forEach((item) => delete item.dataset.dir);
      th.dataset.dir = dir;
      const numeric = th.dataset.sort === 'num' || th.cellIndex > 0 && th.textContent.match(/价|分|率|收益|回撤/);
      rows.sort((a, b) => {
        const av = cellValue(a, index);
        const bv = cellValue(b, index);
        if (numeric) return (dir === 'asc' ? 1 : -1) * ((parseFloat(av) || 0) - (parseFloat(bv) || 0));
        return (dir === 'asc' ? 1 : -1) * av.localeCompare(bv, 'zh');
      });
      rows.forEach((row) => {
        tbody.appendChild(row);
        const detail = row.nextElementSibling;
        if (detail && detail.classList.contains('detail')) tbody.appendChild(detail);
      });
    });
  });
});

function cellValue(row, index) {
  const cell = row.children[index];
  if (!cell) return '';
  if (cell.dataset.value) return cell.dataset.value;
  return cell.textContent.trim();
}

const grid = document.getElementById('watch-grid');
const orderForm = document.getElementById('watch-order');
if (grid && orderForm) {
  let drag = null;
  grid.querySelectorAll('[draggable]').forEach((card) => {
    card.addEventListener('dragstart', () => { drag = card; });
    card.addEventListener('dragover', (event) => event.preventDefault());
    card.addEventListener('drop', (event) => {
      event.preventDefault();
      if (!drag || drag === card) return;
      const cards = Array.from(grid.children);
      const from = cards.indexOf(drag);
      const to = cards.indexOf(card);
      if (from < to) card.after(drag);
      else card.before(drag);
    });
  });
  orderForm.addEventListener('submit', () => {
    grid.querySelectorAll('[data-code]').forEach((card) => {
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'order[]';
      input.value = card.dataset.code;
      orderForm.appendChild(input);
    });
  });
}

const chartHost = document.getElementById('chart');
if (chartHost && chartHost.dataset.code) {
  const freqButtons = document.querySelectorAll('.js-freq');
  const load = (freq) => drawStock(chartHost.dataset.code, freq);
  freqButtons.forEach((button) => {
    button.addEventListener('click', () => {
      freqButtons.forEach((item) => item.classList.remove('active'));
      button.classList.add('active');
      load(button.dataset.freq || 'D');
    });
  });
  load('D');
}

function drawStock(code, freq) {
  if (typeof LightweightCharts === 'undefined') {
    chartHost.textContent = 'K 线库没有加载。检查网络后再打开个股页。';
    return;
  }
  const params = new URLSearchParams({ page: 'api', action: 'chart', code, freq, date: new URLSearchParams(location.search).get('date') || '' });
  fetch('index.php?' + params.toString())
    .then((res) => res.json())
    .then((data) => {
      mountChart(chartHost, data.candles, data.markers || [], data.levels || [], [
        [data.ma20, tokenColor('--color-muted'), 1],
        [data.ma60, tokenColor('--color-ink-2'), 1],
        [data.ma120, tokenColor('--color-ink'), 2],
      ]);
      mountHistogram(document.getElementById('volume'), data.volume || []);
      mountLine(document.getElementById('rsi'), data.rsi || [], tokenColor('--color-ink'));
      mountHistogram(document.getElementById('macd'), data.macd || []);
    })
    .catch(() => { chartHost.textContent = '行情图加载失败。'; });
}

function mountChart(el, candles, markers, levels, lines) {
  el.innerHTML = '';
  const chart = LightweightCharts.createChart(el, chartOptions(el));
  const rise = tokenColor('--color-error');
  const fall = tokenColor('--color-success');
  const series = chart.addCandlestickSeries({
    upColor: rise, downColor: fall, borderUpColor: rise, borderDownColor: fall, wickUpColor: rise, wickDownColor: fall,
  });
  series.setData(candles);
  series.setMarkers(markers);
  lines.forEach(([points, color, width]) => {
    if (!points || !points.length) return;
    const line = chart.addLineSeries({ color, lineWidth: width, priceLineVisible: false, lastValueVisible: false });
    line.setData(points);
  });
  levels.forEach((level) => {
    if (!level.price) return;
    series.createPriceLine({ price: level.price, color: level.color, lineWidth: level.width, lineStyle: level.style, title: level.title, axisLabelVisible: true });
  });
  chart.timeScale().fitContent();
}

function mountHistogram(el, points) {
  if (!el) return;
  el.innerHTML = '';
  if (typeof LightweightCharts === 'undefined') return;
  const chart = LightweightCharts.createChart(el, chartOptions(el));
  const series = chart.addHistogramSeries({ priceLineVisible: false });
  series.setData(points);
  chart.timeScale().fitContent();
}

function mountLine(el, points, color) {
  if (!el) return;
  el.innerHTML = '';
  if (typeof LightweightCharts === 'undefined' || !points.length) return;
  const chart = LightweightCharts.createChart(el, chartOptions(el));
  const series = chart.addLineSeries({ color, lineWidth: 2, priceLineVisible: false });
  series.setData(points);
  chart.timeScale().fitContent();
}

function chartOptions(el) {
  const style = getComputedStyle(el);
  const padX = parseFloat(style.paddingLeft) + parseFloat(style.paddingRight);
  const padY = parseFloat(style.paddingTop) + parseFloat(style.paddingBottom);
  const room = Math.min(el.clientWidth, document.documentElement.clientWidth) - padX;
  return {
    width: Math.max(1, room),
    height: Math.max(1, el.clientHeight - padY),
    layout: { background: { color: tokenColor('--color-sheet') }, textColor: tokenColor('--color-muted') },
    grid: { vertLines: { color: tokenColor('--color-rule') }, horzLines: { color: tokenColor('--color-rule') } },
    rightPriceScale: { borderColor: tokenColor('--color-rule') },
    timeScale: { borderColor: tokenColor('--color-rule'), rightOffset: 16 },
    crosshair: { mode: 0 },
  };
}

const equityNode = document.getElementById('equity-data');
const equityHost = document.getElementById('equity');
if (equityNode && equityHost) {
  const series = JSON.parse(equityNode.textContent || '[]');
  const colors = [tokenColor('--color-ink'), tokenColor('--color-rise'), tokenColor('--color-fall')];
  const all = series.flatMap((item) => item.equity.map((point) => point.equity));
  if (!all.length) {
    equityHost.textContent = '没有净值曲线。';
  } else {
    const min = Math.min(...all);
    const max = Math.max(...all);
    const w = equityHost.clientWidth || 800;
    const h = 280;
    const span = max - min || 1;
    let svg = `<svg viewBox="0 0 ${w} ${h}" width="100%" height="${h}">`;
    series.forEach((item, idx) => {
      const pts = item.equity.map((point, i) => {
        const x = item.equity.length === 1 ? 0 : (i / (item.equity.length - 1)) * (w - 20) + 10;
        const y = h - 20 - ((point.equity - min) / span) * (h - 40);
        return `${x},${y}`;
      }).join(' ');
      svg += `<polyline fill="none" stroke="${colors[idx % colors.length]}" stroke-width="2" points="${pts}"></polyline>`;
    });
    svg += '</svg>';
    equityHost.innerHTML = svg + '<p class="muted">基础、增强、仓位</p>';
  }
}
