<section class="trade-overview">
  <div class="trade-heading"><div><h2>交易清单</h2><p class="muted">先检查实际持仓，再跟踪接近买点的股票。</p></div><a class="btn" href="index.php?page=trading">打开交易清单</a></div>
  <?php include __DIR__ . '/trade_positions.php'; ?>
  <?php $tradeCandidates = array_slice($desk['candidates'], 0, 5); include __DIR__ . '/trade_candidates.php'; ?>
</section>
