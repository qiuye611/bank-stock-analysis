<div class="split">
  <section class="panel">
    <header><h2>事件</h2></header>
    <ul class="timeline long">
      <?php foreach ($rows as $row): ?>
        <li>
          <b class="num"><?= e($row['event_date']) ?></b>
          <span class="tag"><?= e($row['event_type']) ?></span>
          <strong><?= e($row['title']) ?></strong>
          <p class="muted">
            <?php $fmt = static function ($v): string {
                if ($v === null || $v === '') return '—';
                return is_numeric($v) ? number_format((float) $v, 2, '.', '') : (string) $v;
            }; ?>
            实际 <?= e($fmt($row['actual_value'])) ?>
            · 预期 <?= e($fmt($row['forecast_value'])) ?>
            · 前值 <?= e($fmt($row['previous_value'])) ?>
          </p>
          <p><?= e(match ($row['event_type']) {
              'lpr' => 'LPR 窗口内，新开买入条件降为观察，避免把公布日波动当成趋势。',
              'regulation' => '监管数据发布当日，买入条件降为观察。',
              'social' => '社融数据用于对照信用周期，本身不直接改写信号方向。',
              default => '记录在案，供复盘对照，不自动生成交易方向。',
          }) ?></p>
          <form method="post" class="inline">
            <input type="hidden" name="action" value="macro_delete">
            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
            <input type="hidden" name="back" value="index.php?page=macro&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
            <button class="btn ghost">删除</button>
          </form>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if (!$rows): ?><div class="empty">还没有宏观事件。可以手动添加，或运行数据管道拉取 LPR。</div><?php endif; ?>
  </section>
  <form class="panel form" method="post">
    <header><h2>手动添加</h2></header>
    <input type="hidden" name="action" value="macro_save">
    <input type="hidden" name="back" value="index.php?page=macro&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
    <label>日期<input type="date" name="event_date" required></label>
    <label>类型
      <select name="event_type">
        <option value="lpr">LPR</option>
        <option value="mlf">MLF</option>
        <option value="social">社融</option>
        <option value="regulation">监管数据</option>
        <option value="meeting">会议</option>
        <option value="manual">其他</option>
      </select>
    </label>
    <label>标题<input name="title" required></label>
    <label>实际值<input name="actual_value"></label>
    <label>预期<input name="forecast_value"></label>
    <label>前值<input name="previous_value"></label>
    <label>备注<input name="note"></label>
    <button class="btn" type="submit">保存</button>
    <p class="muted">LPR 公布前后 1 个交易日、监管数据发布当日，买入信号降为观察。</p>
  </form>
</div>
