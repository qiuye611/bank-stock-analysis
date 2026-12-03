<form class="panel form" method="post">
  <input type="hidden" name="action" value="run_backtest">
  <input type="hidden" name="back" value="index.php?page=backtest&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
  <div class="inline">
    <label>股票
      <select name="code">
        <option value="">范围前 8 只</option>
        <option value="scope:all">当前范围全部</option>
        <optgroup label="整个板块">
          <?php foreach ($boards as $board): ?><option value="board:<?= e($board) ?>"><?= e($board) ?>（全部）</option><?php endforeach; ?>
        </optgroup>
        <optgroup label="单只股票">
          <?php foreach ($stocks as $stock): ?><option value="<?= e($stock['ts_code']) ?>"><?= e($stock['name']) ?></option><?php endforeach; ?>
        </optgroup>
      </select>
    </label>
    <label>开始<input type="date" name="start" value="<?= e(date('Y-m-d', strtotime($completedEnd . ' -3 years'))) ?>"></label>
    <label>结束<input type="date" name="end" value="<?= e($completedEnd) ?>" max="<?= e($completedEnd) ?>"></label>
    <label>任务
      <select name="mode">
        <option value="compare">三策略对照</option>
        <option value="levels">价格带触及/守住</option>
        <option value="walk">单股参数分段</option>
      </select>
    </label>
    <button class="btn" type="submit">运行</button>
  </div>
  <p class="muted">信号在收盘确认，买单在下一交易日开盘尝试成交，未成交卖单顺延。完整的未复权行情用于校验开盘涨跌停、结算现金分红和红利税。成交计入佣金、印花税、滑点和冲击成本。</p>
</form>
<?php if ($list): ?>
  <p class="history-links">
    <?php foreach ($list as $item): ?>
      <a href="index.php?page=backtest&id=<?= (int) $item['id'] ?>&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>"><?= e($item['strategy']) ?> <?= e($item['created_at']) ?></a>
    <?php endforeach; ?>
  </p>
<?php endif; ?>
<?php
$data = $result ? json_decode((string) $result['metrics_json'], true) : null;
if (!$data) {
    echo '<div class="empty">还没有回测结果。</div>';
    return;
}
?>
<?php if (!empty($data['error'])): ?><div class="empty"><?= e($data['error']) ?></div><?php endif; ?>
<?php if (isset($data['stock_count'])): ?><p class="muted">选股范围 <?= (int) $data['stock_count'] ?> 只</p><?php endif; ?>
<?php foreach ($data['warnings'] ?? [] as $warning): ?><p class="muted"><?= e($warning) ?></p><?php endforeach; ?>
<?php if (!empty($data['strategies'])): ?>
  <div id="equity" class="chart"></div>
  <div class="table-wrap">
  <table class="grid">
    <thead><tr><th>策略</th><th>累计</th><th>年化</th><th>最大回撤</th><th>夏普</th><th>胜率</th><th>盈亏比</th><th>次数</th><th>暴露</th><th>单笔期望</th></tr></thead>
    <tbody>
    <?php foreach ($data['strategies'] as $item): $m = $item['metrics']; ?>
      <tr>
        <td><?= e($item['label']) ?></td>
        <td class="num"><?= pct($m['total_return'] * 100, 2, true) ?></td>
        <td class="num"><?= pct($m['annualized'] * 100, 2, true) ?></td>
        <td class="num"><?= pct($m['max_drawdown'] * 100, 2) ?></td>
        <td class="num"><?= n($m['sharpe'], 2) ?></td>
        <td class="num"><?= $m['win_rate'] === null ? '—' : pct($m['win_rate'] * 100, 1) ?></td>
        <td class="num"><?= $m['payoff'] === null ? '—' : n($m['payoff'], 2) ?></td>
        <td class="num"><?= (int) $m['trades'] ?></td>
        <td class="num"><?= pct($m['exposure'] * 100, 1) ?></td>
        <td class="num"><?= $m['expectancy'] === null ? '—' : n($m['expectancy'], 2) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php foreach ($data['strategies'] as $item): if (empty($item['groups'])) continue; ?>
    <h3><?= e($item['label']) ?> · 入场状态</h3>
    <div class="table-wrap">
    <table class="grid">
      <thead><tr><th>状态</th><th>次数</th><th>胜率</th><th>盈亏比</th><th>平均盈亏%</th><th>备注</th></tr></thead>
      <tbody>
      <?php foreach ($item['groups'] as $group): ?>
        <tr>
          <td><?= e($group['name']) ?></td>
          <td class="num"><?= (int) $group['trades'] ?></td>
          <td class="num"><?= pct($group['win_rate'] * 100, 1) ?></td>
          <td class="num"><?= $group['payoff'] === null ? '—' : n($group['payoff'], 2) ?></td>
          <td class="num"><?= n($group['avg_pnl'], 2) ?></td>
          <td><?= e($group['note']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php endforeach; ?>
  <p><a href="index.php?page=api&action=export&id=<?= (int) $result['id'] ?>">导出 CSV</a></p>
  <script type="application/json" id="equity-data"><?= json_encode(array_map(static function ($item) {
      return ['label' => $item['label'], 'equity' => $item['equity']];
  }, $data['strategies']), JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>
<?php if (!empty($data['summary'])): ?>
  <?php $levelNames = ['strong_support' => '强支撑', 'weak_support' => '弱支撑', 'pivot' => '分水岭', 'weak_resistance' => '弱压力', 'strong_resistance' => '强压力', 'take_profit' => '止盈', 'stop_loss' => '止损']; ?>
  <div class="table-wrap">
  <table class="grid">
    <thead><tr><th>档位</th><th>触及率</th><th>守住率</th><th>触及次数</th><th>样本数</th><th>备注</th></tr></thead>
    <tbody>
    <?php foreach ($data['summary'] as $row): ?>
      <tr>
        <td><?= e($levelNames[$row['name']] ?? $row['name']) ?></td>
        <td class="num"><?= $row['touch_rate'] === null ? '—' : pct($row['touch_rate'] * 100, 2) ?></td>
        <td class="num"><?= $row['hold_rate'] === null ? '—' : pct($row['hold_rate'] * 100, 2) ?></td>
        <td class="num"><?= (int) $row['touch'] ?></td>
        <td class="num"><?= (int) ($row['base'] ?? 0) ?></td>
        <td><?= e($row['note']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if (!empty($data['evaluation'])): ?><p class="muted">用档位生成后的下一交易日检验触及。</p><?php endif; ?>
  <p class="muted">触及后第 <?= (int) ($data['hold_days'] ?? 5) ?> 个交易日，支撑与止盈看收盘是否仍在档位或以上，压力看是否仍在档位或以下，分水岭看是否留在档位生成时所在的一侧。止损用收盘击穿触发，统计后续继续下跌的比例。</p>
<?php endif; ?>
<?php if (!empty($data['rows'])): ?>
  <p><?= e($data['note'] ?? '') ?> 切分日 <?= e((string) ($data['cut'] ?? '')) ?></p>
  <div class="table-wrap">
  <table class="grid js-table">
    <thead><tr><th>回踩均线</th><th>RSI</th><th>ATR倍数</th><th>冷却</th><th>样本内收益</th><th>样本外收益</th><th>样本外回撤</th><th>样本外次数</th></tr></thead>
    <tbody>
    <?php foreach ($data['rows'] as $row): ?>
      <tr class="<?= !empty($row['is_default']) ? 'hit' : '' ?>">
        <td class="num"><?= (int) $row['ma_pullback'] ?></td>
        <td class="num"><?= e((string) $row['rsi_low']) ?></td>
        <td class="num"><?= e((string) $row['atr_stop']) ?></td>
        <td class="num"><?= (int) $row['cooldown'] ?></td>
        <td class="num"><?= pct($row['is_return'] * 100, 1, true) ?></td>
        <td class="num"><?= pct($row['oos_return'] * 100, 1, true) ?></td>
        <td class="num"><?= pct($row['oos_dd'] * 100, 1) ?></td>
        <td class="num"><?= (int) $row['oos_trades'] ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php endif; ?>
