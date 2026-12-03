<?php
$summaryText = '';
$summarySource = 'template';
if (!empty($summary['content_json'])) {
    $decoded = json_decode((string) $summary['content_json'], true);
    $summaryText = is_array($decoded) ? (string) ($decoded['summary'] ?? '') : '';
    $summarySource = (string) ($summary['source'] ?? 'template');
}
?>
<?php include __DIR__ . '/trade_overview.php'; ?>
<?php if ((int) $quoteCount === 0): ?>
  <div class="empty">还没有行情。打开设置页，先「拉取数据」，或在项目目录运行 <code>php cli/pipeline.php</code>。</div>
<?php endif; ?>
<div class="split">
  <section class="panel">
    <header><h2>当日信号</h2><span class="muted">按质量分</span></header>
    <?php if (!$signals): ?>
      <div class="empty">这一天没有留下可记录的条件触发。银行股信号本来就稀疏。</div>
    <?php else: ?>
    <div class="table-wrap">
      <table class="grid register">
        <thead>
          <tr><th>股票</th><th>方向</th><th>质量</th><th>触发价</th><th>仓位参考</th><th>止损参考</th><th>条件</th></tr>
        </thead>
        <tbody>
        <?php foreach ($signals as $signal): ?>
          <tr>
            <td data-label="股票"><a href="index.php?page=stock&code=<?= e($signal['ts_code']) ?>&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>"><?= e($signal['name']) ?><small><?= e($signal['ts_code']) ?></small></a></td>
            <td data-label="方向"><span class="tag <?= e($signal['direction']) ?>"><?= e(direction_label($signal['direction'])) ?></span></td>
            <td data-label="质量"><?= e(grade_label($signal['grade'], (int) $signal['quality_score'])) ?></td>
            <td class="num" data-label="触发价"><?= n((float) $signal['trigger_price']) ?></td>
            <td class="num" data-label="仓位参考"><?= $signal['position_pct'] === null ? '—' : n((float) $signal['position_pct'], 1) . '%' ?></td>
            <td class="num" data-label="止损参考"><?= n(num_or_null($signal['stop_price'])) ?></td>
            <td data-label="条件"><?= e(implode('；', array_slice(json_arr($signal['reasons_json']), 0, 3))) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </section>
  <aside class="stack">
    <section class="panel">
      <header><h2>板块状态</h2></header>
      <?php if (!$sector): ?>
        <div class="empty">尚未计算板块状态。</div>
      <?php else: ?>
        <p class="regime <?= e($sector['regime']) ?>"><?= e(regime_label($sector['regime'])) ?></p>
        <ul class="kv">
          <li><span>指数收盘</span><b class="num"><?= n((float) $sector['close'], 2) ?></b></li>
          <li><span>MA120</span><b><?= (float) $sector['close'] > (float) $sector['ma120'] ? '上方' : '下方' ?></b></li>
          <li><span>MA60 斜率</span><b class="num"><?= pct(((float) $sector['ma60_slope']) * 100, 2, true) ?></b></li>
          <li><span>60日涨跌</span><b class="num <?= cls_chg(((float) $sector['ret_60d']) * 100) ?>"><?= $sector['ret_60d'] === null ? '—' : pct((float) $sector['ret_60d'] * 100, 2, true) ?></b></li>
        </ul>
      <?php endif; ?>
    </section>
    <section class="panel">
      <header><h2>未来 7 日事件</h2></header>
      <?php if (!$events): ?><div class="empty">没有即将到来的宏观事件。</div><?php endif; ?>
      <ul class="timeline">
        <?php foreach ($events as $event): ?>
          <li>
            <b><?= e($event['event_date']) ?></b>
            <span><?= e($event['title']) ?></span>
            <?php if ($event['actual_value'] !== null && $event['actual_value'] !== ''): ?><small>实际 <?= e($event['actual_value']) ?></small><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php if (!empty($risk['detail'])): ?>
      <section class="panel warn"><header><h2>组合风控</h2></header><p><?= e($risk['detail']) ?></p></section>
    <?php endif; ?>
  </aside>
</div>
<section class="stats">
  <article class="stat"><span>可执行信号</span><strong><?= (int) $executable ?></strong></article>
  <article class="stat"><span>观察信号</span><strong><?= (int) $observe ?></strong></article>
  <article class="stat"><span>策略模拟持仓</span><strong><?= (int) $open ?></strong></article>
  <article class="stat"><span>策略模拟组合当日</span><strong class="<?= cls_chg($day === null ? null : $day * 100) ?>"><?= $day === null ? '—' : pct($day * 100, 2, true) ?></strong></article>
</section>
<?php if ($summaryText !== ''): ?>
  <section class="panel summary">
    <header><h2>每日摘要</h2><span class="muted"><?= $summarySource === 'deepseek' ? 'AI 生成，仅供参考' : '本地模板' ?></span></header>
    <p><?= e($summaryText) ?></p>
  </section>
<?php endif; ?>
