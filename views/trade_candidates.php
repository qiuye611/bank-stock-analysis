<section class="panel trade-panel">
  <header><h2>买点跟踪</h2><span class="muted">日线 <?= e($desk['session'] ?? '待同步') ?> · 周线使用已完成周期</span></header>
  <?php if (!$tradeCandidates): ?>
    <p class="empty"><?= $desk['dataReady'] ? '当前范围暂无接近条件的股票。' : '该交易日的未复权行情待同步。' ?></p>
  <?php else: ?>
  <div class="table-wrap">
    <table class="grid trade-table">
      <thead><tr><th>股票与形态</th><th>进度</th><th>参考价</th><th>条件与事件</th><th>计划</th></tr></thead>
      <tbody>
      <?php foreach ($tradeCandidates as $item): ?>
        <tr>
          <td><a href="index.php?page=stock&amp;code=<?= e($item['ts_code']) ?>&amp;date=<?= e($asOf) ?>"><?= e($item['name']) ?></a><small><?= e(\Bank\Trading\Setups::LABELS[$item['setup']]) ?></small></td>
          <td><span class="tag <?= $item['state'] === 'confirmed' ? 'buy' : ($item['state'] === 'failed' ? 'stop' : '') ?>"><?= e(\Bank\Trading\Setups::STATES[$item['state']]) ?></span></td>
          <td class="num"><?= n($item['reference']) ?><small>失效 <?= n($item['stop']) ?></small></td>
          <td><?= e($item['reason']) ?><small><?= e($item['state'] === 'confirmed' ? '已满足：' . $item['next'] : $item['next']) ?></small>
            <?php if ($item['event']): ?><small><?= e($item['event']['title']) ?> · <?= $item['event']['estimated'] ? '约 ' : '' ?><?= (int) $item['event']['days'] ?> 个交易日<?= $item['event']['blocks'] ? ' · 暂缓开仓或加仓' : '' ?></small><?php endif; ?></td>
          <td><?php if ($item['state'] !== 'failed'): ?><a class="btn ghost" href="<?= e('index.php?' . http_build_query(['page' => 'trading', 'code' => $item['ts_code'], 'setup' => $item['setup'], 'date' => $asOf]) . '#trade-plan') ?>">准备计划</a><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
