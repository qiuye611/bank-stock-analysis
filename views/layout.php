<?php
/** @var string $content */
/** @var string $title */
/** @var string $page */
/** @var string $asOf */
/** @var string $scope */
/** @var array|null $flash */
/** @var string $driver */
/** @var int $quoteCount */
$nav = [
    'dashboard' => ['概览', '仪表盘'],
    'trading' => ['交易清单', '计划与成交'],
    'signals' => ['信号', '条件触发'],
    'tape' => ['盯盘', '一只实时'],
    'stock' => ['个股', 'K线与价格带'],
    'levels' => ['价格带', '七级参考'],
    'watchlist' => ['自选', '跟踪列表'],
    'macro' => ['宏观', '事件日历'],
    'dividend' => ['分红', '税负测算'],
    'backtest' => ['回测', '分状态对照'],
    'health' => ['健康', '滚动衰减'],
    'settings' => ['设置', '数据与参数'],
];
$qbase = ['date' => $asOf, 'scope' => $scope];
$href = static function (string $target, array $extra = []) use ($qbase): string {
    return 'index.php?' . http_build_query(array_merge($qbase, ['page' => $target], $extra));
};
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · 银行股波段研究</title>
<meta name="description" content="银行股波段条件的研究记录，价格带与信号由本地规则计算，不构成投资建议。">
<link rel="stylesheet" href="assets/app.css?v=20261203-3">
<?php if ($page === 'settings'): ?>
<link rel="stylesheet" href="assets/settings.css?v=3">
<?php endif; ?>
</head>
<body>
<div class="shell">
<aside class="side" id="site-sidebar">
  <div class="brand">
    <strong>银行波段研究</strong>
    <span>条件触发，可复现</span>
  </div>
  <nav>
    <?php foreach ($nav as $key => $item): ?>
      <a class="<?= $page === $key ? 'active' : '' ?>" href="<?= e($href($key)) ?>"<?= $page === $key ? ' aria-current="page"' : '' ?>>
        <svg class="ui-icon" aria-hidden="true"><use href="assets/lucide.svg?v=2#<?= e($key) ?>"></use></svg>
        <b><?= e($item[0]) ?></b>
        <small><?= e($item[1]) ?></small>
      </a>
    <?php endforeach; ?>
  </nav>
  <div class="side-foot">本地库 <?= e($driver) ?> · 行情 <?= (int) $quoteCount ?> 行</div>
</aside>
<div class="main">
  <header class="top">
    <div>
      <h1><?= e($title) ?></h1>
      <p class="muted">研究记录，不构成投资建议</p>
    </div>
    <form class="filters" method="get">
      <input type="hidden" name="page" value="<?= e($page) ?>">
      <?php if (!empty($_GET['code'])): ?><input type="hidden" name="code" value="<?= e((string) $_GET['code']) ?>"><?php endif; ?>
      <label>日期<input type="date" name="date" value="<?= e($asOf) ?>"></label>
      <label>范围
        <select name="scope">
          <?php foreach (['all' => '全部银行', 'watch' => '自选', 'board:国有大行' => '国有大行', 'board:股份行' => '股份行', 'board:城商行' => '城商行', 'board:农商行' => '农商行'] as $val => $label): ?>
            <option value="<?= e($val) ?>" <?= $scope === $val ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <button class="btn ghost menu-btn" type="button" id="nav-toggle" aria-controls="site-sidebar">
        <svg class="ui-icon menu-icon-close" aria-hidden="true"><use href="assets/lucide.svg?v=2#menu-close"></use></svg>
        <svg class="ui-icon menu-icon-open" aria-hidden="true"><use href="assets/lucide.svg?v=2#menu-open"></use></svg>
        目录
      </button>
      <button class="btn" type="submit">应用</button>
    </form>
  </header>
  <?php if ($flash): ?>
    <div class="flash <?= e($flash['type'] ?? 'ok') ?>"><?= e($flash['message'] ?? '') ?></div>
  <?php endif; ?>
  <div class="content"><?= $content ?></div>
  <footer class="disclaimer">价格带基于历史波动结构给出参考区间，不预测未来。所有数值由本地规则计算。据此操作风险自负。</footer>
</div>
</div>
<nav class="tabbar">
  <a class="<?= $page === 'dashboard' ? 'active' : '' ?>" href="<?= e($href('dashboard')) ?>">概览</a>
  <a class="<?= $page === 'signals' ? 'active' : '' ?>" href="<?= e($href('signals')) ?>">信号</a>
  <a class="<?= $page === 'stock' ? 'active' : '' ?>" href="<?= e($href('stock')) ?>">个股</a>
  <a class="<?= $page === 'trading' ? 'active' : '' ?>" href="<?= e($href('trading')) ?>">交易</a>
  <a href="<?= e($href('settings')) ?>">更多</a>
</nav>
<script src="assets/app.js?v=3"></script>
<?php if ($page === 'tape'): ?>
<script src="assets/tape.js?v=1"></script>
<?php endif; ?>
<?php if ($page === 'settings'): ?>
<script src="assets/stock-pool.js?v=2"></script>
<script src="assets/settings.js?v=1"></script>
<?php endif; ?>
</body>
</html>
