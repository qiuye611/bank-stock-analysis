<section class="stats slim">
  <article class="stat"><span>自选</span><strong><?= count($rows) ?></strong></article>
  <article class="stat"><span>当日有信号</span><strong><?= (int) $signalCount ?></strong></article>
  <article class="stat"><span>策略模拟持仓</span><strong><?= (int) $openCount ?></strong></article>
</section>
<div class="stock-grid" id="watch-grid">
  <?php foreach ($rows as $row): ?>
    <article class="stock-tile" draggable="true" data-code="<?= e($row['ts_code']) ?>">
      <div class="row"><strong><?= e($row['name']) ?></strong><small class="num"><?= e($row['ts_code']) ?></small></div>
      <div class="price num <?= cls_chg(num_or_null($row['pct_chg'])) ?>"><?= $row['close'] === null ? '—' : n((float) $row['close']) ?> <span><?= $row['pct_chg'] === null ? '' : pct((float) $row['pct_chg'], 2, true) ?></span></div>
      <p class="muted"><?= $row['direction'] ? e(direction_label($row['direction']) . ' ' . grade_label($row['grade'], (int) $row['quality_score'])) : '暂无信号' ?></p>
      <p>仓位参考 <?= $row['position_pct'] === null ? '—' : n((float) $row['position_pct'], 1) . '%' ?> · 止损 <?= n(num_or_null($row['stop_price'])) ?></p>
      <div class="inline">
        <a class="btn ghost" href="index.php?page=stock&code=<?= e($row['ts_code']) ?>&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">查看K线</a>
        <a class="btn ghost" href="index.php?page=trading&code=<?= e($row['ts_code']) ?>&date=<?= e($asOf) ?>">交易计划</a>
        <form method="post">
          <input type="hidden" name="action" value="watch_remove">
          <input type="hidden" name="code" value="<?= e($row['ts_code']) ?>">
          <input type="hidden" name="back" value="index.php?page=watchlist&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
          <button class="btn ghost">移除</button>
        </form>
      </div>
    </article>
  <?php endforeach; ?>
</div>
<form id="watch-order" method="post">
  <input type="hidden" name="action" value="watch_order">
  <input type="hidden" name="back" value="index.php?page=watchlist&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
  <button class="btn" type="submit">保存拖拽顺序</button>
</form>
<?php if (!$rows): ?><div class="empty">自选是空的。在信号或个股页加入。</div><?php endif; ?>
