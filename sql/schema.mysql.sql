-- MySQL 8.0 schema. Personal scale; daily_quotes is range-partitioned by year.
CREATE TABLE IF NOT EXISTS stocks (
  ts_code VARCHAR(16) PRIMARY KEY,
  symbol VARCHAR(12) NOT NULL,
  name VARCHAR(32) NOT NULL,
  exchange VARCHAR(8) NOT NULL,
  board_type VARCHAR(16) NOT NULL,
  is_index TINYINT NOT NULL DEFAULT 0,
  enabled TINYINT NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS daily_quotes (
  trade_date DATE NOT NULL,
  ts_code VARCHAR(16) NOT NULL,
  open DECIMAL(12,4), high DECIMAL(12,4), low DECIMAL(12,4), close DECIMAL(12,4),
  volume BIGINT, amount DECIMAL(20,2), pct_chg DECIMAL(10,4), pre_close DECIMAL(12,4),
  PRIMARY KEY (trade_date, ts_code),
  KEY idx_quotes_code (ts_code, trade_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
PARTITION BY RANGE (YEAR(trade_date)) (
  PARTITION p2018 VALUES LESS THAN (2019),
  PARTITION p2019 VALUES LESS THAN (2020),
  PARTITION p2020 VALUES LESS THAN (2021),
  PARTITION p2021 VALUES LESS THAN (2022),
  PARTITION p2022 VALUES LESS THAN (2023),
  PARTITION p2023 VALUES LESS THAN (2024),
  PARTITION p2024 VALUES LESS THAN (2025),
  PARTITION p2025 VALUES LESS THAN (2026),
  PARTITION p2026 VALUES LESS THAN (2027),
  PARTITION p2027 VALUES LESS THAN (2028),
  PARTITION pmax VALUES LESS THAN MAXVALUE
);

CREATE TABLE IF NOT EXISTS daily_execution_quotes (
  ts_code VARCHAR(16) NOT NULL, trade_date DATE NOT NULL,
  open DOUBLE NOT NULL, close DOUBLE NOT NULL, pre_close DOUBLE NOT NULL,
  PRIMARY KEY (ts_code, trade_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS valuation (
  trade_date DATE NOT NULL,
  ts_code VARCHAR(16) NOT NULL,
  pb DECIMAL(12,4), pe_ttm DECIMAL(12,4), div_yield DECIMAL(12,4),
  pb_pct_5y DECIMAL(8,4), pe_pct_5y DECIMAL(8,4), div_pct_5y DECIMAL(8,4),
  PRIMARY KEY (trade_date, ts_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS indicators (
  trade_date DATE NOT NULL,
  ts_code VARCHAR(16) NOT NULL,
  ma20 DOUBLE, ma30 DOUBLE, ma60 DOUBLE, ma120 DOUBLE,
  ema12 DOUBLE, ema30 DOUBLE,
  rsi14 DOUBLE, macd_dif DOUBLE, macd_dea DOUBLE, macd_hist DOUBLE,
  boll_mid DOUBLE, boll_upper DOUBLE, boll_lower DOUBLE,
  atr20 DOUBLE, vol_ma5 DOUBLE, volume_ratio DOUBLE, vol_pct_20d DOUBLE,
  weekly_trend VARCHAR(16), rs_slope_20d DOUBLE,
  PRIMARY KEY (trade_date, ts_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS price_levels (
  trade_date DATE NOT NULL,
  ts_code VARCHAR(16) NOT NULL,
  strong_support DOUBLE, strong_support_low DOUBLE, strong_support_high DOUBLE,
  weak_support DOUBLE, weak_support_low DOUBLE, weak_support_high DOUBLE,
  pivot DOUBLE, pivot_low DOUBLE, pivot_high DOUBLE,
  weak_resistance DOUBLE, weak_resistance_low DOUBLE, weak_resistance_high DOUBLE,
  strong_resistance DOUBLE, strong_resistance_low DOUBLE, strong_resistance_high DOUBLE,
  take_profit DOUBLE, stop_loss DOUBLE, atr20 DOUBLE,
  pivot_method VARCHAR(32), entry_ref DOUBLE, location_tag VARCHAR(64), caution VARCHAR(128),
  PRIMARY KEY (trade_date, ts_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sector_status (
  trade_date DATE PRIMARY KEY,
  index_code VARCHAR(16), close DOUBLE, ma60 DOUBLE, ma120 DOUBLE, ma60_slope DOUBLE,
  regime VARCHAR(16), vol_pct_20d DOUBLE, ret_60d DOUBLE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS capital_flow (
  trade_date DATE PRIMARY KEY,
  north_net DOUBLE, north_sum_5d DOUBLE, north_sum_20d DOUBLE,
  broad_etf_net DOUBLE, broad_etf_sum_5d DOUBLE,
  bank_etf_net DOUBLE, bank_etf_sum_5d DOUBLE,
  margin_bal DOUBLE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS macro_events (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  event_date DATE NOT NULL,
  event_type VARCHAR(32) NOT NULL,
  title VARCHAR(128) NOT NULL,
  actual_value VARCHAR(64), forecast_value VARCHAR(64), previous_value VARCHAR(64),
  source VARCHAR(32), note VARCHAR(255),
  UNIQUE KEY uniq_event (event_date, event_type, title)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dividend_calendar (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  ts_code VARCHAR(16) NOT NULL,
  year VARCHAR(8), record_date DATE, ex_date DATE, pay_date DATE,
  dps DOUBLE, source VARCHAR(32),
  UNIQUE KEY uniq_div (ts_code, ex_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS signals (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  ts_code VARCHAR(16) NOT NULL,
  trade_date DATE NOT NULL,
  direction VARCHAR(16) NOT NULL,
  quality_score INT NOT NULL,
  grade VARCHAR(16) NOT NULL,
  status VARCHAR(16) NOT NULL,
  trigger_price DOUBLE, position_pct DOUBLE, stop_price DOUBLE, take_profit_price DOUBLE,
  pb_pct DOUBLE, weekly_trend VARCHAR(16), sector_regime VARCHAR(16),
  flow_north DOUBLE, flow_etf DOUBLE,
  reasons_json JSON, levels_json JSON, annotations TEXT,
  components_json JSON, cold_start TINYINT NOT NULL DEFAULT 1,
  narrative TEXT, created_at DATETIME,
  UNIQUE KEY uniq_signal (ts_code, trade_date, direction)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS positions (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  ts_code VARCHAR(16) NOT NULL,
  status VARCHAR(16) NOT NULL,
  entry_date DATE, entry_price DOUBLE, weight DOUBLE, stop_price DOUBLE, peak_price DOUBLE,
  exit_date DATE, exit_price DOUBLE, exit_reason VARCHAR(32),
  manual TINYINT NOT NULL DEFAULT 0,
  stopped_until DATE,
  KEY idx_pos (status, ts_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS trade_plans (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  ts_code VARCHAR(16) NOT NULL, setup VARCHAR(20) NOT NULL, snapshot_date DATE NOT NULL,
  entry_low DOUBLE NOT NULL, entry_high DOUBLE NOT NULL, stop_price DOUBLE NOT NULL,
  target_first DOUBLE NOT NULL, target_second DOUBLE NOT NULL, trial_shares INT NOT NULL, max_shares INT NOT NULL,
  risk_budget DOUBLE NOT NULL, criteria VARCHAR(255) NOT NULL, status VARCHAR(12) NOT NULL, created_at VARCHAR(24) NOT NULL,
  KEY idx_trade_plans_code (ts_code, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS trade_fills (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  ts_code VARCHAR(16) NOT NULL, trade_date DATE NOT NULL, side VARCHAR(4) NOT NULL,
  shares INT NOT NULL, price DOUBLE NOT NULL, fees DOUBLE NOT NULL, plan_id BIGINT,
  note VARCHAR(200), request_key VARCHAR(48) NOT NULL UNIQUE,
  KEY idx_trade_fills_code (ts_code, trade_date, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS trade_report_events (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  ts_code VARCHAR(16) NOT NULL, event_date DATE NOT NULL, title VARCHAR(100) NOT NULL,
  source VARCHAR(180) NOT NULL, confirmed INT NOT NULL,
  UNIQUE (ts_code, event_date, title)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS signal_outcomes (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  signal_id BIGINT, ts_code VARCHAR(16), entry_date DATE, entry_price DOUBLE,
  exit_date DATE, exit_price DOUBLE, hold_days INT, pnl_pct DOUBLE,
  stopped TINYINT, tax_rate DOUBLE, after_tax_pct DOUBLE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS signal_health (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  ts_code VARCHAR(16) NOT NULL,
  strategy VARCHAR(32) NOT NULL,
  as_of_date DATE NOT NULL,
  sample_n INT, win_rate DOUBLE, payoff DOUBLE, expectancy DOUBLE,
  baseline_expectancy DOUBLE, decay_status VARCHAR(16), position_factor DOUBLE,
  UNIQUE KEY uniq_health (ts_code, strategy, as_of_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS feishu_push_tasks (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  msg_type VARCHAR(16), payload MEDIUMTEXT, status VARCHAR(16), attempts INT NOT NULL DEFAULT 0,
  max_attempts INT NOT NULL DEFAULT 3, next_retry_at DATETIME, last_error VARCHAR(255),
  created_at DATETIME, sent_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dingtalk_push_tasks (
  trade_date DATE NOT NULL PRIMARY KEY, payload MEDIUMTEXT NOT NULL, status VARCHAR(16) NOT NULL,
  attempts INT NOT NULL DEFAULT 0, next_retry_at DATETIME NOT NULL, last_error VARCHAR(255), sent_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS deepseek_narratives (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  kind VARCHAR(16), ref_key VARCHAR(80), trade_date DATE, content_json JSON,
  source VARCHAR(16), created_at DATETIME,
  UNIQUE KEY uniq_narr (ref_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS backtest_results (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  name VARCHAR(128), strategy VARCHAR(32), params_json JSON, start_date DATE, end_date DATE,
  metrics_json JSON, equity_json JSON, groups_json JSON, created_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS settings (
  k VARCHAR(64) PRIMARY KEY,
  v TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS operation_logs (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  created_at DATETIME, category VARCHAR(32), action VARCHAR(32), result VARCHAR(16), detail TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS watchlist (
  ts_code VARCHAR(16) PRIMARY KEY,
  sort_order INT NOT NULL DEFAULT 0,
  note VARCHAR(255), created_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fundamentals (
  ts_code VARCHAR(16) NOT NULL,
  report_date DATE NOT NULL,
  roe DOUBLE, npl_ratio DOUBLE, provision DOUBLE, nim DOUBLE,
  PRIMARY KEY (ts_code, report_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
