(() => {
  const root = document.getElementById('stock-charts');
  if (!root) return;

  const status = document.getElementById('stock-chart-status');
  const plots = document.getElementById('stock-chart-plots');
  const freqButtons = root.querySelectorAll('[data-freq]');
  const zoomButtons = root.querySelectorAll('[data-zoom]');
  const priceHost = document.getElementById('chart');
  const panes = [];
  let request;
  let resizeObserver;
  let barCount = 0;

  async function load(freq) {
    request?.abort();
    const current = request = new AbortController();
    resizeObserver?.disconnect();
    panes.splice(0).forEach(({ chart }) => chart.remove());
    plots.hidden = true;
    status.hidden = false;
    zoomButtons.forEach((button) => { button.disabled = true; });
    freqButtons.forEach((button) => {
      const active = button.dataset.freq === freq;
      button.classList.toggle('active', active);
      button.setAttribute('aria-pressed', String(active));
    });

    if (typeof LightweightCharts === 'undefined') {
      status.textContent = 'K 线库没有加载，请检查网络后重试。';
      return;
    }
    status.textContent = '正在加载行情图…';
    const params = new URLSearchParams({
      page: 'api', action: 'chart', code: root.dataset.code, date: root.dataset.date, freq,
    });
    try {
      const response = await fetch('index.php?' + params, { signal: current.signal });
      if (!response.ok) throw new Error('Chart request failed');
      const data = await response.json();
      if (current.signal.aborted) return;
      if (!data.candles.length) {
        status.textContent = '所选日期暂无行情数据。';
        return;
      }
      plots.hidden = false;
      mount(data);
      status.hidden = true;
      zoomButtons.forEach((button) => { button.disabled = false; });
    } catch {
      if (current.signal.aborted) return;
      resizeObserver?.disconnect();
      panes.splice(0).forEach(({ chart }) => chart.remove());
      plots.hidden = true;
      status.textContent = '行情图加载失败，请切换周期重试。';
    }
  }

  function mount(data) {
    const ruleColor = tokenColor('--color-rule');
    const inkColor = tokenColor('--color-ink');
    const options = {
      layout: { background: { color: tokenColor('--color-sheet') }, textColor: tokenColor('--color-muted') },
      localization: { locale: 'zh-CN', dateFormat: 'yyyy-MM-dd' },
      grid: { vertLines: { color: ruleColor }, horzLines: { color: ruleColor } },
      rightPriceScale: { borderColor: ruleColor, minimumWidth: 96 },
      timeScale: {
        borderColor: ruleColor, fixLeftEdge: true, fixRightEdge: true, lockVisibleTimeRangeOnResize: true,
      },
      crosshair: { mode: LightweightCharts.CrosshairMode.Normal },
    };
    function addPane(el, primary = false) {
      const chart = LightweightCharts.createChart(el, {
        ...options,
        width: priceHost.clientWidth,
        height: parseFloat(getComputedStyle(el).height),
        handleScroll: primary ? { horzTouchDrag: true, vertTouchDrag: false } : false,
        handleScale: primary,
      });
      const pane = { el, chart, series: null };
      panes.push(pane);
      return pane;
    }

    const price = addPane(priceHost, true);
    const rise = tokenColor('--color-error');
    const fall = tokenColor('--color-success');
    price.series = price.chart.addCandlestickSeries({
      upColor: rise, downColor: fall, borderUpColor: rise, borderDownColor: fall, wickUpColor: rise, wickDownColor: fall,
    });
    price.series.setData(data.candles);
    price.series.setMarkers([...(data.markers || [])].sort((a, b) => a.time.localeCompare(b.time)));
    [
      [data.ma20, tokenColor('--color-muted'), 1],
      [data.ma60, tokenColor('--color-ink-2'), 1],
      [data.ma120, inkColor, 2],
    ].forEach(([points, color, lineWidth]) => {
      if (!points?.length) return;
      price.chart.addLineSeries({ color, lineWidth, priceLineVisible: false, lastValueVisible: false }).setData(points);
    });
    for (const { price: level, color, width, style, title } of data.levels || []) {
      if (level) price.series.createPriceLine({ price: level, color, lineWidth: width, lineStyle: style, title, axisLabelVisible: true });
    }

    const volume = addPane(document.getElementById('volume'));
    volume.series = volume.chart.addHistogramSeries({ priceLineVisible: false, priceFormat: { type: 'volume' } });
    const rsi = addPane(document.getElementById('rsi'));
    rsi.series = rsi.chart.addLineSeries({ color: inkColor, lineWidth: 2, priceLineVisible: false });
    const macd = addPane(document.getElementById('macd'));
    macd.series = macd.chart.addHistogramSeries({ priceLineVisible: false, priceFormat: { type: 'price', precision: 3, minMove: 0.001 } });
    const indicators = [volume, rsi, macd];
    const lastTime = data.candles.at(-1).time;
    [data.volume, data.rsi, data.macd].forEach((points, index) => {
      // Keep the same logical bar index in every pane, including missing indicator dates.
      const byTime = new Map((points || []).map((point) => [point.time, point]));
      const { chart, series } = indicators[index];
      series.setData(data.candles.map(({ time }) => byTime.get(time) || { time }));
      // The library uses the last non-whitespace point to anchor the time axis.
      if (!byTime.has(lastTime)) {
        chart.addLineSeries({ visible: false, priceScaleId: '' }).setData([{ time: lastTime, value: 0 }]);
      }
    });

    const scale = price.chart.timeScale();
    scale.subscribeVisibleLogicalRangeChange((range) => {
      if (range) indicators.forEach(({ chart }) => chart.timeScale().setVisibleLogicalRange(range));
    });
    panes.forEach((source) => {
      source.chart.subscribeCrosshairMove(({ time, logical }) => {
        panes.forEach((target) => {
          if (target === source) return;
          const point = logical === undefined ? undefined : target.series.dataByIndex(logical);
          const value = point?.close ?? point?.value;
          if (time && value !== undefined && target.series.priceToCoordinate(value) !== null) {
            target.chart.setCrosshairPosition(value, time, target.series);
          } else {
            target.chart.clearCrosshairPosition();
          }
        });
      });
    });

    barCount = data.candles.length;
    scale.setVisibleLogicalRange({ from: Math.max(0, barCount - 120), to: barCount - 1 });
    resizeObserver = new ResizeObserver(() => {
      const width = priceHost.clientWidth;
      if (width) panes.forEach(({ el, chart }) => chart.resize(width, parseFloat(getComputedStyle(el).height)));
    });
    resizeObserver.observe(priceHost);
  }

  freqButtons.forEach((button) => button.addEventListener('click', () => load(button.dataset.freq)));
  zoomButtons.forEach((button) => button.addEventListener('click', () => {
    const scale = panes[0].chart.timeScale();
    const range = scale.getVisibleLogicalRange();
    if (!range) return;
    if (button.dataset.zoom === 'all') {
      scale.fitContent();
      return;
    }
    const factor = button.dataset.zoom === 'in' ? 0.75 : 1 / 0.75;
    const span = Math.min(barCount, Math.max(Math.min(8, barCount), (range.to - range.from + 1) * factor));
    const from = Math.max(0, Math.min(barCount - span, (range.from + range.to - span + 1) / 2));
    scale.setVisibleLogicalRange({ from, to: from + span - 1 });
  }));
  load('D');
})();
