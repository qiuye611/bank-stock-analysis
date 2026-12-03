<section class="stats slim">
  <article class="stat"><span>接近强支撑 ±1%</span><strong><?= (int) $nearSupport ?></strong></article>
  <article class="stat"><span>接近强压力 ±1%</span><strong><?= (int) $nearResistance ?></strong></article>
  <article class="stat"><span>覆盖股票</span><strong><?= count($rows) ?></strong></article>
</section>
<div class="table-wrap sticky">
<table class="grid js-table">
  <thead>
    <tr>
      <th data-sort="text">股票</th>
      <th data-sort="num">现价</th>
      <th data-sort="num">强支撑</th>
      <th data-sort="num">弱支撑</th>
      <th data-sort="num">分水岭</th>
      <th data-sort="num">弱压力</th>
      <th data-sort="num">强压力</th>
      <th data-sort="num">止盈参考</th>
      <th data-sort="num">止损参考</th>
      <th>位置</th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($rows as $row): ?>
    <tr class="<?= str_contains((string) $row['location_tag'], '强支撑') ? 'zone-support' : '' ?> <?= str_contains((string) $row['location_tag'], '强压力') ? 'zone-resist' : '' ?>">
      <td><a href="index.php?page=stock&code=<?= e($row['ts_code']) ?>&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>"><?= e($row['name']) ?><small><?= e($row['ts_code']) ?></small></a></td>
      <td class="num" data-value="<?= e((string) $row['close']) ?>"><?= n((float) $row['close']) ?></td>
      <?php foreach (['strong_support','weak_support','pivot','weak_resistance','strong_resistance','take_profit','stop_loss'] as $key): ?>
        <td class="num" data-value="<?= e((string) ($row['dists'][$key] ?? '')) ?>">
          <?= n(num_or_null($row[$key])) ?>
          <small><?= $row['dists'][$key] === null ? '' : pct((float) $row['dists'][$key], 1, true) ?></small>
        </td>
      <?php endforeach; ?>
      <td><?= e((string) $row['location_tag']) ?><?php if ($row['caution']): ?><small><?= e($row['caution']) ?></small><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php if (!$rows): ?><div class="empty">先同步行情并重算指标，这里才会出现价格带。</div><?php endif; ?>
