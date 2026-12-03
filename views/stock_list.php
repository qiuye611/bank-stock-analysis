<div class="stock-grid">
<?php foreach ($rows as $row): ?>
  <a class="stock-tile" href="index.php?page=stock&code=<?= e($row['ts_code']) ?>&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
    <div class="row"><strong><?= e($row['name']) ?></strong><small><?= e($row['board_type']) ?></small></div>
    <div class="price num <?= cls_chg(num_or_null($row['pct_chg'])) ?>"><?= $row['close'] === null ? '—' : n((float) $row['close']) ?></div>
    <div class="muted num"><?= $row['pct_chg'] === null ? '' : pct((float) $row['pct_chg'], 2, true) ?></div>
    <?php if ($row['direction']): ?><span class="tag <?= e($row['direction']) ?>"><?= e(direction_label($row['direction'])) ?></span><?php endif; ?>
  </a>
<?php endforeach; ?>
</div>
<?php if (!$rows): ?><div class="empty">当前范围没有股票。</div><?php endif; ?>
