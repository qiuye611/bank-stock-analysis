<?php
declare(strict_types=1);

namespace Bank\Web;

use Bank\Ai\Narrator;
use Bank\Backtest\Runner;
use Bank\Data\Pipeline;
use Bank\Db;
use Bank\Health\Monitor;
use Bank\Indicators\Ta;
use Bank\Push\DingTalk;
use Bank\Push\Feishu;
use Bank\Risk\Tax;
use Bank\Settings;
use Bank\SqlBackup;
use Bank\Tape\Watcher;
use Bank\Trading\Desk;
use Bank\Trading\Ledger;
use Bank\Trading\Setups;
use Bank\Universe;

final class Controller
{
    private const BOARDS = ['国有大行', '股份行', '城商行', '农商行'];

    private Db $db;
    private Settings $settings;
    private string $asOf = '';
    private string $scope = 'all';

    public function __construct()
    {
        $this->db = app_db();
        $this->settings = app_settings();
    }

    public function dispatch(): void
    {
        $this->asOf = $this->resolveDate();
        $this->scope = $this->resolveScope();
        $page = (string) ($_GET['page'] ?? 'dashboard');
        if ($page === 'api') {
            $this->api((string) ($_GET['action'] ?? ''));
            return;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $this->post((string) ($_POST['action'] ?? ''));
            return;
        }
        $map = [
            'dashboard' => 'dashboard',
            'trading' => 'trading',
            'signals' => 'signals',
            'tape' => 'tape',
            'stock' => 'stock',
            'levels' => 'levels',
            'watchlist' => 'watchlist',
            'macro' => 'macro',
            'dividend' => 'dividend',
            'backtest' => 'backtest',
            'health' => 'health',
            'settings' => 'settings',
        ];
        $method = $map[$page] ?? 'dashboard';
        $this->{$method}();
    }

    private function dashboard(): void
    {
        $codes = $this->codes();
        $watched = array_column($this->db->all('SELECT ts_code FROM watchlist'), 'ts_code');
        $focus = $watched ? array_values(array_intersect($codes, $watched)) : $codes;
        $desk = (new Desk($this->db, $this->settings))->snapshot($this->tradingDate(), $focus);
        $in = $this->inClause($codes);
        $executable = 0;
        $observe = 0;
        $signals = [];
        if ($codes) {
            $executable = (int) $this->db->value(
                "SELECT COUNT(*) FROM signals WHERE trade_date = :d AND grade IN ('strong','executable') AND ts_code IN ($in)",
                ['d' => $this->asOf]
            );
            $observe = (int) $this->db->value(
                "SELECT COUNT(*) FROM signals WHERE trade_date = :d AND grade = 'observe' AND ts_code IN ($in)",
                ['d' => $this->asOf]
            );
            $signals = $this->db->all(
                "SELECT s.*, st.name, st.board_type FROM signals s JOIN stocks st ON st.ts_code = s.ts_code
                 WHERE s.trade_date = :d AND s.ts_code IN ($in)
                 ORDER BY s.quality_score DESC, s.ts_code",
                ['d' => $this->asOf]
            );
        }
        $open = (int) $this->db->value("SELECT COUNT(*) FROM positions WHERE status = 'open'");
        $sector = $this->db->one('SELECT * FROM sector_status WHERE trade_date <= :d ORDER BY trade_date DESC LIMIT 1', ['d' => $this->asOf]);
        $events = $this->db->all(
            'SELECT * FROM macro_events WHERE event_date BETWEEN :a AND :b ORDER BY event_date LIMIT 8',
            ['a' => $this->asOf, 'b' => date('Y-m-d', strtotime($this->asOf . ' +7 days'))]
        );
        $summary = $this->db->one(
            "SELECT content_json, source FROM deepseek_narratives WHERE kind = 'daily' AND trade_date = :d",
            ['d' => $this->asOf]
        );
        $risk = $this->db->one(
            "SELECT detail FROM operation_logs WHERE category = 'risk' AND created_at >= :d ORDER BY id DESC LIMIT 1",
            ['d' => $this->asOf . ' 00:00:00']
        );
        $day = $this->portfolioDay();
        $this->render('dashboard', [
            'title' => '今日概览',
            'executable' => $executable,
            'observe' => $observe,
            'open' => $open,
            'day' => $day,
            'signals' => $signals,
            'sector' => $sector,
            'events' => $events,
            'summary' => $summary,
            'risk' => $risk,
            'desk' => $desk,
        ]);
    }

    private function tape(): void
    {
        $code = $this->code((string) ($_GET['code'] ?? ''));
        if ($code === '') {
            $code = '601398.SH';
        }
        $stocks = $this->db->all("SELECT ts_code, name FROM stocks WHERE enabled = 1 AND is_index = 0 ORDER BY sort_order, ts_code");
        $known = array_column($stocks, 'ts_code');
        if (!in_array($code, $known, true) && $known) {
            $code = (string) $known[0];
        }
        $snap = (new Watcher($this->db))->poll($code, 500000, 0.3, false, false);
        $this->render('tape', [
            'title' => '盯盘',
            'code' => $code,
            'stocks' => $stocks,
            'snap' => $snap,
        ]);
    }

    private function tapeReset(): void
    {
        $code = $this->code((string) ($_POST['code'] ?? ''));
        if ($code === '') {
            flash_set('没有指定股票', 'err');
            return;
        }
        $this->db->exec('DELETE FROM tape_fills WHERE ts_code = :c', ['c' => $code]);
        $this->db->exec('DELETE FROM tape_state WHERE ts_code = :c', ['c' => $code]);
        flash_set('已清空这只股票的模拟盯盘');
    }

    private function signals(): void
    {
        $direction = (string) ($_GET['direction'] ?? '');
        $grade = (string) ($_GET['grade'] ?? '');
        $from = (string) ($_GET['from'] ?? date('Y-m-d', strtotime($this->asOf . ' -120 days')));
        $q = trim((string) ($_GET['q'] ?? ''));
        $codes = $this->codes();
        $rows = [];
        if ($codes) {
            $sql = "SELECT s.*, st.name FROM signals s JOIN stocks st ON st.ts_code = s.ts_code
                    WHERE s.trade_date BETWEEN :f AND :t AND s.ts_code IN (" . $this->inClause($codes) . ")";
            $params = ['f' => $from, 't' => $this->asOf];
            if (in_array($direction, ['buy', 'sell', 'stop'], true)) {
                $sql .= ' AND s.direction = :dir';
                $params['dir'] = $direction;
            }
            if (in_array($grade, ['strong', 'executable', 'observe'], true)) {
                $sql .= ' AND s.grade = :g';
                $params['g'] = $grade;
            }
            if ($q !== '') {
                $sql .= ' AND (st.name LIKE :q OR s.ts_code LIKE :q)';
                $params['q'] = '%' . $q . '%';
            }
            $sql .= ' ORDER BY s.trade_date DESC, s.quality_score DESC';
            $rows = $this->db->all($sql, $params);
        }
        $desk = (new Desk($this->db, $this->settings))->snapshot($this->tradingDate(), $codes);
        $this->render('signals', compact('rows', 'direction', 'grade', 'from', 'q', 'desk') + ['title' => '信号']);
    }

    private function tradingDate(): string
    {
        $requested = (string) ($_GET['date'] ?? date('Y-m-d'));
        return Ledger::validDate($requested) ? min($requested, date('Y-m-d')) : date('Y-m-d');
    }

    private function trading(): void
    {
        $code = $this->code((string) ($_GET['code'] ?? ''));
        $setup = (string) ($_GET['setup'] ?? '');
        $date = $this->tradingDate();
        $codes = $code === '' ? $this->codes() : [$code];
        $desk = (new Desk($this->db, $this->settings))->snapshot($date, $codes);
        $candidate = null;
        foreach ($desk['candidates'] as $row) {
            if ($row['ts_code'] === $code && ($setup === '' || $row['setup'] === $setup) && $row['state'] !== 'failed') {
                $candidate = $row;
                break;
            }
        }
        $csrf = $_SESSION['trade_csrf'] ??= bin2hex(random_bytes(24));
        $selectedPlan = max(0, (int) ($_GET['plan'] ?? 0));
        $liveSession = (new Setups($this->db))->session(date('Y-m-d'));
        $canPlan = $desk['session'] === $liveSession;
        $this->render('trading', compact('desk', 'candidate', 'code', 'date', 'csrf', 'selectedPlan', 'canPlan') + ['title' => '交易清单']);
    }

    private function stock(): void
    {
        $code = $this->code((string) ($_GET['code'] ?? ''));
        if ($code === '') {
            $codes = $this->codes();
            $rows = [];
            if ($codes) {
                $rows = $this->db->all(
                    "SELECT st.*, q.close, q.pct_chg, q.trade_date, s.direction, s.grade, s.quality_score
                     FROM stocks st
                     LEFT JOIN daily_quotes q ON q.ts_code = st.ts_code AND q.trade_date = (
                        SELECT MAX(trade_date) FROM daily_quotes WHERE ts_code = st.ts_code AND trade_date <= :d
                     )
                     LEFT JOIN signals s ON s.id = (
                        SELECT id FROM signals WHERE ts_code = st.ts_code AND trade_date = q.trade_date
                        ORDER BY quality_score DESC LIMIT 1
                     )
                     WHERE st.ts_code IN (" . $this->inClause($codes) . ")
                     ORDER BY st.sort_order",
                    ['d' => $this->asOf]
                );
            }
            $this->render('stock_list', ['title' => '个股', 'rows' => $rows]);
            return;
        }
        $stock = $this->db->one('SELECT * FROM stocks WHERE ts_code = :c', ['c' => $code]);
        if (!$stock) {
            $this->render('stock_list', ['title' => '个股', 'rows' => []]);
            return;
        }
        $quote = $this->db->one('SELECT * FROM daily_quotes WHERE ts_code = :c AND trade_date <= :d ORDER BY trade_date DESC LIMIT 1', ['c' => $code, 'd' => $this->asOf]);
        $prev = null;
        if ($quote) {
            $prev = $this->db->one('SELECT close FROM daily_quotes WHERE ts_code = :c AND trade_date < :d ORDER BY trade_date DESC LIMIT 1', ['c' => $code, 'd' => $quote['trade_date']]);
        }
        $indicator = $quote ? $this->db->one('SELECT * FROM indicators WHERE ts_code = :c AND trade_date = :d', ['c' => $code, 'd' => $quote['trade_date']]) : null;
        $levels = $quote ? $this->db->one('SELECT * FROM price_levels WHERE ts_code = :c AND trade_date = :d', ['c' => $code, 'd' => $quote['trade_date']]) : null;
        $valuation = $quote ? $this->db->one('SELECT * FROM valuation WHERE ts_code = :c AND trade_date <= :d ORDER BY trade_date DESC LIMIT 1', ['c' => $code, 'd' => $quote['trade_date']]) : null;
        $position = $this->db->one("SELECT * FROM positions WHERE ts_code = :c AND status = 'open' ORDER BY id DESC LIMIT 1", ['c' => $code]);
        $history = $this->db->all('SELECT * FROM signals WHERE ts_code = :c ORDER BY trade_date DESC LIMIT 20', ['c' => $code]);
        $watched = $this->db->one('SELECT ts_code FROM watchlist WHERE ts_code = :c', ['c' => $code]);
        $this->render('stock', [
            'title' => $stock['name'],
            'stock' => $stock,
            'quote' => $quote,
            'prev' => $prev,
            'indicator' => $indicator,
            'levels' => $levels,
            'valuation' => $valuation,
            'position' => $position,
            'history' => $history,
            'watched' => (bool) $watched,
        ]);
    }

    private function levels(): void
    {
        $codes = $this->codes();
        $rows = [];
        $nearSupport = 0;
        $nearResistance = 0;
        if ($codes) {
            $rows = $this->db->all(
                "SELECT st.ts_code, st.name, q.close, l.*
                 FROM stocks st
                 JOIN daily_quotes q ON q.ts_code = st.ts_code AND q.trade_date = (
                    SELECT MAX(trade_date) FROM daily_quotes WHERE ts_code = st.ts_code AND trade_date <= :d
                 )
                 JOIN price_levels l ON l.ts_code = st.ts_code AND l.trade_date = q.trade_date
                 WHERE st.ts_code IN (" . $this->inClause($codes) . ")
                 ORDER BY st.sort_order",
                ['d' => $this->asOf]
            );
            foreach ($rows as &$row) {
                $close = (float) $row['close'];
                $row['dists'] = [];
                foreach (['strong_support', 'weak_support', 'pivot', 'weak_resistance', 'strong_resistance', 'take_profit', 'stop_loss'] as $key) {
                    $level = num_or_null($row[$key] ?? null);
                    $row['dists'][$key] = ($level !== null && $close > 0) ? ($level / $close - 1) * 100 : null;
                }
                if ($row['dists']['strong_support'] !== null && abs($row['dists']['strong_support']) <= 1) {
                    $nearSupport++;
                }
                if ($row['dists']['strong_resistance'] !== null && abs($row['dists']['strong_resistance']) <= 1) {
                    $nearResistance++;
                }
            }
            unset($row);
        }
        $this->render('levels', [
            'title' => '七级价格带',
            'rows' => $rows,
            'nearSupport' => $nearSupport,
            'nearResistance' => $nearResistance,
        ]);
    }

    private function watchlist(): void
    {
        $rows = $this->db->all(
            "SELECT w.*, st.name, st.board_type, q.close, q.pct_chg, p.status AS pos_status, p.stop_price, s.direction, s.grade, s.position_pct, s.quality_score
             FROM watchlist w
             JOIN stocks st ON st.ts_code = w.ts_code
             LEFT JOIN daily_quotes q ON q.ts_code = w.ts_code AND q.trade_date = (
                SELECT MAX(trade_date) FROM daily_quotes WHERE ts_code = w.ts_code AND trade_date <= :d
             )
             LEFT JOIN positions p ON p.ts_code = w.ts_code AND p.status = 'open'
             LEFT JOIN signals s ON s.id = (
                SELECT id FROM signals WHERE ts_code = w.ts_code AND trade_date <= :d ORDER BY trade_date DESC, quality_score DESC LIMIT 1
             )
             ORDER BY w.sort_order, w.ts_code",
            ['d' => $this->asOf]
        );
        $signalCount = 0;
        $openCount = 0;
        foreach ($rows as $row) {
            if (($row['direction'] ?? '') !== '' && ($row['grade'] ?? '') !== '') {
                $latestDate = $this->db->value('SELECT trade_date FROM signals WHERE ts_code = :c ORDER BY trade_date DESC LIMIT 1', ['c' => $row['ts_code']]);
                if ($latestDate === $this->asOf) {
                    $signalCount++;
                }
            }
            if (($row['pos_status'] ?? '') === 'open') {
                $openCount++;
            }
        }
        $this->render('watchlist', [
            'title' => '自选',
            'rows' => $rows,
            'signalCount' => $signalCount,
            'openCount' => $openCount,
        ]);
    }

    private function macro(): void
    {
        $rows = $this->db->all('SELECT * FROM macro_events ORDER BY event_date DESC LIMIT 200');
        $this->render('macro', ['title' => '宏观日历', 'rows' => $rows]);
    }

    private function dividend(): void
    {
        $month = (string) ($_GET['month'] ?? substr($this->asOf, 0, 7));
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = substr($this->asOf, 0, 7);
        }
        $rows = $this->db->all(
            "SELECT d.*, st.name FROM dividend_calendar d JOIN stocks st ON st.ts_code = d.ts_code
             WHERE substr(COALESCE(d.ex_date, d.record_date), 1, 7) = :m
             ORDER BY d.ex_date",
            ['m' => $month]
        );
        $stocks = $this->db->all('SELECT ts_code, name FROM stocks WHERE is_index = 0 ORDER BY sort_order');
        $calc = null;
        if (isset($_GET['calc'])) {
            $calc = $this->taxResult();
        }
        $this->render('dividend', [
            'title' => '分红与税负',
            'rows' => $rows,
            'month' => $month,
            'stocks' => $stocks,
            'calc' => $calc,
        ]);
    }

    private function backtest(): void
    {
        $id = (int) ($_GET['id'] ?? 0);
        $row = $id > 0
            ? $this->db->one('SELECT * FROM backtest_results WHERE id = :id', ['id' => $id])
            : $this->db->one('SELECT * FROM backtest_results ORDER BY id DESC LIMIT 1');
        $list = $this->db->all('SELECT id, name, strategy, start_date, end_date, created_at FROM backtest_results ORDER BY id DESC LIMIT 12');
        $stocks = $this->db->all('SELECT ts_code, name FROM stocks WHERE is_index = 0 ORDER BY sort_order');
        $this->render('backtest', [
            'title' => '回测',
            'result' => $row,
            'list' => $list,
            'stocks' => $stocks,
            'boards' => self::BOARDS,
            'completedEnd' => Runner::completedThrough($this->asOf),
        ]);
    }

    private function health(): void
    {
        $cards = $this->db->all(
            "SELECT h.*, st.name FROM signal_health h
             LEFT JOIN stocks st ON st.ts_code = h.ts_code
             WHERE h.as_of_date = (SELECT MAX(as_of_date) FROM signal_health)
             ORDER BY h.ts_code"
        );
        $outcomes = $this->db->all(
            'SELECT o.*, st.name FROM signal_outcomes o LEFT JOIN stocks st ON st.ts_code = o.ts_code ORDER BY o.exit_date DESC LIMIT 80'
        );
        $this->render('health', ['title' => '信号健康', 'cards' => $cards, 'outcomes' => $outcomes]);
    }

    private function settings(): void
    {
        $logs = $this->db->all('SELECT * FROM operation_logs ORDER BY id DESC LIMIT 40');
        $statusPath = root_path() . '/storage/pipeline.status.json';
        $status = is_file($statusPath) ? json_decode((string) file_get_contents($statusPath), true) : null;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_SERVER['HTTP_X_SETTINGS_ASYNC'] ?? '') === 'activity') {
            $activityPart = 'all';
            require root_path() . '/views/settings_activity.php';
            return;
        }
        $stocks = $this->db->all('SELECT * FROM stocks ORDER BY is_index, sort_order');
        $fundamentals = $this->db->all(
            'SELECT f.*, s.name FROM fundamentals f JOIN stocks s ON s.ts_code = f.ts_code ORDER BY f.report_date DESC, f.ts_code LIMIT 30'
        );
        $deepSeekKey = trim((string) $this->settings->get('deepseek.key', ''));
        $this->render('settings', [
            'title' => '系统设置',
            'logs' => $logs,
            'stocks' => $stocks,
            'fundamentals' => $fundamentals,
            'status' => $status,
            'settings' => $this->settings,
            'stockPoolCsrf' => $_SESSION['stock_pool_csrf'] ??= bin2hex(random_bytes(24)),
            'dingTalkCsrf' => $_SESSION['dingtalk_csrf'] ??= bin2hex(random_bytes(24)),
            'deepSeekCsrf' => $_SESSION['deepseek_csrf'] ??= bin2hex(random_bytes(24)),
            'deepSeekKeyMask' => mb_strlen($deepSeekKey) > 8
                ? mb_substr($deepSeekKey, 0, 4) . '****' . mb_substr($deepSeekKey, -4)
                : ($deepSeekKey === '' ? '' : '****'),
            'fundamentalsCsrf' => $_SESSION['fundamentals_csrf'] ??= bin2hex(random_bytes(24)),
        ]);
    }

    private function post(string $action): void
    {
        $back = (string) ($_POST['back'] ?? 'index.php?page=settings');
        try {
            if (in_array($action, ['trade_plan', 'trade_end', 'trade_fill', 'trade_report'], true)) {
                $this->tradingPost($action);
                redirect('index.php?page=trading#' . match ($action) {
                    'trade_plan', 'trade_end' => 'trade-plan', 'trade_fill' => 'trade-positions', 'trade_report' => 'trade-reports',
                });
            }
            match ($action) {
                'save_settings' => $this->saveSettings(),
                'run_pipeline' => $this->launchPipeline((string) ($_POST['steps'] ?? 'all')),
                'recalc' => $this->recalc(),
                'test_push' => $this->testPush(),
                'test_dingtalk' => $this->testDingTalk(),
                'test_deepseek' => $this->testDeepSeek(),
                'backup' => $this->backup(),
                'watch_add' => $this->watchAdd(),
                'watch_remove' => $this->watchRemove(),
                'watch_order' => $this->watchOrder(),
                'signal_status' => $this->signalStatus(),
                'position' => $this->positionMark(),
                'macro_save' => $this->macroSave(),
                'macro_delete' => $this->macroDelete(),
                'dividend_save' => $this->dividendSave(),
                'stock_save' => $this->stockSave(),
                'stock_toggle' => $this->stockToggle(),
                'stock_bulk' => $this->stockBulk(),
                'tape_reset' => $this->tapeReset(),
                'fundamentals_save' => $this->saveFundamentals(),
                'run_backtest' => $this->runBacktest(),
                default => flash_set('未知操作', 'err'),
            };
        } catch (\Throwable $e) {
            flash_set($e->getMessage(), 'err');
            if (str_starts_with($action, 'trade_')) {
                redirect('index.php?' . http_build_query(['page' => 'trading', 'code' => $this->code((string) ($_POST['code'] ?? ''))]));
            }
        }
        if (($_GET['page'] ?? '') === 'settings' && ($_SERVER['HTTP_X_SETTINGS_ASYNC'] ?? '') === '1') {
            $this->settings();
            return;
        }
        redirect($back);
    }

    private function tradingPost(string $action): void
    {
        if (empty($_SESSION['trade_csrf']) || !hash_equals($_SESSION['trade_csrf'], (string) ($_POST['csrf'] ?? ''))) {
            throw new \InvalidArgumentException('页面令牌已过期，请刷新后重试');
        }
        $desk = new Desk($this->db, $this->settings);
        $code = $this->code((string) ($_POST['code'] ?? ''));
        match ($action) {
            'trade_plan' => $desk->savePlan($code, $_POST),
            'trade_end' => $desk->endPlan((int) ($_POST['plan_id'] ?? 0)),
            'trade_fill' => $desk->recordFill($code, $_POST),
            'trade_report' => $desk->saveReport($code, $_POST),
        };
        flash_set(match ($action) {
            'trade_plan' => '已保存交易计划', 'trade_end' => '已结束计划跟踪',
            'trade_fill' => '已记录实际成交', 'trade_report' => '已保存财报事件',
        });
    }

    private function api(string $action): void
    {
        header('Content-Type: application/json; charset=utf-8');
        if ($action === 'tape') {
            $code = $this->code((string) ($_GET['code'] ?? ''));
            if ($code === '') {
                echo json_encode(['ok' => false, 'error' => '股票代码不正确'], JSON_UNESCAPED_UNICODE);
                return;
            }
            $snap = (new Watcher($this->db))->poll(
                $code,
                (float) ($_GET['amount'] ?? 500000),
                (float) ($_GET['spread'] ?? 0.3),
                ($_GET['armed'] ?? '') === '1',
                ($_GET['once'] ?? '') === '1'
            );
            echo json_encode($snap, JSON_UNESCAPED_UNICODE);
            return;
        }
        if ($action === 'chart') {
            echo json_encode($this->chartData($this->code((string) ($_GET['code'] ?? '')), (string) ($_GET['freq'] ?? 'D')), JSON_UNESCAPED_UNICODE);
            return;
        }
        if ($action === 'tax') {
            echo json_encode($this->taxResult(), JSON_UNESCAPED_UNICODE);
            return;
        }
        if ($action === 'export' && (int) ($_GET['id'] ?? 0) > 0) {
            $this->exportBacktest((int) $_GET['id']);
            return;
        }
        echo json_encode(['error' => 'unknown'], JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string,mixed> */
    private function chartData(string $code, string $freq): array
    {
        if ($code === '') {
            return ['candles' => []];
        }
        $rows = $this->db->all(
            'SELECT q.*, i.ma20, i.ma60, i.ma120, i.rsi14, i.macd_dif, i.macd_dea, i.macd_hist
             FROM daily_quotes q
             LEFT JOIN indicators i ON i.ts_code = q.ts_code AND i.trade_date = q.trade_date
             WHERE q.ts_code = :c AND q.trade_date <= :d ORDER BY q.trade_date',
            ['c' => $code, 'd' => $this->asOf]
        );
        if ($freq === 'W') {
            $rows = $this->toWeekly($rows);
        }
        $candles = [];
        $volume = [];
        $ma20 = [];
        $ma60 = [];
        $ma120 = [];
        $rsi = [];
        $macd = [];
        foreach ($rows as $row) {
            $time = (string) $row['trade_date'];
            $candles[] = [
                'time' => $time,
                'open' => (float) $row['open'],
                'high' => (float) $row['high'],
                'low' => (float) $row['low'],
                'close' => (float) $row['close'],
            ];
            $up = isset($row['pct_chg']) ? (float) $row['pct_chg'] >= 0 : ((float) $row['close'] >= (float) $row['open']);
            $volume[] = ['time' => $time, 'value' => (float) $row['volume'], 'color' => $up ? 'rgba(40,112,82,0.65)' : 'rgba(164,68,73,0.65)'];
            if (isset($row['ma20']) && $row['ma20'] !== null) {
                $ma20[] = ['time' => $time, 'value' => (float) $row['ma20']];
            }
            if (isset($row['ma60']) && $row['ma60'] !== null) {
                $ma60[] = ['time' => $time, 'value' => (float) $row['ma60']];
            }
            if (isset($row['ma120']) && $row['ma120'] !== null) {
                $ma120[] = ['time' => $time, 'value' => (float) $row['ma120']];
            }
            if (isset($row['rsi14']) && $row['rsi14'] !== null) {
                $rsi[] = ['time' => $time, 'value' => (float) $row['rsi14']];
            }
            if (isset($row['macd_hist']) && $row['macd_hist'] !== null) {
                $macd[] = [
                    'time' => $time,
                    'value' => (float) $row['macd_hist'],
                    'color' => (float) $row['macd_hist'] >= 0 ? 'rgba(40,112,82,0.75)' : 'rgba(164,68,73,0.75)',
                ];
            }
        }
        $markers = [];
        foreach ($this->db->all('SELECT trade_date, direction, grade FROM signals WHERE ts_code = :c AND trade_date <= :d', ['c' => $code, 'd' => $this->asOf]) as $signal) {
            $markers[] = [
                'time' => $signal['trade_date'],
                'position' => $signal['direction'] === 'buy' ? 'belowBar' : 'aboveBar',
                'color' => $signal['direction'] === 'buy' ? '#287052' : '#A44449',
                'shape' => $signal['direction'] === 'buy' ? 'arrowUp' : ($signal['direction'] === 'stop' ? 'circle' : 'arrowDown'),
                'text' => direction_label((string) $signal['direction']) . ' ' . grade_label((string) $signal['grade']),
            ];
        }
        foreach ($this->db->all('SELECT ex_date, dps FROM dividend_calendar WHERE ts_code = :c AND ex_date IS NOT NULL AND ex_date <= :d', ['c' => $code, 'd' => $this->asOf]) as $div) {
            $markers[] = [
                'time' => $div['ex_date'],
                'position' => 'aboveBar',
                'color' => '#596779',
                'shape' => 'square',
                'text' => '除权 ' . n(num_or_null($div['dps']), 3),
            ];
        }
        $levels = $this->db->one('SELECT * FROM price_levels WHERE ts_code = :c AND trade_date <= :d ORDER BY trade_date DESC LIMIT 1', ['c' => $code, 'd' => $this->asOf]);
        return [
            'candles' => $candles,
            'volume' => $volume,
            'ma20' => $ma20,
            'ma60' => $ma60,
            'ma120' => $ma120,
            'rsi' => $rsi,
            'macd' => $macd,
            'markers' => $markers,
            'levels' => $levels ? [
                ['price' => (float) $levels['strong_support'], 'title' => '强支撑', 'color' => '#287052', 'style' => 0, 'width' => 2],
                ['price' => (float) $levels['weak_support'], 'title' => '弱支撑', 'color' => '#56866F', 'style' => 0, 'width' => 1],
                ['price' => (float) $levels['pivot'], 'title' => '分水岭', 'color' => '#304E71', 'style' => 2, 'width' => 1],
                ['price' => (float) $levels['weak_resistance'], 'title' => '弱压力', 'color' => '#AF686D', 'style' => 0, 'width' => 1],
                ['price' => (float) $levels['strong_resistance'], 'title' => '强压力', 'color' => '#A44449', 'style' => 0, 'width' => 2],
                ['price' => (float) $levels['take_profit'], 'title' => '止盈参考', 'color' => '#287052', 'style' => 1, 'width' => 1],
                ['price' => (float) $levels['stop_loss'], 'title' => '止损参考', 'color' => '#A44449', 'style' => 1, 'width' => 1],
            ] : [],
        ];
    }

    /** @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
    private function toWeekly(array $rows): array
    {
        $buckets = [];
        foreach ($rows as $row) {
            $week = date('o-W', strtotime((string) $row['trade_date']));
            if (!isset($buckets[$week])) {
                $buckets[$week] = $row;
                $buckets[$week]['high'] = (float) $row['high'];
                $buckets[$week]['low'] = (float) $row['low'];
                $buckets[$week]['volume'] = (float) $row['volume'];
                continue;
            }
            $buckets[$week]['high'] = max((float) $buckets[$week]['high'], (float) $row['high']);
            $buckets[$week]['low'] = min((float) $buckets[$week]['low'], (float) $row['low']);
            $buckets[$week]['close'] = $row['close'];
            $buckets[$week]['volume'] += (float) $row['volume'];
            $buckets[$week]['trade_date'] = $row['trade_date'];
            $buckets[$week]['ma20'] = $row['ma20'];
            $buckets[$week]['ma60'] = $row['ma60'];
            $buckets[$week]['ma120'] = $row['ma120'];
        }
        $weekly = array_values($buckets);
        $closes = array_map(static fn (array $r): float => (float) $r['close'], $weekly);
        $rsi = Ta::rsi($closes, 14);
        $macd = Ta::macd($closes, 12, 26, 9);
        foreach ($weekly as $i => $row) {
            $weekly[$i]['rsi14'] = $rsi[$i];
            $weekly[$i]['macd_hist'] = $macd['hist'][$i];
            $prev = $i > 0 ? (float) $weekly[$i - 1]['close'] : (float) $row['open'];
            $weekly[$i]['pct_chg'] = $prev > 0 ? ((float) $row['close'] / $prev - 1) * 100 : 0;
        }
        return $weekly;
    }

    /** @return array<string,mixed> */
    private function taxResult(): array
    {
        $code = $this->code((string) ($_REQUEST['code'] ?? '601398.SH'));
        $days = max(0, (int) ($_REQUEST['days'] ?? 30));
        $shares = max(0, (int) ($_REQUEST['shares'] ?? 10000));
        $dps = (float) ($_REQUEST['dps'] ?? 0);
        $price = (float) ($_REQUEST['price'] ?? 0);
        if ($dps <= 0 && $code !== '') {
            $div = $this->db->one('SELECT dps FROM dividend_calendar WHERE ts_code = :c AND dps IS NOT NULL ORDER BY ex_date DESC LIMIT 1', ['c' => $code]);
            $dps = (float) ($div['dps'] ?? 0);
        }
        if ($price <= 0 && $code !== '') {
            $quote = $this->db->one('SELECT close FROM daily_quotes WHERE ts_code = :c ORDER BY trade_date DESC LIMIT 1', ['c' => $code]);
            $price = (float) ($quote['close'] ?? 0);
        }
        if ($price <= 0) {
            $price = 1;
        }
        return Tax::assess($price, $dps, $days, $shares, $this->settings->costParams()) + [
            'code' => $code,
            'dps' => $dps,
            'price' => $price,
            'shares' => $shares,
        ];
    }

    private function saveSettings(): void
    {
        $keys = [
            'data.source', 'data.adjust', 'data.tushare_token',
            'feishu.webhook', 'feishu.secret', 'feishu.push_executable', 'feishu.push_observe', 'feishu.push_daily', 'feishu.push_risk', 'feishu.merge',
            'deepseek.key', 'deepseek.model', 'deepseek.enabled',
            'strategy.ma_trend', 'strategy.ma_mid', 'strategy.ma_pullback', 'strategy.ma_short', 'strategy.rsi_low', 'strategy.rsi_high',
            'strategy.atr_stop', 'strategy.k_weak', 'strategy.k_strong', 'strategy.cooldown', 'strategy.quality_min',
            'strategy.position_cap', 'strategy.position_floor', 'strategy.kelly_p', 'strategy.kelly_b', 'strategy.trail_dd',
            'strategy.day_dd', 'strategy.month_dd', 'strategy.pullback_band', 'strategy.volume_boost', 'strategy.vol_low', 'strategy.vol_high',
            'strategy.pb_block', 'strategy.pb_bonus', 'strategy.level_hold_days',
            'cost.commission', 'cost.stamp', 'cost.slippage', 'cost.impact', 'cost.limit_pct',
        ];
        $flags = ['feishu.push_executable', 'feishu.push_observe', 'feishu.push_daily', 'feishu.push_risk', 'feishu.merge', 'deepseek.enabled'];
        $pairs = [];
        foreach ($keys as $key) {
            if (in_array($key, $flags, true)) {
                $pairs[$key] = isset($_POST['settings'][$key]) ? '1' : '0';
                continue;
            }
            if (!isset($_POST['settings'][$key])) {
                continue;
            }
            $pairs[$key] = trim((string) $_POST['settings'][$key]);
        }
        if (($pairs['deepseek.key'] ?? '') === '') {
            unset($pairs['deepseek.key']);
        }
        if (($_POST['clear_deepseek_key'] ?? '') === '1') {
            $this->verifySettingsToken('deepseek_csrf');
            $pairs['deepseek.key'] ??= '';
        }
        if (isset($pairs['data.adjust']) && !in_array($pairs['data.adjust'], ['qfq', 'hfq', 'raw', 'none', 'bfq', '0', '1', '2'], true)) {
            throw new \InvalidArgumentException('请选择有效的复权方式');
        }
        foreach (['strategy.k_weak', 'strategy.k_strong'] as $key) {
            if (isset($pairs[$key]) && (!is_numeric($pairs[$key]) || !is_finite((float) $pairs[$key]) || (float) $pairs[$key] < 0)) {
                throw new \InvalidArgumentException('价格带区间系数须为大于或等于 0 的数字');
            }
        }
        if (isset($_POST['dingtalk'])) {
            $this->verifySettingsToken('dingtalk_csrf');
            $pairs += $this->dingTalkSettings($_POST['dingtalk']);
        }
        $this->settings->setMany($pairs);
        app_logger()->info('settings', 'save', '更新配置');
        flash_set('配置已保存');
    }

    private function dingTalkSettings(array $input): array
    {
        $pairs = [];
        foreach (['enabled', 'push_executable', 'push_observe', 'push_daily', 'push_risk'] as $flag) {
            $pairs['dingtalk.' . $flag] = ($input[$flag] ?? null) === '1' ? '1' : '0';
        }
        $webhook = is_string($input['webhook'] ?? null) ? trim($input['webhook']) : '';
        $secret = is_string($input['secret'] ?? null) ? trim($input['secret']) : '';
        if ($webhook !== '') {
            $pairs['dingtalk.webhook'] = $webhook;
        }
        if ($secret !== '' || ($input['clear_secret'] ?? null) === '1') {
            $pairs['dingtalk.secret'] = $secret;
        }
        if (($webhook !== '' || $pairs['dingtalk.enabled'] === '1')
            && !DingTalk::validWebhook($webhook !== '' ? $webhook : trim((string) $this->settings->get('dingtalk.webhook')))) {
            throw new \InvalidArgumentException('请填写钉钉群自定义机器人的完整 Webhook 地址');
        }
        return $pairs;
    }

    private function launchPipeline(string $steps): void
    {
        $allowed = ['all', 'quotes', 'valuation', 'dividend', 'macro', 'flow', 'factors', 'signals', 'narrative', 'push', 'health', 'demo'];
        $picked = array_values(array_intersect(preg_split('/\s*,\s*/', $steps) ?: [], $allowed));
        if (!$picked) {
            $picked = ['all'];
        }
        $php = PHP_BINARY;
        $script = root_path() . DIRECTORY_SEPARATOR . 'cli' . DIRECTORY_SEPARATOR . 'pipeline.php';
        $log = root_path() . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'pipeline.log';
        $arg = implode(' ', $picked);
        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = 'cmd /c start "" /B "' . $php . '" "' . $script . '" ' . $arg . ' >> "' . $log . '" 2>&1';
            pclose(popen($cmd, 'r'));
        } else {
            exec(escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . $arg . ' >> ' . escapeshellarg($log) . ' 2>&1 &');
        }
        flash_set('已在后台启动数据管道：' . $arg . '。进度见操作日志。');
    }

    private function recalc(): void
    {
        set_time_limit(180);
        $report = (new Pipeline($this->db, $this->settings, app_logger()))->run(['factors', 'signals', 'narrative', 'health']);
        flash_set('指标与信号已重算。信号 ' . (int) ($report['signals']['signals'] ?? 0) . ' 条。');
    }

    private function testPush(): void
    {
        $result = (new Feishu($this->db, $this->settings))->sendTest();
        flash_set($result['ok'] ? '测试消息已发送' : ('发送失败：' . ($result['error'] ?? '')), $result['ok'] ? 'ok' : 'err');
    }

    private function verifySettingsToken(string $name): void
    {
        $token = $_POST[$name] ?? null;
        if (!is_string($token) || empty($_SESSION[$name]) || !hash_equals($_SESSION[$name], $token)) {
            throw new \InvalidArgumentException('页面令牌已过期，请刷新后重试');
        }
    }

    private function testDingTalk(): void
    {
        $this->verifySettingsToken('dingtalk_csrf');
        $result = (new DingTalk($this->db, $this->settings))->sendTest();
        app_logger()->write('push', 'dingtalk_test', $result['ok'] ? 'ok' : 'error', $result['error'] ?? '钉钉测试消息已发送');
        flash_set($result['ok'] ? '钉钉测试消息已发送' : '钉钉测试失败：' . $result['error'], $result['ok'] ? 'ok' : 'err');
    }

    private function testDeepSeek(): void
    {
        $this->verifySettingsToken('deepseek_csrf');
        $result = (new Narrator($this->db, $this->settings))->testConnection();
        app_logger()->write('ai', 'deepseek_test', $result['ok'] ? 'ok' : 'error', $result['message']);
        flash_set($result['message'], $result['ok'] ? 'ok' : 'err');
    }

    private function backup(): void
    {
        $file = (new SqlBackup($this->db))->export(root_path() . '/storage/backups');
        app_logger()->info('system', 'backup', $file);
        flash_set('已导出 ' . basename($file));
    }

    private function watchAdd(): void
    {
        $code = $this->code((string) ($_POST['code'] ?? ''));
        if ($code === '') {
            return;
        }
        $max = (int) $this->db->value('SELECT COALESCE(MAX(sort_order),0) FROM watchlist');
        $this->db->insertIgnore('watchlist', [
            'ts_code' => $code,
            'sort_order' => $max + 1,
            'note' => '',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        flash_set('已加入自选');
    }

    private function watchRemove(): void
    {
        $code = $this->code((string) ($_POST['code'] ?? ''));
        $this->db->exec('DELETE FROM watchlist WHERE ts_code = :c', ['c' => $code]);
        flash_set('已移出自选');
    }

    private function watchOrder(): void
    {
        $order = $_POST['order'] ?? [];
        if (!is_array($order)) {
            return;
        }
        $i = 1;
        foreach ($order as $code) {
            $code = $this->code((string) $code);
            if ($code === '') {
                continue;
            }
            $this->db->exec('UPDATE watchlist SET sort_order = :s WHERE ts_code = :c', ['s' => $i++, 'c' => $code]);
        }
        flash_set('自选顺序已更新');
    }

    private function signalStatus(): void
    {
        $id = (int) ($_POST['id'] ?? 0);
        $status = (string) ($_POST['status'] ?? 'pending');
        if (!in_array($status, ['pending', 'executed', 'expired'], true)) {
            return;
        }
        $this->db->exec('UPDATE signals SET status = :s WHERE id = :id', ['s' => $status, 'id' => $id]);
        flash_set('信号状态已更新');
    }

    private function positionMark(): void
    {
        $code = $this->code((string) ($_POST['code'] ?? ''));
        $op = (string) ($_POST['op'] ?? 'open');
        if ($code === '') {
            return;
        }
        if ($op === 'close') {
            $this->db->exec(
                "UPDATE positions SET status = 'closed', exit_date = :d, exit_reason = 'manual' WHERE ts_code = :c AND status = 'open'",
                ['d' => $this->asOf, 'c' => $code]
            );
            flash_set('已标记平仓');
            return;
        }
        $quote = $this->db->one('SELECT close FROM daily_quotes WHERE ts_code = :c AND trade_date <= :d ORDER BY trade_date DESC LIMIT 1', ['c' => $code, 'd' => $this->asOf]);
        $price = (float) ($_POST['price'] ?? ($quote['close'] ?? 0));
        $exists = $this->db->one("SELECT id FROM positions WHERE ts_code = :c AND status = 'open'", ['c' => $code]);
        if ($exists) {
            flash_set('该股已有未平仓记录', 'err');
            return;
        }
        $this->db->exec(
            'INSERT INTO positions (ts_code, status, entry_date, entry_price, weight, stop_price, peak_price, manual) VALUES (:c, :s, :d, :p, :w, :stop, :peak, 1)',
            ['c' => $code, 's' => 'open', 'd' => $this->asOf, 'p' => $price, 'w' => 0.1, 'stop' => $price * 0.95, 'peak' => $price]
        );
        flash_set('已手动标记持仓');
    }

    private function macroSave(): void
    {
        $date = (string) ($_POST['event_date'] ?? '');
        $type = (string) ($_POST['event_type'] ?? 'manual');
        $title = trim((string) ($_POST['title'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $title === '') {
            flash_set('请填写日期和标题', 'err');
            return;
        }
        $allowed = ['lpr', 'mlf', 'social', 'regulation', 'meeting', 'manual'];
        if (!in_array($type, $allowed, true)) {
            $type = 'manual';
        }
        $this->db->upsert('macro_events', [
            'event_date' => $date,
            'event_type' => $type,
            'title' => $title,
            'actual_value' => trim((string) ($_POST['actual_value'] ?? '')),
            'forecast_value' => trim((string) ($_POST['forecast_value'] ?? '')),
            'previous_value' => trim((string) ($_POST['previous_value'] ?? '')),
            'source' => 'manual',
            'note' => trim((string) ($_POST['note'] ?? '')),
        ], ['event_date', 'event_type', 'title']);
        flash_set('宏观事件已保存');
    }

    private function macroDelete(): void
    {
        $this->db->exec('DELETE FROM macro_events WHERE id = :id', ['id' => (int) ($_POST['id'] ?? 0)]);
        flash_set('已删除事件');
    }

    private function dividendSave(): void
    {
        $code = $this->code((string) ($_POST['code'] ?? ''));
        $ex = (string) ($_POST['ex_date'] ?? '');
        if ($code === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ex)) {
            flash_set('请填写股票和除权日', 'err');
            return;
        }
        $this->db->upsert('dividend_calendar', [
            'ts_code' => $code,
            'year' => substr($ex, 0, 4),
            'record_date' => (string) ($_POST['record_date'] ?? ''),
            'ex_date' => $ex,
            'pay_date' => (string) ($_POST['pay_date'] ?? ''),
            'dps' => (float) ($_POST['dps'] ?? 0),
            'source' => 'manual',
        ], ['ts_code', 'ex_date']);
        flash_set('分红记录已保存');
    }

    private function stockSave(): void
    {
        $code = strtoupper(trim((string) ($_POST['ts_code'] ?? '')));
        $name = trim((string) ($_POST['name'] ?? ''));
        $board = trim((string) ($_POST['board_type'] ?? '城商行'));
        if (!preg_match('/^\d{6}\.(SH|SZ)$/', $code) || $name === '') {
            flash_set('代码需为 000001.SZ 这种格式', 'err');
            return;
        }
        $this->db->upsert('stocks', [
            'ts_code' => $code,
            'symbol' => Universe::symbol($code),
            'name' => $name,
            'exchange' => Universe::exchange($code),
            'board_type' => $board,
            'is_index' => 0,
            'enabled' => 1,
            'sort_order' => 200,
        ], ['ts_code']);
        flash_set('股票已保存');
    }

    private function saveFundamentals(): void
    {
        $token = $_POST['csrf'] ?? null;
        if (!is_string($token) || empty($_SESSION['fundamentals_csrf']) || !hash_equals($_SESSION['fundamentals_csrf'], $token)) {
            throw new \InvalidArgumentException('页面令牌已过期，请刷新后重试');
        }
        $code = $this->code((string) ($_POST['code'] ?? ''));
        $date = (string) ($_POST['report_date'] ?? '');
        if (!Ledger::validDate($date) || $date > date('Y-m-d')) {
            throw new \InvalidArgumentException('请选择已公开披露的财报日期');
        }
        if (!$this->db->value('SELECT ts_code FROM stocks WHERE ts_code = :code AND is_index = 0', ['code' => $code])) {
            throw new \InvalidArgumentException('请选择股票池中的银行股');
        }
        $row = ['ts_code' => $code, 'report_date' => $date];
        foreach (['roe', 'npl_ratio', 'provision', 'nim'] as $field) {
            $value = $_POST[$field] ?? '';
            if (is_string($value) && trim($value) === '') {
                continue;
            }
            $number = num_or_null($value);
            if ($number === null || !is_finite($number)
                || ($field === 'npl_ratio' && ($number < 0 || $number > 100))
                || ($field === 'provision' && $number < 0)) {
                throw new \InvalidArgumentException('请检查基本面指标，按百分数填写');
            }
            $row[$field] = $number;
        }
        if (count($row) === 2) {
            throw new \InvalidArgumentException('请至少填写一项基本面指标');
        }
        $this->db->upsert('fundamentals', $row, ['ts_code', 'report_date']);
        app_logger()->info('data', 'fundamentals_save', $code . ' · ' . $date);
        flash_set('银行基本面已保存');
    }

    private function stockToggle(): void
    {
        $code = $this->code((string) ($_POST['code'] ?? ''));
        $this->db->exec('UPDATE stocks SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END WHERE ts_code = :c', ['c' => $code]);
        flash_set('已切换启用状态');
    }

    private function stockBulk(): void
    {
        $token = $_POST['csrf'] ?? null;
        if (!is_string($token) || empty($_SESSION['stock_pool_csrf']) || !hash_equals($_SESSION['stock_pool_csrf'], $token)) {
            throw new \InvalidArgumentException('页面令牌已过期，请刷新后重试');
        }
        $enabled = $_POST['enabled'] ?? null;
        if (!in_array($enabled, ['0', '1'], true)) {
            throw new \InvalidArgumentException('请选择批量启用或批量停用');
        }
        $selected = $_POST['codes'] ?? [];
        if (!is_array($selected) || !$selected) {
            throw new \InvalidArgumentException('请先勾选要操作的股票');
        }
        $codes = [];
        foreach ($selected as $code) {
            if (!is_string($code) || !preg_match('/^\d{6}\.(SH|SZ)\z/', $code)) {
                throw new \InvalidArgumentException('所选股票包含无效代码，请刷新后重试');
            }
            $codes[$code] = true;
        }
        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $state = (int) $enabled;
        $changed = $this->db->exec(
            "UPDATE stocks SET enabled = ? WHERE is_index = 0 AND (enabled IS NULL OR enabled <> ?) AND ts_code IN ($placeholders)",
            [$state, $state, ...array_keys($codes)]
        );
        $verb = $state === 1 ? '启用' : '停用';
        flash_set($changed > 0 ? "已批量{$verb} {$changed} 只股票" : '所选股票的状态未发生变化');
    }

    private function runBacktest(): void
    {
        set_time_limit(180);
        $mode = (string) ($_POST['mode'] ?? 'compare');
        $selection = (string) ($_POST['code'] ?? '');
        $code = $this->code($selection);
        $boards = array_map(static fn (string $board): string => 'board:' . $board, self::BOARDS);
        $scope = in_array($selection, $boards, true) ? $selection : $this->scope;
        $wholeScope = $selection === 'scope:all' || in_array($selection, $boards, true);
        if ($selection !== '' && !$wholeScope && $code === '') {
            throw new \InvalidArgumentException('请选择有效的回测股票或板块');
        }
        if ($mode === 'walk' && $wholeScope) {
            throw new \InvalidArgumentException('参数分段回测请选择一只股票');
        }
        $codes = $code !== '' ? [$code] : $this->codes($scope);
        if (!$wholeScope && $code === '') {
            $codes = array_slice($codes, 0, 8);
        }
        if (!$codes) {
            throw new \InvalidArgumentException('当前范围没有已启用的股票');
        }
        $completedEnd = Runner::completedThrough($this->asOf);
        $start = (string) ($_POST['start'] ?? date('Y-m-d', strtotime($completedEnd . ' -3 years')));
        $end = Runner::completedThrough((string) ($_POST['end'] ?? $completedEnd));
        $runner = new Runner($this->db, $this->settings);
        if ($mode === 'levels') {
            $result = $runner->levelStats($codes, $start, $end, $this->settings->getInt('strategy.level_hold_days', 5));
            $strategy = 'levels';
        } elseif ($mode === 'walk') {
            $result = $runner->walkForward($codes[0] ?? '601398.SH', $start, $end);
            $strategy = 'walk';
        } else {
            $result = $runner->compare($codes, $start, $end);
            $strategy = 'compare';
        }
        $result['stock_count'] = $mode === 'walk' ? 1 : count($codes);
        $result['scope'] = $scope;
        $this->db->exec(
            'INSERT INTO backtest_results (name, strategy, params_json, start_date, end_date, metrics_json, equity_json, groups_json, created_at)
             VALUES (:n, :s, :p, :a, :b, :m, :e, :g, :c)',
            [
                'n' => $strategy . ' ' . $start . ' ' . $end,
                's' => $strategy,
                'p' => json_encode(['codes' => $codes], JSON_UNESCAPED_UNICODE),
                'a' => $start,
                'b' => $end,
                'm' => json_encode($result, JSON_UNESCAPED_UNICODE),
                'e' => '{}',
                'g' => '{}',
                'c' => date('Y-m-d H:i:s'),
            ]
        );
        $id = (int) $this->db->pdo()->lastInsertId();
        if ($strategy === 'compare' && isset($result['strategies']['enhanced'])) {
            (new Monitor($this->db, $this->settings))->refresh($this->asOf);
        }
        flash_set('回测已完成');
        redirect('index.php?' . http_build_query(['page' => 'backtest', 'id' => $id, 'date' => $this->asOf, 'scope' => $scope]));
    }

    private function exportBacktest(int $id): void
    {
        $row = $this->db->one('SELECT * FROM backtest_results WHERE id = :id', ['id' => $id]);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="backtest-' . $id . '.csv"');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        $data = json_decode((string) ($row['metrics_json'] ?? '{}'), true);
        if (isset($data['strategies'])) {
            fputcsv($out, ['策略', '累计收益', '年化', '最大回撤', '夏普', '胜率', '盈亏比', '交易次数', '持仓暴露', '单笔期望']);
            foreach ($data['strategies'] as $item) {
                $m = $item['metrics'];
                fputcsv($out, [
                    $item['label'], $m['total_return'], $m['annualized'], $m['max_drawdown'], $m['sharpe'],
                    $m['win_rate'], $m['payoff'], $m['trades'], $m['exposure'], $m['expectancy'],
                ]);
            }
        } else {
            fputcsv($out, ['json']);
            fputcsv($out, [json_encode($data, JSON_UNESCAPED_UNICODE)]);
        }
        fclose($out);
        exit;
    }

    private function saveSettingsBack(): void
    {
    }

    /** @return list<string> */
    private function codes(?string $scope = null): array
    {
        $scope ??= $this->scope;
        $sql = 'SELECT ts_code FROM stocks WHERE enabled = 1 AND is_index = 0';
        $params = [];
        if ($scope === 'watch') {
            $sql .= ' AND ts_code IN (SELECT ts_code FROM watchlist)';
        } elseif (str_starts_with($scope, 'board:')) {
            $sql .= ' AND board_type = :b';
            $params['b'] = substr($scope, 6);
        }
        $sql .= ' ORDER BY sort_order';
        return array_column($this->db->all($sql, $params), 'ts_code');
    }

    /** @param list<string> $codes */
    private function inClause(array $codes): string
    {
        return implode(',', array_map(static fn (string $c): string => "'" . str_replace("'", '', $c) . "'", $codes));
    }

    private function resolveDate(): string
    {
        $max = (string) ($this->db->value("SELECT MAX(trade_date) FROM daily_quotes WHERE ts_code <> 'BK0475'") ?? '');
        $req = (string) ($_GET['date'] ?? $_POST['date'] ?? '');
        if ($max === '') {
            return $req !== '' ? $req : date('Y-m-d');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $req) && $req <= $max) {
            return $req;
        }
        return $max;
    }

    private function resolveScope(): string
    {
        $scope = (string) ($_GET['scope'] ?? 'all');
        if ($scope === 'watch' || $scope === 'all') {
            return $scope;
        }
        if (str_starts_with($scope, 'board:') && in_array(substr($scope, 6), self::BOARDS, true)) {
            return $scope;
        }
        return 'all';
    }

    private function code(string $code): string
    {
        $code = strtoupper(trim($code));
        if ($code === 'BK0475') {
            return $code;
        }
        return preg_match('/^\d{6}\.(SH|SZ)$/', $code) ? $code : '';
    }

    private function portfolioDay(): ?float
    {
        $positions = $this->db->all("SELECT * FROM positions WHERE status = 'open'");
        if (!$positions) {
            return null;
        }
        $acc = 0.0;
        $w = 0.0;
        foreach ($positions as $position) {
            $quotes = $this->db->all(
                'SELECT close FROM daily_quotes WHERE ts_code = :c AND trade_date <= :d ORDER BY trade_date DESC LIMIT 2',
                ['c' => $position['ts_code'], 'd' => $this->asOf]
            );
            if (count($quotes) < 2 || (float) $quotes[1]['close'] == 0.0) {
                continue;
            }
            $ret = (float) $quotes[0]['close'] / (float) $quotes[1]['close'] - 1;
            $weight = max((float) $position['weight'], 0.01);
            $acc += $weight * $ret;
            $w += $weight;
        }
        return $w > 0 ? $acc / $w : null;
    }

    /** @param array<string,mixed> $data */
    private function render(string $view, array $data): void
    {
        $data['page'] = $view === 'stock_list' ? 'stock' : $view;
        $data['asOf'] = $this->asOf;
        $data['scope'] = $this->scope;
        $data['flash'] = flash_get();
        $data['driver'] = $this->db->driver();
        $data['quoteCount'] = (int) $this->db->value('SELECT COUNT(*) FROM daily_quotes');
        extract($data, EXTR_SKIP);
        $title = $data['title'] ?? '银行股波段研究';
        $page = $data['page'];
        ob_start();
        include root_path() . '/views/' . $view . '.php';
        $content = ob_get_clean();
        include root_path() . '/views/layout.php';
    }
}
