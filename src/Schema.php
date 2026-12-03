<?php
declare(strict_types=1);

namespace Bank;

final class Schema
{
    public function __construct(private Db $db)
    {
    }

    public function migrate(): void
    {
        if ($this->db->driver() === 'mysql') {
            foreach ($this->mysqlTables() as $sql) {
                try {
                    $this->db->execute($sql);
                } catch (\PDOException $e) {
                    if (!str_starts_with($sql, 'CREATE INDEX ') || (int) ($e->errorInfo[1] ?? 0) !== 1061) {
                        throw $e;
                    }
                }
            }
        } else {
            foreach ($this->sqliteTables() as $sql) {
                $this->db->execute($sql);
            }
        }
        $this->seed();
    }

    /** @return list<string> */
    public function tableNames(): array
    {
        $names = [];
        foreach ($this->sqliteTables() as $sql) {
            if (preg_match('/^CREATE TABLE IF NOT EXISTS ([a-z][a-z0-9_]*)\b/', $sql, $match)) {
                $names[] = $match[1];
            }
        }
        return $names;
    }

    private function seed(): void
    {
        foreach (Universe::catalog() as $row) {
            $this->db->insertIgnore('stocks', [
                'ts_code' => $row['ts_code'],
                'symbol' => Universe::symbol($row['ts_code']),
                'name' => $row['name'],
                'exchange' => Universe::exchange($row['ts_code']),
                'board_type' => $row['board_type'],
                'is_index' => $row['is_index'] ?? 0,
                'enabled' => 1,
                'sort_order' => $row['sort_order'] ?? 0,
            ]);
        }
        $defaults = [
            'data.source' => 'auto',
            'data.adjust' => 'qfq',
            'data.tushare_token' => '',
            'feishu.webhook' => '',
            'feishu.secret' => '',
            'feishu.push_executable' => '1',
            'feishu.push_observe' => '0',
            'feishu.push_daily' => '1',
            'feishu.push_risk' => '1',
            'feishu.merge' => '1',
            'dingtalk.enabled' => '0',
            'dingtalk.webhook' => '',
            'dingtalk.secret' => '',
            'dingtalk.push_executable' => '1',
            'dingtalk.push_observe' => '0',
            'dingtalk.push_daily' => '1',
            'dingtalk.push_risk' => '1',
            'deepseek.key' => '',
            'deepseek.model' => 'deepseek-chat',
            'deepseek.enabled' => '0',
            'strategy.ma_trend' => '120',
            'strategy.ma_mid' => '60',
            'strategy.ma_pullback' => '30',
            'strategy.ma_short' => '20',
            'strategy.rsi_low' => '30',
            'strategy.rsi_high' => '70',
            'strategy.atr_stop' => '2.0',
            'strategy.k_weak' => '0.3',
            'strategy.k_strong' => '0.5',
            'strategy.cooldown' => '5',
            'strategy.quality_min' => '2',
            'strategy.position_cap' => '0.25',
            'strategy.position_floor' => '0.02',
            'strategy.kelly_p' => '0.35',
            'strategy.kelly_b' => '3.0',
            'strategy.trail_dd' => '0.08',
            'strategy.day_dd' => '0.03',
            'strategy.month_dd' => '0.08',
            'strategy.pullback_band' => '0.01',
            'strategy.volume_boost' => '1.2',
            'strategy.vol_low' => '30',
            'strategy.vol_high' => '90',
            'strategy.pb_block' => '70',
            'strategy.pb_bonus' => '30',
            'strategy.level_hold_days' => '5',
            'cost.commission' => '0.00025',
            'cost.stamp' => '0.0005',
            'cost.slippage' => '0.001',
            'cost.impact' => '0.0005',
            'cost.limit_pct' => '0.10',
        ];
        foreach ($defaults as $key => $value) {
            $exists = $this->db->value('SELECT k FROM settings WHERE k = :k', ['k' => $key]);
            if ($exists === null) {
                $this->db->exec('INSERT INTO settings (k, v) VALUES (:k, :v)', ['k' => $key, 'v' => $value]);
            }
        }
    }

    /** @return list<string> */
    private function sqliteTables(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS stocks (
                ts_code TEXT PRIMARY KEY,
                symbol TEXT NOT NULL,
                name TEXT NOT NULL,
                exchange TEXT NOT NULL,
                board_type TEXT NOT NULL,
                is_index INTEGER NOT NULL DEFAULT 0,
                enabled INTEGER NOT NULL DEFAULT 1,
                sort_order INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE TABLE IF NOT EXISTS daily_quotes (
                trade_date TEXT NOT NULL,
                ts_code TEXT NOT NULL,
                open REAL, high REAL, low REAL, close REAL,
                volume INTEGER, amount REAL, pct_chg REAL, pre_close REAL,
                PRIMARY KEY (trade_date, ts_code)
            )',
            'CREATE INDEX IF NOT EXISTS idx_quotes_code ON daily_quotes (ts_code, trade_date)',
            'CREATE TABLE IF NOT EXISTS daily_execution_quotes (
                ts_code VARCHAR(16) NOT NULL, trade_date DATE NOT NULL,
                open REAL NOT NULL, close REAL NOT NULL, pre_close REAL NOT NULL,
                PRIMARY KEY (ts_code, trade_date)
            )',
            'CREATE TABLE IF NOT EXISTS valuation (
                trade_date TEXT NOT NULL,
                ts_code TEXT NOT NULL,
                pb REAL, pe_ttm REAL, div_yield REAL,
                pb_pct_5y REAL, pe_pct_5y REAL, div_pct_5y REAL,
                PRIMARY KEY (trade_date, ts_code)
            )',
            'CREATE TABLE IF NOT EXISTS indicators (
                trade_date TEXT NOT NULL,
                ts_code TEXT NOT NULL,
                ma20 REAL, ma30 REAL, ma60 REAL, ma120 REAL,
                ema12 REAL, ema30 REAL,
                rsi14 REAL, macd_dif REAL, macd_dea REAL, macd_hist REAL,
                boll_mid REAL, boll_upper REAL, boll_lower REAL,
                atr20 REAL, vol_ma5 REAL, volume_ratio REAL, vol_pct_20d REAL,
                weekly_trend TEXT, rs_slope_20d REAL,
                PRIMARY KEY (trade_date, ts_code)
            )',
            'CREATE TABLE IF NOT EXISTS price_levels (
                trade_date TEXT NOT NULL,
                ts_code TEXT NOT NULL,
                strong_support REAL, strong_support_low REAL, strong_support_high REAL,
                weak_support REAL, weak_support_low REAL, weak_support_high REAL,
                pivot REAL, pivot_low REAL, pivot_high REAL,
                weak_resistance REAL, weak_resistance_low REAL, weak_resistance_high REAL,
                strong_resistance REAL, strong_resistance_low REAL, strong_resistance_high REAL,
                take_profit REAL, stop_loss REAL, atr20 REAL,
                pivot_method TEXT, entry_ref REAL, location_tag TEXT, caution TEXT,
                PRIMARY KEY (trade_date, ts_code)
            )',
            'CREATE TABLE IF NOT EXISTS sector_status (
                trade_date TEXT PRIMARY KEY,
                index_code TEXT, close REAL, ma60 REAL, ma120 REAL, ma60_slope REAL,
                regime TEXT, vol_pct_20d REAL, ret_60d REAL
            )',
            'CREATE TABLE IF NOT EXISTS capital_flow (
                trade_date TEXT PRIMARY KEY,
                north_net REAL, north_sum_5d REAL, north_sum_20d REAL,
                broad_etf_net REAL, broad_etf_sum_5d REAL,
                bank_etf_net REAL, bank_etf_sum_5d REAL,
                margin_bal REAL
            )',
            'CREATE TABLE IF NOT EXISTS macro_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_date TEXT NOT NULL,
                event_type TEXT NOT NULL,
                title TEXT NOT NULL,
                actual_value TEXT, forecast_value TEXT, previous_value TEXT,
                source TEXT, note TEXT,
                UNIQUE (event_date, event_type, title)
            )',
            'CREATE TABLE IF NOT EXISTS dividend_calendar (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ts_code TEXT NOT NULL,
                year TEXT, record_date TEXT, ex_date TEXT, pay_date TEXT,
                dps REAL, source TEXT,
                UNIQUE (ts_code, ex_date)
            )',
            'CREATE TABLE IF NOT EXISTS signals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ts_code TEXT NOT NULL,
                trade_date TEXT NOT NULL,
                direction TEXT NOT NULL,
                quality_score INTEGER NOT NULL,
                grade TEXT NOT NULL,
                status TEXT NOT NULL,
                trigger_price REAL, position_pct REAL, stop_price REAL, take_profit_price REAL,
                pb_pct REAL, weekly_trend TEXT, sector_regime TEXT,
                flow_north REAL, flow_etf REAL,
                reasons_json TEXT, levels_json TEXT, annotations TEXT,
                components_json TEXT, cold_start INTEGER NOT NULL DEFAULT 1,
                narrative TEXT, created_at TEXT,
                UNIQUE (ts_code, trade_date, direction)
            )',
            'CREATE TABLE IF NOT EXISTS positions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ts_code TEXT NOT NULL,
                status TEXT NOT NULL,
                entry_date TEXT, entry_price REAL, weight REAL, stop_price REAL, peak_price REAL,
                exit_date TEXT, exit_price REAL, exit_reason TEXT,
                manual INTEGER NOT NULL DEFAULT 0,
                stopped_until TEXT
            )',
            'CREATE TABLE IF NOT EXISTS signal_outcomes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                signal_id INTEGER, ts_code TEXT, entry_date TEXT, entry_price REAL,
                exit_date TEXT, exit_price REAL, hold_days INTEGER, pnl_pct REAL,
                stopped INTEGER, tax_rate REAL, after_tax_pct REAL
            )',
            'CREATE TABLE IF NOT EXISTS trade_plans (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ts_code VARCHAR(16) NOT NULL, setup VARCHAR(20) NOT NULL, snapshot_date DATE NOT NULL,
                entry_low REAL NOT NULL, entry_high REAL NOT NULL, stop_price REAL NOT NULL,
                target_first REAL NOT NULL, target_second REAL NOT NULL, trial_shares INTEGER NOT NULL, max_shares INTEGER NOT NULL,
                risk_budget REAL NOT NULL, criteria VARCHAR(255) NOT NULL, status VARCHAR(12) NOT NULL, created_at VARCHAR(24) NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS trade_fills (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ts_code VARCHAR(16) NOT NULL, trade_date DATE NOT NULL, side VARCHAR(4) NOT NULL,
                shares INTEGER NOT NULL, price REAL NOT NULL, fees REAL NOT NULL, plan_id INTEGER,
                note VARCHAR(200), request_key VARCHAR(48) NOT NULL UNIQUE
            )',
            'CREATE TABLE IF NOT EXISTS trade_report_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ts_code VARCHAR(16) NOT NULL, event_date DATE NOT NULL, title VARCHAR(100) NOT NULL,
                source VARCHAR(180) NOT NULL, confirmed INTEGER NOT NULL,
                UNIQUE (ts_code, event_date, title)
            )',
            'CREATE INDEX IF NOT EXISTS idx_trade_fills_code ON trade_fills (ts_code, trade_date, id)',
            'CREATE INDEX IF NOT EXISTS idx_trade_plans_code ON trade_plans (ts_code, status)',
            'CREATE TABLE IF NOT EXISTS signal_health (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ts_code TEXT NOT NULL,
                strategy TEXT NOT NULL,
                as_of_date TEXT NOT NULL,
                sample_n INTEGER, win_rate REAL, payoff REAL, expectancy REAL,
                baseline_expectancy REAL, decay_status TEXT, position_factor REAL,
                UNIQUE (ts_code, strategy, as_of_date)
            )',
            'CREATE TABLE IF NOT EXISTS feishu_push_tasks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                msg_type TEXT, payload TEXT, status TEXT, attempts INTEGER NOT NULL DEFAULT 0,
                max_attempts INTEGER NOT NULL DEFAULT 3, next_retry_at TEXT, last_error TEXT,
                created_at TEXT, sent_at TEXT
            )',
            'CREATE TABLE IF NOT EXISTS dingtalk_push_tasks (
                trade_date DATE NOT NULL PRIMARY KEY, payload MEDIUMTEXT NOT NULL, status VARCHAR(16) NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0, next_retry_at DATETIME NOT NULL, last_error VARCHAR(255), sent_at DATETIME
            )',
            'CREATE TABLE IF NOT EXISTS deepseek_narratives (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                kind TEXT, ref_key TEXT, trade_date TEXT, content_json TEXT,
                source TEXT, created_at TEXT,
                UNIQUE (ref_key)
            )',
            'CREATE TABLE IF NOT EXISTS backtest_results (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT, strategy TEXT, params_json TEXT, start_date TEXT, end_date TEXT,
                metrics_json TEXT, equity_json TEXT, groups_json TEXT, created_at TEXT
            )',
            'CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT)',
            'CREATE TABLE IF NOT EXISTS operation_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                created_at TEXT, category TEXT, action TEXT, result TEXT, detail TEXT
            )',
            'CREATE TABLE IF NOT EXISTS watchlist (
                ts_code TEXT PRIMARY KEY,
                sort_order INTEGER NOT NULL DEFAULT 0,
                note TEXT, created_at TEXT
            )',
            'CREATE TABLE IF NOT EXISTS fundamentals (
                ts_code TEXT NOT NULL,
                report_date TEXT NOT NULL,
                roe REAL, npl_ratio REAL, provision REAL, nim REAL,
                PRIMARY KEY (ts_code, report_date)
            )',
            'CREATE TABLE IF NOT EXISTS tape_state (
                ts_code TEXT PRIMARY KEY,
                trade_date TEXT,
                cursor_key TEXT,
                shares INTEGER NOT NULL DEFAULT 0,
                sellable INTEGER NOT NULL DEFAULT 0,
                cost_amount REAL NOT NULL DEFAULT 0,
                updated_at TEXT
            )',
            'CREATE TABLE IF NOT EXISTS tape_fills (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ts_code TEXT NOT NULL,
                trade_date TEXT NOT NULL,
                clock TEXT NOT NULL,
                side TEXT NOT NULL,
                shares INTEGER NOT NULL,
                price REAL NOT NULL,
                reason TEXT NOT NULL,
                tick_key TEXT NOT NULL UNIQUE
            )',
            'CREATE INDEX IF NOT EXISTS idx_tape_fills_code ON tape_fills (ts_code, id)',
            'CREATE INDEX IF NOT EXISTS idx_signals_date ON signals (trade_date)',
            'CREATE INDEX IF NOT EXISTS idx_div_ex ON dividend_calendar (ex_date)',
            'CREATE INDEX IF NOT EXISTS idx_pos_status ON positions (status, ts_code)',
        ];
    }

    /** @return list<string> */
    private function mysqlTables(): array
    {
        $sql = [];
        foreach ($this->sqliteTables() as $stmt) {
            if (str_starts_with($stmt, 'CREATE INDEX')) {
                $sql[] = str_replace('CREATE INDEX IF NOT EXISTS', 'CREATE INDEX', $stmt);
                continue;
            }
            $converted = str_replace('INTEGER PRIMARY KEY AUTOINCREMENT', 'BIGINT PRIMARY KEY AUTO_INCREMENT', $stmt);
            $converted = str_replace('TEXT PRIMARY KEY', 'VARCHAR(64) PRIMARY KEY', $converted);
            $converted = str_replace(' TEXT', ' VARCHAR(255)', $converted);
            $converted = str_replace('REAL', 'DOUBLE', $converted);
            $converted = str_replace('INTEGER', 'INT', $converted);
            $sql[] = $converted . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        }
        return $sql;
    }
}
