<?php $s = $settings; $val = static fn (string $k, string $d = ''): string => (string) ($s->get($k, $d) ?? $d); ?>
<div class="settings-page">
  <section class="panel settings-tasks" id="settings-tasks" aria-labelledby="settings-tasks-title">
    <?php $activityPart = 'status'; require __DIR__ . '/settings_activity.php'; ?>
    <div class="settings-task-bar">
      <div class="settings-task-actions">
        <form method="post" class="inline"><input type="hidden" name="action" value="run_pipeline"><input type="hidden" name="steps" value="all"><input type="hidden" name="back" value="index.php?page=settings"><button class="btn">后台拉取并计算</button></form>
        <form method="post" class="inline"><input type="hidden" name="action" value="recalc"><input type="hidden" name="back" value="index.php?page=settings"><button class="btn ghost">仅重算指标与信号</button></form>
        <form method="post" class="inline"><input type="hidden" name="action" value="test_push"><input type="hidden" name="back" value="index.php?page=settings"><button class="btn ghost">测试飞书</button></form>
        <form method="post" class="inline" id="dingtalk-test-form"><input type="hidden" name="action" value="test_dingtalk"><input type="hidden" name="dingtalk_csrf" value="<?= e($dingTalkCsrf) ?>"><input type="hidden" name="back" value="index.php?page=settings"><button class="btn ghost">测试钉钉</button></form>
        <form method="post" class="inline"><input type="hidden" name="action" value="backup"><input type="hidden" name="back" value="index.php?page=settings"><button class="btn ghost">导出 SQL</button></form>
      </div>
      <form method="post" class="inline settings-demo"><input type="hidden" name="action" value="run_pipeline"><input type="hidden" name="steps" value="demo,factors,signals,narrative,health"><input type="hidden" name="back" value="index.php?page=settings"><button class="btn ghost">写入演示行情并计算</button></form>
    </div>
  </section>
  <form method="post" id="deepseek-test-form" hidden>
    <input type="hidden" name="action" value="test_deepseek">
    <input type="hidden" name="deepseek_csrf" value="<?= e($deepSeekCsrf) ?>">
    <input type="hidden" name="back" value="index.php?page=settings">
  </form>
  <form method="post" class="settings" id="settings-config">
    <input type="hidden" name="action" value="save_settings">
    <input type="hidden" name="dingtalk_csrf" value="<?= e($dingTalkCsrf) ?>">
    <input type="hidden" name="deepseek_csrf" value="<?= e($deepSeekCsrf) ?>">
    <input type="hidden" name="back" value="index.php?page=settings&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
    <div class="settings-columns">
      <div class="settings-column">
        <section class="panel">
          <header><h2>数据源</h2></header>
          <div class="settings-fields">
            <label class="settings-wide">来源
              <select name="settings[data.source]">
                <?php foreach (['auto' => '自动（行情用东财，有 Token 时估值走 Tushare）', 'eastmoney' => '东财', 'tushare' => 'Tushare'] as $k => $label): ?>
                  <option value="<?= e($k) ?>" <?= $val('data.source', 'auto') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label>复权
              <select name="settings[data.adjust]">
                <option value="qfq" <?= $s->quoteAdjustment() === 1 ? 'selected' : '' ?>>前复权</option>
                <option value="hfq" <?= $s->quoteAdjustment() === 2 ? 'selected' : '' ?>>后复权</option>
                <option value="raw" <?= $s->quoteAdjustment() === 0 ? 'selected' : '' ?>>不复权</option>
              </select>
            </label>
            <label>Tushare Token<input name="settings[data.tushare_token]" value="<?= e($val('data.tushare_token')) ?>" autocomplete="off"></label>
          </div>
        </section>
        <section class="panel">
          <header><h2>飞书</h2></header>
          <div class="settings-fields">
            <label class="settings-wide">Webhook<input name="settings[feishu.webhook]" value="<?= e($val('feishu.webhook')) ?>"></label>
            <label class="settings-wide">Secret<input name="settings[feishu.secret]" value="<?= e($val('feishu.secret')) ?>" autocomplete="off"></label>
          </div>
          <div class="settings-checks">
            <label class="check"><input type="checkbox" name="settings[feishu.push_executable]" <?= $s->enabled('feishu.push_executable', true) ? 'checked' : '' ?>> 可执行信号</label>
            <label class="check"><input type="checkbox" name="settings[feishu.push_observe]" <?= $s->enabled('feishu.push_observe') ? 'checked' : '' ?>> 观察信号</label>
            <label class="check"><input type="checkbox" name="settings[feishu.push_daily]" <?= $s->enabled('feishu.push_daily', true) ? 'checked' : '' ?>> 每日摘要</label>
            <label class="check"><input type="checkbox" name="settings[feishu.push_risk]" <?= $s->enabled('feishu.push_risk', true) ? 'checked' : '' ?>> 组合预警</label>
            <label class="check"><input type="checkbox" name="settings[feishu.merge]" <?= $s->enabled('feishu.merge', true) ? 'checked' : '' ?>> 合并为一条</label>
          </div>
        </section>
        <section class="panel" id="settings-dingtalk">
          <header><h2>钉钉机器人</h2></header>
          <div class="settings-fields">
            <label class="settings-wide">Webhook<input type="password" name="dingtalk[webhook]" placeholder="<?= $val('dingtalk.webhook') !== '' ? '已配置，留空保留' : '粘贴群自定义机器人 Webhook' ?>" autocomplete="new-password"></label>
            <label class="settings-wide">加签密钥<input type="password" name="dingtalk[secret]" placeholder="<?= $val('dingtalk.secret') !== '' ? '已配置，留空保留' : '钉钉安全设置中的 SEC 密钥' ?>" autocomplete="new-password"></label>
          </div>
          <div class="settings-checks">
            <?php foreach (['enabled' => '启用钉钉推送', 'push_executable' => '可执行信号', 'push_observe' => '观察信号', 'push_daily' => '每日摘要', 'push_risk' => '组合预警'] as $flag => $label): ?>
              <label class="check"><input type="checkbox" name="dingtalk[<?= e($flag) ?>]" value="1" <?= $s->enabled('dingtalk.' . $flag) ? 'checked' : '' ?>> <?= e($label) ?></label>
            <?php endforeach; ?>
            <?php if ($val('dingtalk.secret') !== ''): ?>
              <label class="check"><input type="checkbox" name="dingtalk[clear_secret]" value="1"> 清除已保存的加签密钥</label>
            <?php endif; ?>
          </div>
          <div class="settings-test-actions">
            <button class="btn ghost" type="submit" form="dingtalk-test-form">测试通知</button>
            <span class="muted">测试使用已保存配置</span>
          </div>
        </section>
        <section class="panel" id="settings-deepseek">
          <header><h2>DeepSeek 叙述</h2></header>
          <div class="settings-fields">
            <label>API Key<input type="password" name="settings[deepseek.key]" placeholder="<?= e($deepSeekKeyMask ?: '填写 DeepSeek API Key') ?>" autocomplete="new-password" aria-describedby="deepseek-key-tip"></label>
            <label>模型<input name="settings[deepseek.model]" value="<?= e($val('deepseek.model', 'deepseek-chat')) ?>"></label>
          </div>
          <p class="muted" id="deepseek-key-tip">留空保留已保存的 Key。</p>
          <div class="settings-checks">
            <label class="check"><input type="checkbox" name="settings[deepseek.enabled]" <?= $s->enabled('deepseek.enabled') ? 'checked' : '' ?>> 启用。失败时用本地模板，推送不中断</label>
            <?php if ($deepSeekKeyMask !== ''): ?>
              <label class="check"><input type="checkbox" name="clear_deepseek_key" value="1"> 清除已保存的 Key</label>
            <?php endif; ?>
          </div>
          <div class="settings-test-actions">
            <button class="btn ghost" type="submit" form="deepseek-test-form">测试接口</button>
            <span class="muted">测试使用已保存的 Key 和模型</span>
          </div>
        </section>
      </div>
      <div class="settings-column">
        <section class="panel">
          <header><h2>策略参数</h2></header>
          <div class="settings-fields settings-parameters">
            <?php
            $fields = [
                'strategy.ma_trend' => '趋势均线', 'strategy.ma_mid' => '中期均线', 'strategy.ma_pullback' => '回踩均线', 'strategy.ma_short' => '短均线',
                'strategy.rsi_low' => 'RSI 低阈值', 'strategy.rsi_high' => 'RSI 高阈值', 'strategy.atr_stop' => '止损 ATR 倍数',
                'strategy.k_weak' => '弱档区间系数', 'strategy.k_strong' => '强档区间系数', 'strategy.cooldown' => '冷却交易日',
                'strategy.quality_min' => '推送质量分门槛', 'strategy.position_cap' => '单票上限', 'strategy.position_floor' => '单票下限',
                'strategy.kelly_p' => '冷启动胜率', 'strategy.kelly_b' => '冷启动盈亏比', 'strategy.trail_dd' => '高点回撤',
                'strategy.day_dd' => '单日组合阈值', 'strategy.month_dd' => '月度组合阈值', 'strategy.vol_low' => '低波动分位', 'strategy.vol_high' => '高波动分位',
                'strategy.pb_block' => '禁止买入的 PB 分位', 'strategy.pb_bonus' => '低估加分分位',
            ];
            foreach ($fields as $key => $label): ?>
              <label><?= e($label) ?><input name="settings[<?= e($key) ?>]" value="<?= e($val($key)) ?>"></label>
            <?php endforeach; ?>
          </div>
        </section>
        <section class="panel">
          <header><h2>成本假设</h2></header>
          <div class="settings-fields settings-parameters">
            <?php foreach (['cost.commission' => '佣金', 'cost.stamp' => '印花税', 'cost.slippage' => '滑点', 'cost.impact' => '冲击', 'cost.limit_pct' => '涨跌停幅度'] as $key => $label): ?>
              <label><?= e($label) ?><input name="settings[<?= e($key) ?>]" value="<?= e($val($key)) ?>"></label>
            <?php endforeach; ?>
          </div>
        </section>
      </div>
    </div>
    <div class="settings-save" id="settings-save">
      <button class="btn" type="submit">保存配置</button>
    </div>
  </form>
  <div class="settings-records">
    <section class="panel" id="settings-stock-pool">
      <header><h2>股票池</h2></header>
      <form method="post" class="settings-stock-form">
        <input type="hidden" name="action" value="stock_save">
        <input type="hidden" name="back" value="index.php?page=settings">
        <input name="ts_code" placeholder="601398.SH">
        <input name="name" placeholder="名称">
        <select name="board_type"><option>国有大行</option><option>股份行</option><option>城商行</option><option>农商行</option></select>
        <button class="btn ghost">添加</button>
      </form>
      <form method="post" id="stock-bulk-form" class="settings-stock-bulk">
        <input type="hidden" name="action" value="stock_bulk">
        <input type="hidden" name="csrf" value="<?= e($stockPoolCsrf) ?>">
        <input type="hidden" name="back" value="index.php?page=settings&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
        <button class="btn ghost" type="submit" name="enabled" value="1">批量启用</button>
        <button class="btn ghost" type="submit" name="enabled" value="0">批量停用</button>
        <output class="muted num" data-stock-count hidden></output>
      </form>
      <div class="table-wrap">
        <table class="grid settings-stock-table">
          <thead><tr>
            <th scope="col" class="settings-stock-select">
              <input type="checkbox" id="stock-select-all" aria-label="全选股票" title="全选股票" disabled>
            </th>
            <th scope="col">代码</th><th scope="col">名称</th><th scope="col">类型</th><th scope="col">启用</th>
          </tr></thead>
          <tbody>
          <?php foreach ($stocks as $stock): if ((int) $stock['is_index'] === 1) continue; ?>
            <tr>
              <td class="settings-stock-select">
                <input type="checkbox" name="codes[]" form="stock-bulk-form" value="<?= e($stock['ts_code']) ?>" aria-label="选择 <?= e($stock['name']) ?>（<?= e($stock['ts_code']) ?>）">
              </td>
              <td class="num"><?= e($stock['ts_code']) ?></td>
              <td><?= e($stock['name']) ?></td>
              <td><?= e($stock['board_type']) ?></td>
              <td>
                <form method="post">
                  <input type="hidden" name="action" value="stock_toggle">
                  <input type="hidden" name="code" value="<?= e($stock['ts_code']) ?>">
                  <input type="hidden" name="back" value="index.php?page=settings">
                  <button class="btn ghost"><?= (int) $stock['enabled'] === 1 ? '启用' : '停用' ?></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
    <section class="panel">
      <header><h2>操作日志</h2></header>
      <?php $activityPart = 'logs'; require __DIR__ . '/settings_activity.php'; ?>
    </section>
  </div>
  <section class="panel" id="fundamentals">
    <header><h2>银行基本面</h2></header>
    <form class="form" method="post">
      <input type="hidden" name="action" value="fundamentals_save">
      <input type="hidden" name="csrf" value="<?= e($fundamentalsCsrf) ?>">
      <input type="hidden" name="back" value="index.php?page=settings&date=<?= e($asOf) ?>&scope=<?= e($scope) ?>">
      <div class="settings-fields settings-parameters">
        <label>股票<select name="code" required>
          <option value="">请选择</option>
          <?php foreach ($stocks as $stock): if ((int) $stock['is_index'] === 1) continue; ?>
            <option value="<?= e($stock['ts_code']) ?>"><?= e($stock['name'] . ' ' . $stock['ts_code']) ?></option>
          <?php endforeach; ?>
        </select></label>
        <label>实际披露日期<input type="date" name="report_date" max="<?= e(date('Y-m-d')) ?>" required></label>
        <label>ROE（%）<input type="number" name="roe" step="any"></label>
        <label>不良率（%）<input type="number" name="npl_ratio" min="0" max="100" step="any"></label>
        <label>拨备覆盖率（%）<input type="number" name="provision" min="0" step="any"></label>
        <label>净息差（%）<input type="number" name="nim" step="any"></label>
      </div>
      <p class="muted">至少填一项。同一股票和披露日再次保存时，只更新本次填写的指标。</p>
      <button class="btn ghost">保存基本面</button>
    </form>
    <div id="settings-fundamentals-data">
    <?php if ($fundamentals): ?>
      <div class="table-wrap">
        <table class="grid">
          <thead><tr><th>股票</th><th>披露日期</th><th>ROE</th><th>不良率</th><th>拨备覆盖率</th><th>净息差</th></tr></thead>
          <tbody>
          <?php foreach ($fundamentals as $item): ?>
            <tr>
              <td><?= e($item['name']) ?> <span class="muted num"><?= e($item['ts_code']) ?></span></td>
              <td class="num"><?= e($item['report_date']) ?></td>
              <?php foreach (['roe', 'npl_ratio', 'provision', 'nim'] as $field): ?>
                <td class="num"><?= pct(num_or_null($item[$field]), 2) ?></td>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
    </div>
  </section>
</div>
