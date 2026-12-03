<section class="panel trade-panel" id="trade-positions">
  <header><h2>实际持仓</h2><span class="muted">收盘行情 <?= e($desk['session'] ?? '待同步') ?></span></header>
  <?php if (!$desk['positions']): ?>
    <div class="empty">尚未录入实际持仓。<a href="index.php?page=trading#trade-fill">录入成交</a></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="grid trade-table">
      <thead><tr><th>股票</th><th>持有 / 可卖</th><th>成本 / 收盘</th><th>保护与减仓</th><th>待处理</th><th>盈亏</th></tr></thead>
      <tbody>
        <?php foreach ($desk['positions'] as $position): ?>
        <tr>
          <td><a href="index.php?page=trading&amp;code=<?= e($position['ts_code']) ?>#trade-fill"><?= e($position['name']) ?></a></td>
          <td class="num"><?= (int) $position['shares'] ?> / <?= (int) $position['sellable'] ?> 股</td>
          <td class="num"><?= n($position['average']) ?> / <?= n(num_or_null($position['quote']['close'] ?? null)) ?><?php if ($position['quote']): ?><small><?= e($position['quote']['trade_date']) ?></small><?php endif; ?></td>
          <td>保护 <?= n($position['protection']) ?><?php if ($position['target'] !== null): ?><small>减 <?= (int) $position['trimShares'] ?> 股 · <?= n($position['target']) ?></small><?php endif; ?></td>
          <td><span class="<?= $position['stopHit'] ? 'tag stop' : '' ?>"><?= e($position['action']) ?></span>
            <?php if ($position['event']): ?><small><?= e($position['event']['title']) ?> · <?= $position['event']['estimated'] ? '约 ' : '' ?><?= (int) $position['event']['days'] ?> 个交易日</small><?php endif; ?></td>
          <td class="num">浮动 <?= n($position['pnl']) ?><small>已实现 <?= n((float) $position['realized']) ?></small></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <small class="muted">按 FIFO 计算成本。浮动盈亏含预计卖出成本，已实现盈亏使用录入的成交费用。</small>
  <?php endif; ?>
</section>
