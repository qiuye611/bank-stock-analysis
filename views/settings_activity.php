<?php if ($activityPart === 'all'): ?><div class="settings-page"><section id="settings-tasks"><?php endif; ?>
<?php if ($activityPart !== 'logs'): ?>
  <header>
    <h2 id="settings-tasks-title">手动任务</h2>
    <?php if ($status): ?>
      <p class="settings-status" data-state="<?= e($status['state'] ?? '') ?>">
        管道状态：<?= e($status['state'] ?? '') ?> · <span class="num"><?= e($status['at'] ?? '') ?></span>
      </p>
    <?php endif; ?>
  </header>
<?php endif; ?>
<?php if ($activityPart === 'all'): ?></section><?php endif; ?>
<?php if ($activityPart !== 'status'): ?>
  <ul class="timeline settings-logs" id="settings-logs">
    <?php foreach ($logs as $log): ?>
      <li>
        <b class="num"><?= e($log['created_at']) ?></b>
        <span><?= e($log['category']) ?>/<?= e($log['action']) ?> · <span data-result="<?= e($log['result']) ?>"><?= e($log['result']) ?></span></span>
        <span class="muted"><?= e($log['detail']) ?></span>
      </li>
    <?php endforeach; ?>
  </ul>
<?php endif; ?>
<?php if ($activityPart === 'all'): ?></div><?php endif; ?>
