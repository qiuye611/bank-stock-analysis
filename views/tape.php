<?php
/** @var list<array<string,mixed>> $stocks */
/** @var string $code */
/** @var array<string,mixed> $snap */
$quote = $snap['quote'] ?? [];
$macd = $snap['macd'] ?? [];
$book = $snap['book'] ?? [];
$pct = isset($quote['pct']) ? (float) $quote['pct'] : null;
?>
<section class="panel tape-head">
  <div>
    <p class="muted">模拟成交，不连接券商。分时 MACD 定方向，大单决定跟不跟，可卖仓位有差价就卖。当天买入的股要等下一个交易日才能卖。</p>
    <p class="tape-price num <?= cls_chg($pct) ?>" id="tape-price"><span id="tape-last"><?= isset($quote['price']) ? n((float) $quote['price'], 2) : '—' ?></span> <span id="tape-pct"><?= $pct === null ? '' : pct($pct, 2, true) ?></span></p>
    <p class="muted" id="tape-session"><?= e((string) ($snap['session'] ?? '')) ?> · <?= e((string) ($snap['name'] ?? '')) ?></p>
  </div>
  <form class="toolbar" id="tape-form">
    <label>股票
      <select name="code" id="tape-code">
        <?php foreach ($stocks as $stock): ?>
          <option value="<?= e($stock['ts_code']) ?>" <?= $stock['ts_code'] === $code ? 'selected' : '' ?>><?= e($stock['name'] . ' ' . $stock['ts_code']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>大单金额（元）<input id="tape-amount" type="number" min="100000" step="10000" value="500000"></label>
    <label>差价（%）<input id="tape-spread" type="number" min="0.05" max="5" step="0.05" value="0.30"></label>
    <label class="check"><input id="tape-armed" type="checkbox">开启盯盘</label>
    <button class="btn ghost" type="button" id="tape-once">用最近一笔大单模拟</button>
  </form>
</section>
<p class="muted" id="tape-decision"><?= e((string) ($snap['decision'] ?? '')) ?></p>
<p class="muted" id="tape-note"><?= e((string) ($snap['note'] ?? '')) ?></p>
<section class="stats">
  <article class="stat"><span>MACD 方向</span><strong id="tape-bias"><?= e((string) ($macd['bias_short'] ?? '—')) ?></strong></article>
  <article class="stat"><span>DIF / DEA</span><strong class="num" id="tape-macd"><?= isset($macd['dif'], $macd['dea']) && $macd['dif'] !== null ? n((float) $macd['dif'], 4) . ' / ' . n((float) $macd['dea'], 4) : '—' ?></strong></article>
  <article class="stat"><span>模拟持仓 / 可卖</span><strong class="num" id="tape-shares"><?= (int) ($book['shares'] ?? 0) ?> / <?= (int) ($book['sellable'] ?? 0) ?></strong></article>
  <article class="stat"><span>成本 / 浮动</span><strong class="num" id="tape-pnl"><?= !isset($book['avg']) || $book['avg'] === null ? '—' : n((float) $book['avg'], 3) ?></strong></article>
</section>
<div class="tape-grid">
  <section class="panel">
    <header><h2>最近大单</h2><span class="muted">单笔成交额达到左侧阈值</span></header>
    <div class="table-wrap">
      <table class="grid">
        <thead><tr><th>时间</th><th>方向</th><th>价格</th><th>金额（万）</th></tr></thead>
        <tbody id="tape-prints">
          <?php foreach ($snap['prints'] ?? [] as $row): ?>
            <tr>
              <td class="num"><?= e((string) $row['time']) ?></td>
              <td class="<?= $row['side'] === 'buy' ? 'up' : 'down' ?>"><?= e((string) $row['side_label']) ?></td>
              <td class="num"><?= n((float) $row['price'], 2) ?></td>
              <td class="num"><?= n(((float) $row['amount']) / 10000, 1) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
  <section class="panel">
    <header><h2>模拟成交</h2>
      <form method="post">
        <input type="hidden" name="action" value="tape_reset">
        <input type="hidden" name="code" id="tape-reset-code" value="<?= e($code) ?>">
        <input type="hidden" name="back" value="index.php?page=tape&code=<?= e($code) ?>">
        <button class="btn ghost">清空这只</button>
      </form>
    </header>
    <div class="table-wrap tape-log">
      <table class="grid">
        <thead><tr><th>时间</th><th>方向</th><th>股数</th><th>价格</th><th>原因</th></tr></thead>
        <tbody id="tape-fills">
          <?php foreach ($snap['fills'] ?? [] as $row): ?>
            <tr>
              <td class="num"><?= e((string) $row['clock']) ?></td>
              <td><?= $row['side'] === 'buy' ? '买入' : '卖出' ?></td>
              <td class="num"><?= (int) $row['shares'] ?></td>
              <td class="num"><?= n((float) $row['price'], 2) ?></td>
              <td><?= e((string) $row['reason']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>
