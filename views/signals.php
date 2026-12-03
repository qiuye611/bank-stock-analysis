<?php $tradeCandidates = array_slice($desk['candidates'], 0, 8); include __DIR__ . '/trade_candidates.php'; ?>
<form class="toolbar" method="get">
  <input type="hidden" name="page" value="signals">
  <input type="hidden" name="date" value="<?= e($asOf) ?>">
  <input type="hidden" name="scope" value="<?= e($scope) ?>">
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="搜索名称或代码">
  <select name="direction">
    <option value="">全部方向</option>
    <?php foreach (['buy' => '买入信号', 'sell' => '卖出信号', 'stop' => '止损信号'] as $k => $v): ?>
      <option value="<?= e($k) ?>" <?= $direction === $k ? 'selected' : '' ?>><?= e($v) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="grade">
    <option value="">全部等级</option>
    <?php foreach (['strong' => '强信号', 'executable' => '可执行', 'observe' => '观察'] as $k => $v): ?>
      <option value="<?= e($k) ?>" <?= $grade === $k ? 'selected' : '' ?>><?= e($v) ?></option>
    <?php endforeach; ?>
  </select>
  <label>从 <input type="date" name="from" value="<?= e($from) ?>"></label>
  <button class="btn" type="submit">筛选</button>
</form>
<div class="table-wrap">
<table class="grid register js-table">
  <thead>
    <tr>
      <?php
      $heads = [
          '股票' => '出现条件的银行和代码。点名称进入该股的K线与价格带。',
          '方向' => '买入要同时满足回踩、MACD、RSI回升和量比。卖出是触及上轨且RSI偏高、顶背离、滞涨或连续3日收在MA60下。止损是持仓后跌破入场价减ATR倍数、从高点回撤，或失去MA60。',
          '质量' => '质量分。3分及以上为强信号，2分为可执行，1分为观察。板块逆风、周线向下、北向与银行ETF同为净流出、宏观窗口或除权窗口，会把买入降为观察。',
          '触发价' => '条件成立当日的收盘价，用来标记信号出现的位置，不是下单限价。',
          '仓位' => '只对买入计算。半凯利再乘ATR和PB分位，单票不超过25%，也不低于2%。卖出和止损不给仓位。',
          '止损参考' => '强支撑下0.5倍ATR，与入场价减去止损倍数乘ATR，取两者中更低的价。这是历史结构上的参考位。',
          '共振' => '三颗星从左到右是板块、周线、日线。亮起表示该项与当前方向一致。日线在信号成立时点亮。',
          '估值分位' => '市净率在近5年样本里的位置。低于30%时买入加1分，达到70%则不产生买入。分位缺失时，买入降为观察。',
          '资金流' => '北是北向资金5日净买入，基是银行ETF 5日主力净流入。两项都为负时，买入降为观察。北向在披露调整后可能没有新数据。',
          '日期' => '这组条件成立的交易日。',
          '状态' => '待执行、已执行或已过期。展开这一行后可以手动标记。',
      ];
      foreach ($heads as $label => $help): ?>
        <th><?= e($label) ?> <button type="button" class="tip" aria-label="<?= e($label) ?>说明">?<span class="tip-box" role="tooltip"><?= e($help) ?></span></button></th>
      <?php endforeach; ?>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($rows as $row): $comp = json_arr($row['components_json']); $levels = json_arr($row['levels_json']); ?>
    <tr class="js-expand">
      <td data-label="股票"><a href="index.php?page=stock&code=<?= e($row['ts_code']) ?>&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>"><?= e($row['name']) ?><small><?= e($row['ts_code']) ?></small></a></td>
      <td data-label="方向"><span class="tag <?= e($row['direction']) ?>"><?= e(direction_label($row['direction'])) ?></span></td>
      <td class="stars" data-label="质量" title="<?= e(implode('；', json_arr($row['reasons_json']))) ?>"><?= stars($comp) ?> <span class="num"><?= (int) $row['quality_score'] ?></span></td>
      <td class="num" data-label="触发价"><?= n((float) $row['trigger_price']) ?></td>
      <td class="num" data-label="仓位"><?= $row['position_pct'] === null ? '—' : n((float) $row['position_pct'], 1) . '%' ?></td>
      <td class="num" data-label="止损参考"><?= n(num_or_null($row['stop_price'])) ?></td>
      <td data-label="共振"><?= stars($comp) ?></td>
      <td data-label="估值分位">
        <div class="bar"><span style="width:<?= e((string) max(0, min(100, (float) ($row['pb_pct'] ?? 0)))) ?>%"></span></div>
        <span class="num"><?= $row['pb_pct'] === null ? '—' : n((float) $row['pb_pct'], 1) . '%' ?></span>
      </td>
      <td class="flow" data-label="资金流">
        <span class="<?= ((float) ($row['flow_north'] ?? 0)) >= 0 ? 'up' : 'down' ?>" title="北向5日">北</span>
        <span class="<?= ((float) ($row['flow_etf'] ?? 0)) >= 0 ? 'up' : 'down' ?>" title="银行ETF 5日">基</span>
      </td>
      <td class="num" data-label="日期"><?= e($row['trade_date']) ?></td>
      <td data-label="状态"><?= e(status_label($row['status'])) ?></td>
    </tr>
    <tr class="detail">
      <td colspan="11">
        <p><?= e(implode('；', json_arr($row['reasons_json']))) ?></p>
        <?php if ($row['annotations']): ?><p class="muted"><?= e($row['annotations']) ?></p><?php endif; ?>
        <?php if ($levels): ?>
          <p class="num">强压力 <?= n(num_or_null($levels['strong_resistance'] ?? null)) ?> · 弱压力 <?= n(num_or_null($levels['weak_resistance'] ?? null)) ?> · 分水岭 <?= n(num_or_null($levels['pivot'] ?? null)) ?> · 弱支撑 <?= n(num_or_null($levels['weak_support'] ?? null)) ?> · 强支撑 <?= n(num_or_null($levels['strong_support'] ?? null)) ?></p>
        <?php endif; ?>
        <?php if ($row['narrative']): ?><p><?= e($row['narrative']) ?></p><?php endif; ?>
        <form method="post" class="inline" id="signal-<?= (int) $row['id'] ?>">
          <input type="hidden" name="action" value="signal_status">
          <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
          <input type="hidden" name="back" value="index.php?page=signals&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
          <button class="btn ghost" name="status" value="executed">标记已执行</button>
          <button class="btn ghost" name="status" value="expired">标记已过期</button>
        </form>
        <form method="post" class="inline">
          <input type="hidden" name="action" value="watch_add">
          <input type="hidden" name="code" value="<?= e($row['ts_code']) ?>">
          <input type="hidden" name="back" value="index.php?page=signals&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
          <button class="btn ghost">加入自选</button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php if (!$rows): ?><div class="empty">筛选条件下没有信号。</div><?php endif; ?>
