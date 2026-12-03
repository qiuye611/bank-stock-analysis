<?php
$chg = null;
if ($quote && $prev && (float) $prev['close'] > 0) {
    $chg = ((float) $quote['close'] / (float) $prev['close'] - 1) * 100;
}
$pb = num_or_null($valuation['pb'] ?? null);
$pbPct = num_or_null($valuation['pb_pct_5y'] ?? null);
?>
<section class="quote-head">
  <div>
    <h2><?= e($stock['name']) ?> <small class="num"><?= e($stock['ts_code']) ?></small></h2>
    <p class="price num <?= cls_chg($chg) ?>"><?= $quote ? n((float) $quote['close']) : '—' ?> <span><?= $chg === null ? '' : pct($chg, 2, true) ?></span></p>
    <p class="muted">PB <?= $pb === null ? '—' : n($pb, 2) ?><?= $pbPct === null ? '' : '（' . n($pbPct, 1) . '% 分位）' ?> · <?= e($stock['board_type']) ?></p>
  </div>
  <div class="quote-side">
    <p>策略模拟状态：<?= $position ? '持仓记录中' : '空仓' ?></p>
    <?php if ($position): ?>
      <p>入场参考 <b class="num"><?= n((float) $position['entry_price']) ?></b> · 止损参考 <b class="num"><?= n(num_or_null($position['stop_price'])) ?></b></p>
      <p>权重 <?= pct((float) $position['weight'] * 100, 1) ?></p>
    <?php endif; ?>
    <div class="inline">
      <a class="btn" href="index.php?page=trading&amp;code=<?= e($stock['ts_code']) ?>&amp;date=<?= e($asOf) ?>">计划与实际成交</a>
      <form method="post">
        <input type="hidden" name="action" value="watch_add">
        <input type="hidden" name="code" value="<?= e($stock['ts_code']) ?>">
        <input type="hidden" name="back" value="index.php?page=stock&code=<?= e($stock['ts_code']) ?>&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
        <button class="btn ghost"><?= $watched ? '已在自选' : '加入自选' ?></button>
      </form>
      <form method="post">
        <input type="hidden" name="action" value="position">
        <input type="hidden" name="code" value="<?= e($stock['ts_code']) ?>">
        <input type="hidden" name="op" value="<?= $position ? 'close' : 'open' ?>">
        <input type="hidden" name="back" value="index.php?page=stock&code=<?= e($stock['ts_code']) ?>&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
        <button class="btn ghost"><?= $position ? '标记模拟平仓' : '标记模拟持仓' ?></button>
      </form>
    </div>
  </div>
</section>
<section class="panel stock-charts" id="stock-charts" aria-label="个股行情图"
         data-code="<?= e($stock['ts_code']) ?>" data-date="<?= e($asOf) ?>">
  <div class="stock-chart-toolbar">
    <div class="freq" role="group" aria-label="K 线周期">
      <button type="button" class="btn js-freq active" data-freq="D" aria-pressed="true">日线</button>
      <button type="button" class="btn ghost js-freq" data-freq="W" aria-pressed="false">周线</button>
    </div>
    <div class="freq" role="group" aria-label="K 线缩放">
      <button type="button" class="btn ghost" data-zoom="out" aria-label="缩小 K 线" disabled>−</button>
      <button type="button" class="btn ghost" data-zoom="in" aria-label="放大 K 线" disabled>+</button>
      <button type="button" class="btn ghost" data-zoom="all" disabled>查看全部</button>
    </div>
  </div>
  <p class="muted stock-chart-hint">在 K 线图上横向拖拽浏览，滚轮或双指缩放。</p>
  <p class="muted" id="stock-chart-status" role="status">正在加载行情图…</p>
  <div id="stock-chart-plots" hidden>
    <div id="chart" class="stock-chart-pane" role="group" aria-label="K 线"></div>
    <div class="stock-chart-label">成交量</div>
    <div id="volume" class="stock-chart-pane" role="group" aria-label="成交量"></div>
    <details open>
      <summary>RSI / MACD</summary>
      <div class="stock-chart-label">RSI</div>
      <div id="rsi" class="stock-chart-pane" role="group" aria-label="RSI"></div>
      <div class="stock-chart-label">MACD</div>
      <div id="macd" class="stock-chart-pane" role="group" aria-label="MACD"></div>
    </details>
  </div>
</section>
<div class="three">
  <section class="panel">
    <header><h2>七级价格带</h2><span class="muted">历史结构参考</span></header>
    <?php if (!$levels): ?><div class="empty">尚无价格带。</div><?php else: ?>
      <table class="plain">
        <?php
        $close = (float) ($quote['close'] ?? 0);
        $bandRows = [
            '强压力' => 'strong_resistance',
            '弱压力' => 'weak_resistance',
            '分水岭' => 'pivot',
            '弱支撑' => 'weak_support',
            '强支撑' => 'strong_support',
            '止盈参考' => 'take_profit',
            '止损参考' => 'stop_loss',
        ];
        foreach ($bandRows as $label => $key):
            $val = (float) $levels[$key];
            $hit = $close > 0 && abs($close - $val) / $close <= 0.01;
        ?>
          <tr class="<?= $hit ? 'hit' : '' ?>"><td><?= e($label) ?></td><td class="num"><?= n($val) ?></td></tr>
        <?php endforeach; ?>
      </table>
      <p class="muted"><?= e((string) ($levels['location_tag'] ?? '')) ?> <?= e((string) ($levels['caution'] ?? '')) ?></p>
    <?php endif; ?>
  </section>
  <section class="panel">
    <header><h2>指标快照</h2></header>
    <?php if (!$indicator): ?><div class="empty">尚无指标。</div><?php else: ?>
      <ul class="kv">
        <li><span>RSI14</span><b class="num"><?= n((float) $indicator['rsi14'], 1) ?></b></li>
        <li><span>MACD</span><b class="num"><?= n((float) $indicator['macd_dif'], 3) ?> / <?= n((float) $indicator['macd_dea'], 3) ?></b></li>
        <li><span>ATR20</span><b class="num"><?= n((float) $indicator['atr20'], 3) ?></b></li>
        <li><span>波动率分位</span><b class="num"><?= $indicator['vol_pct_20d'] === null ? '—' : n((float) $indicator['vol_pct_20d'], 1) . '%' ?></b></li>
        <li><span>量比</span><b class="num"><?= n((float) $indicator['volume_ratio'], 2) ?></b></li>
        <li><span>周线</span><b><?= e((string) $indicator['weekly_trend']) ?></b></li>
        <li><span>相对强弱斜率</span><b class="num"><?= $indicator['rs_slope_20d'] === null ? '—' : n((float) $indicator['rs_slope_20d'], 4) ?></b></li>
      </ul>
    <?php endif; ?>
  </section>
  <section class="panel">
    <header><h2>信号历史</h2></header>
    <ul class="timeline">
      <?php foreach ($history as $item): ?>
        <li><b class="num"><?= e($item['trade_date']) ?></b> <?= e(direction_label($item['direction'])) ?> <?= e(grade_label($item['grade'], (int) $item['quality_score'])) ?></li>
      <?php endforeach; ?>
    </ul>
    <?php if (!$history): ?><div class="empty">还没有信号。</div><?php endif; ?>
  </section>
</div>
<script defer src="https://unpkg.com/lightweight-charts@4.2.0/dist/lightweight-charts.standalone.production.js"></script>
<script defer src="assets/stock-chart.js?v=1"></script>
