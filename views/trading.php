<?php
$stockOptions = static function (string $selected = '') use ($desk): void {
    foreach ($desk['symbols'] as $s) {
        echo '<option value="' . e($s['ts_code']) . '"' . ($s['ts_code'] === $selected ? ' selected' : '') . '>' . e($s['name'] . ' ' . $s['ts_code']) . '</option>';
    }
};
$events = array_values(array_filter($desk['events'], static fn (array $event): bool => $code === '' || $event['ts_code'] === null || $event['ts_code'] === $code));
?>
<div class="trade-heading">
  <p class="muted">行情截至 <?= e($desk['session'] ?? '待同步') ?> · 持仓及事件日期 <?= e($date) ?></p>
  <div class="inline"><a class="btn" href="#trade-fill">录入成交</a><a class="btn ghost" href="#trade-reports">财报提醒</a></div>
</div>
<?php include __DIR__ . '/trade_positions.php'; ?>

<form class="trade-heading panel" method="get">
  <input type="hidden" name="page" value="trading"><input type="hidden" name="date" value="<?= e($date) ?>">
  <label>跟踪股票 <select name="code"><option value="">全部银行股</option><?php $stockOptions($code); ?></select></label>
  <button class="btn ghost">查看买点</button>
</form>
<?php $tradeCandidates = $desk['candidates']; include __DIR__ . '/trade_candidates.php'; ?>

<section class="panel trade-panel" id="trade-plan">
  <header><h2>交易计划</h2><span class="muted">未复权价格 · 手动执行</span></header>
  <?php if ($candidate && $canPlan): ?>
    <p><strong><?= e($candidate['name'] . ' · ' . \Bank\Trading\Setups::LABELS[$candidate['setup']]) ?></strong>　入场 <?= n($candidate['low']) ?>–<?= n($candidate['high']) ?>　失效 <?= n($candidate['stop']) ?></p>
    <?php if ($candidate['event']['blocks'] ?? false): ?><p class="muted"><?= e($candidate['event']['title']) ?>临近，计划可保存，开仓或加仓暂缓。</p><?php endif; ?>
    <form class="form" method="post">
      <input type="hidden" name="action" value="trade_plan"><input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="code" value="<?= e($candidate['ts_code']) ?>"><input type="hidden" name="setup" value="<?= e($candidate['setup']) ?>">
      <input type="hidden" name="snapshot_date" value="<?= e($candidate['session']) ?>">
      <div class="trade-fields">
        <label>账户总资产（元）<input name="equity" type="number" min="1" step="0.01" required></label>
        <label>可用现金（元）<input name="cash" type="number" min="0" step="0.01" required></label>
        <label>本计划亏损预算（元）<input name="risk_budget" type="number" min="1" step="0.01" required></label>
        <label>单股仓位上限（%）<input name="stock_cap" type="number" min="0.1" max="100" step="0.1" value="10" required></label>
        <label>银行板块仓位上限（%）<input name="sector_cap" type="number" min="0.1" max="100" step="0.1" value="30" required></label>
        <label>第一档止盈（%）<input name="target_first" type="number" min="0.1" max="100" step="0.1" value="8" required></label>
        <label>第二档止盈（%）<input name="target_second" type="number" min="0.1" max="100" step="0.1" value="15" required></label>
      </div>
      <p class="muted">按计划最高价和失效价测算股数与亏损，结合实际持仓计算剩余仓位。止盈比例可编辑。</p>
      <button class="btn">计算并保存计划</button>
    </form>
  <?php elseif ($candidate): ?>
    <p class="empty">这是历史候选。切回最近交易日后可生成计划。</p>
  <?php else: ?>
    <p class="muted">从买点跟踪点「准备计划」，即可带入该形态的价区。</p>
  <?php endif; ?>

  <?php if ($desk['plans']): ?>
    <div class="table-wrap">
      <table class="grid trade-table"><thead><tr><th>计划</th><th>等待条件与状态</th><th>入场 / 失效</th><th>计划股数</th><th>亏损测算</th><th>操作</th></tr></thead>
      <tbody>
      <?php foreach ($desk['plans'] as $plan): ?>
        <tr>
          <td><?= e($plan['name']) ?><small><?= e(\Bank\Trading\Setups::LABELS[$plan['setup']]) ?> · <?= e($plan['snapshot_date']) ?></small></td>
          <td><?= e($plan['decision']) ?><small><?= e($plan['criteria']) ?></small></td>
          <td class="num"><?= n((float) $plan['entry_low']) ?>–<?= n((float) $plan['entry_high']) ?><small>失效 <?= n((float) $plan['stop_price']) ?></small></td>
          <td class="num">试探 <?= (int) $plan['trial_shares'] ?> 股<small>确认后可加 <?= (int) $plan['max_shares'] - (int) $plan['trial_shares'] ?> 股</small><small>止盈 <?= n((float) $plan['target_first']) ?> / <?= n((float) $plan['target_second']) ?></small><?php if ($plan['filled_shares']): ?><small>已买 <?= (int) $plan['filled_shares'] ?> 股<?= $plan['above_price'] ? ' · 有成交超出计划价' : '' ?></small><?php endif; ?></td>
          <td class="num">¥<?= n((float) $plan['risk_budget']) ?></td>
          <td><div class="inline"><a class="btn ghost" href="<?= e('index.php?' . http_build_query(['page' => 'trading', 'code' => $plan['ts_code'], 'plan' => $plan['id']]) . '#trade-fill') ?>">录入成交</a>
            <?php if ($plan['status'] === 'tracking'): ?><form method="post"><input type="hidden" name="action" value="trade_end"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="plan_id" value="<?= (int) $plan['id'] ?>"><button class="btn ghost">结束跟踪</button></form><?php endif; ?>
          </div></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table>
    </div>
  <?php endif; ?>
</section>

<div class="trade-columns">
  <section class="panel trade-panel" id="trade-fill">
    <header><h2>录入已成交记录</h2></header>
    <form class="form" method="post">
      <input type="hidden" name="action" value="trade_fill"><input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="request_key" value="<?= e(bin2hex(random_bytes(16))) ?>">
      <div class="trade-fields">
        <label>股票<select name="code" required><option value="">请选择</option><?php $stockOptions($code); ?></select></label>
        <label>成交日期<input name="trade_date" type="date" value="<?= e($date) ?>" max="<?= e(date('Y-m-d')) ?>" required></label>
        <label>方向<select name="side"><option value="buy">买入</option><option value="sell">卖出</option></select></label>
        <label>成交股数<input name="shares" type="number" min="1" step="1" required></label>
        <label>成交价（元）<input name="price" type="number" min="0.01" step="0.01" required></label>
        <label>实际费用（元）<input name="fees" type="number" min="0" step="0.01" required></label>
        <label>关联计划<select name="plan_id"><option value="0">无</option><?php foreach ($desk['plans'] as $plan): ?><option value="<?= (int) $plan['id'] ?>" <?= $selectedPlan === (int) $plan['id'] ? 'selected' : '' ?>><?= e($plan['name'] . ' · ' . \Bank\Trading\Setups::LABELS[$plan['setup']] . ' · ' . $plan['snapshot_date']) ?></option><?php endforeach; ?></select></label>
        <label>备注<input name="note" maxlength="200" placeholder="入场、减仓或退出原因"></label>
      </div>
      <button class="btn">保存成交</button>
    </form>
  </section>

  <section class="panel trade-panel" id="trade-reports">
    <header><h2>事件提醒</h2></header>
    <?php if (!$events): ?><p class="muted">当前范围暂无未来两周的已录入事件。</p><?php endif; ?>
    <ul class="timeline">
      <?php foreach (array_slice($events, 0, 12) as $event): ?>
        <li><b><?= e($event['event_date']) ?></b><span><?= e($event['title']) ?><?= $event['ts_code'] ? ' · ' . e($event['ts_code']) : '' ?></span>
            <small><?= $event['estimated'] ? '约 ' : '' ?><?= (int) $event['days'] ?> 个交易日 · <?= $event['confirmed'] ? '已确认' : '待核实' ?><?= $event['source'] ? ' · ' . e($event['source']) : '' ?></small></li>
      <?php endforeach; ?>
    </ul>
    <details><summary>录入财报披露日</summary>
    <form class="form" method="post">
      <input type="hidden" name="action" value="trade_report"><input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <div class="trade-fields">
        <label>股票<select name="code" required><option value="">请选择</option><?php $stockOptions($code); ?></select></label>
        <label>披露日期<input type="date" name="event_date" required></label>
        <label>财报名称<input name="title" maxlength="100" required></label>
        <label>公告来源<input name="source" maxlength="180" required></label>
      </div>
      <label class="inline"><input type="checkbox" name="confirmed" value="1">已核对公告</label>
      <button class="btn">保存提醒</button>
    </form></details>
  </section>
</div>

<section class="panel trade-panel">
  <header><h2>近期实际成交</h2><span class="muted">已实现净盈亏 ¥<?= n((float) $desk['book']['realized']) ?></span></header>
  <?php if (!$desk['book']['history']): ?><p class="empty">暂无成交记录。</p><?php else: ?>
  <div class="table-wrap"><table class="grid trade-table"><thead><tr><th>日期</th><th>股票</th><th>方向</th><th>股数 / 价格</th><th>费用</th><th>已实现盈亏</th><th>备注</th></tr></thead><tbody>
    <?php foreach (array_slice($desk['book']['history'], 0, 30) as $fill): ?><tr>
      <td><?= e($fill['trade_date']) ?></td><td><?= e($fill['name']) ?></td><td><?= $fill['side'] === 'buy' ? '买入' : '卖出' ?></td>
      <td class="num"><?= (int) $fill['shares'] ?> / <?= n((float) $fill['price']) ?></td><td class="num"><?= n((float) $fill['fees']) ?></td>
      <td class="num"><?= n($fill['pnl']) ?></td><td><?= e($fill['note']) ?></td>
    </tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
</section>
