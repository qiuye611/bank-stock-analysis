<div class="cards health-cards">
<?php foreach ($cards as $card): ?>
  <article class="panel">
    <header><h2><?= e($card['name'] ?: ($card['ts_code'] === '*' ? '全部' : $card['ts_code'])) ?></h2><span class="tag"><?= e($card['decay_status']) ?></span></header>
    <ul class="kv">
      <li><span>样本</span><b class="num"><?= (int) $card['sample_n'] ?></b></li>
      <li><span>胜率</span><b class="num"><?= $card['win_rate'] === null ? '—' : pct((float) $card['win_rate'] * 100, 1) ?></b></li>
      <li><span>盈亏比</span><b class="num"><?= $card['payoff'] === null ? '—' : n((float) $card['payoff'], 2) ?></b></li>
      <li><span>期望 %</span><b class="num"><?= n((float) $card['expectancy'], 2) ?></b></li>
      <li><span>回测基准</span><b class="num"><?= $card['baseline_expectancy'] === null ? '尚无' : n((float) $card['baseline_expectancy'], 2) ?></b></li>
      <li><span>仓位系数</span><b class="num"><?= n((float) $card['position_factor'], 2) ?></b></li>
    </ul>
    <?php if ((int) $card['sample_n'] < 20): ?><p class="muted">样本不足 20，仍处于冷启动。</p><?php endif; ?>
  </article>
<?php endforeach; ?>
</div>
<?php if (!$cards): ?><div class="empty">还没有已平仓的信号结果，健康统计会在模拟持仓结束或回测写出基准后出现。</div><?php endif; ?>
<h2>结果明细</h2>
<div class="table-wrap">
<table class="grid">
  <thead><tr><th>股票</th><th>入场</th><th>出场</th><th>入场价</th><th>出场价</th><th>天数</th><th>盈亏%</th><th>止损</th><th>税率</th></tr></thead>
  <tbody>
  <?php foreach ($outcomes as $row): ?>
    <tr>
      <td><?= e($row['name'] ?: $row['ts_code']) ?></td>
      <td class="num"><?= e((string) $row['entry_date']) ?></td>
      <td class="num"><?= e((string) $row['exit_date']) ?></td>
      <td class="num"><?= n((float) $row['entry_price']) ?></td>
      <td class="num"><?= n((float) $row['exit_price']) ?></td>
      <td class="num"><?= (int) $row['hold_days'] ?></td>
      <td class="num <?= cls_chg((float) $row['pnl_pct']) ?>"><?= pct((float) $row['pnl_pct'], 2, true) ?></td>
      <td><?= (int) $row['stopped'] === 1 ? '是' : '否' ?></td>
      <td class="num"><?= pct((float) $row['tax_rate'] * 100, 0) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
