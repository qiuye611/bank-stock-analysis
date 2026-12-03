<div class="split">
  <section class="panel">
    <header>
      <h2>分红日历</h2>
      <form method="get" class="inline">
        <input type="hidden" name="page" value="dividend">
        <input type="hidden" name="date" value="<?= e($asOf) ?>">
        <input type="hidden" name="scope" value="<?= e($scope) ?>">
        <input type="month" name="month" value="<?= e($month) ?>">
        <button class="btn ghost">查看</button>
      </form>
    </header>
    <div class="table-wrap">
    <table class="grid">
      <thead><tr><th>股票</th><th>登记日</th><th>除权日</th><th>每股分红</th><th>发放日</th><th>窗口</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $row):
        $near = $row['ex_date'] && abs((strtotime((string) $row['ex_date']) - strtotime($asOf)) / 86400) <= 5;
      ?>
        <tr class="<?= $near ? 'hit' : '' ?>">
          <td><?= e($row['name']) ?><small><?= e($row['ts_code']) ?></small></td>
          <td class="num"><?= e((string) $row['record_date']) ?></td>
          <td class="num"><?= e((string) $row['ex_date']) ?></td>
          <td class="num"><?= n(num_or_null($row['dps']), 4) ?></td>
          <td class="num"><?= e((string) $row['pay_date']) ?></td>
          <td><?= $near ? '除权窗口，买入信号降级' : e((string) $row['source']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php if (!$rows): ?><div class="empty">这个月没有分红记录。</div><?php endif; ?>
    <form class="form compact" method="post">
      <h3>补录</h3>
      <input type="hidden" name="action" value="dividend_save">
      <input type="hidden" name="back" value="index.php?page=dividend&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>&month=<?= e($month) ?>">
      <select name="code"><?php foreach ($stocks as $stock): ?><option value="<?= e($stock['ts_code']) ?>"><?= e($stock['name']) ?></option><?php endforeach; ?></select>
      <input type="date" name="record_date" placeholder="登记日">
      <input type="date" name="ex_date" required>
      <input type="date" name="pay_date">
      <input name="dps" placeholder="每股分红" inputmode="decimal">
      <button class="btn" type="submit">保存</button>
    </form>
  </section>
  <form class="panel form" method="get" id="tax-form">
    <header><h2>红利税测算</h2></header>
    <input type="hidden" name="page" value="dividend">
    <input type="hidden" name="date" value="<?= e($asOf) ?>">
    <input type="hidden" name="scope" value="<?= e($scope) ?>">
    <input type="hidden" name="month" value="<?= e($month) ?>">
    <input type="hidden" name="calc" value="1">
    <label>股票
      <select name="code">
        <?php foreach ($stocks as $stock): ?>
          <option value="<?= e($stock['ts_code']) ?>" <?= (($calc['code'] ?? '') === $stock['ts_code']) ? 'selected' : '' ?>><?= e($stock['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>持股天数<input name="days" value="<?= e((string) ($calc['holding_days'] ?? 25)) ?>"></label>
    <label>每股分红<input name="dps" value="<?= e((string) ($calc['dps'] ?? '0.30')) ?>"></label>
    <label>持股数量<input name="shares" value="<?= e((string) ($calc['shares'] ?? 10000)) ?>"></label>
    <label>除权前价格<input name="price" value="<?= e((string) ($calc['price'] ?? '')) ?>" placeholder="留空用最新收盘"></label>
    <button class="btn" type="submit">计算</button>
    <?php if ($calc): ?>
      <ul class="kv">
        <li><span>适用税率</span><b><?= e($calc['rate_label']) ?></b></li>
        <li><span>税前股息</span><b class="num"><?= n((float) $calc['gross'], 2) ?></b></li>
        <li><span>税后股息</span><b class="num"><?= n((float) $calc['net'], 2) ?></b></li>
        <li><span>盈亏平衡填权幅度</span><b class="num"><?= n((float) $calc['breakeven'], 2) ?>%</b></li>
      </ul>
      <p><?= e($calc['advice']) ?></p>
    <?php endif; ?>
    <p class="muted">不足 1 个月 20%，1 个月至 1 年 10%，超过 1 年免税。25 天按不足 1 个月计税。</p>
  </form>
</div>
