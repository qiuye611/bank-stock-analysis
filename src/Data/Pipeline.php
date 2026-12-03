<?php
declare(strict_types=1);

namespace Bank\Data;

use Bank\Ai\Narrator;
use Bank\Db;
use Bank\Factors\Calculator;
use Bank\Health\Monitor;
use Bank\Logger;
use Bank\Push\DingTalk;
use Bank\Push\Feishu;
use Bank\Settings;
use Bank\Signal\Engine;

final class Pipeline
{
    public function __construct(
        private Db $db,
        private Settings $settings,
        private Logger $logger
    ) {
    }

    /** @param list<string> $steps */
    public function run(array $steps, ?callable $progress = null, ?string $closeDate = null, array $suspended = []): array
    {
        $say = function (string $message) use ($progress): void {
            if ($progress) {
                $progress($message);
            }
        };
        $this->status('running', $steps);
        $report = [];
        try {
            if (in_array('all', $steps, true) || in_array('quotes', $steps, true)) {
                $say('拉取日线行情');
                $source = new EastMoney($this->db);
                $adjustment = $this->settings->quoteAdjustment();
                $report['quotes'] = $source->syncQuotes($say, $closeDate, $suspended, $adjustment);
                $this->logger->info('data', 'quotes', json_encode($report['quotes'], JSON_UNESCAPED_UNICODE));
                if ($closeDate !== null) {
                    $report['coverage'] = $source->closeCoverage($closeDate, $suspended, $adjustment);
                    $report['coverage']['ready'] = $report['coverage']['ready']
                        && !in_array('BK0475', $report['quotes']['failed'], true);
                }
            }
            $token = trim((string) $this->settings->get('data.tushare_token', ''));
            $preferTushare = $token !== '' && in_array((string) $this->settings->get('data.source', 'auto'), ['auto', 'tushare'], true);
            if (in_array('all', $steps, true) || in_array('valuation', $steps, true)) {
                $say('拉取估值');
                if ($preferTushare) {
                    $report['valuation'] = ['rows' => (new Tushare($this->db, $token))->syncValuation($say), 'source' => 'tushare'];
                } else {
                    $report['valuation'] = (new EastMoney($this->db))->syncValuation($say);
                }
                $this->logger->info('data', 'valuation', json_encode($report['valuation'], JSON_UNESCAPED_UNICODE));
            }
            if (in_array('all', $steps, true) || in_array('dividend', $steps, true)) {
                $say('拉取分红除权');
                if ($preferTushare) {
                    $report['dividend'] = ['rows' => (new Tushare($this->db, $token))->syncDividends()];
                } else {
                    $report['dividend'] = (new EastMoney($this->db))->syncDividends($say);
                }
                $this->logger->info('data', 'dividend', json_encode($report['dividend'], JSON_UNESCAPED_UNICODE));
            }
            if (in_array('all', $steps, true) || in_array('macro', $steps, true)) {
                $say('拉取宏观事件');
                $report['macro'] = (new EastMoney($this->db))->syncMacro($say);
                $this->logger->info('data', 'macro', json_encode($report['macro'], JSON_UNESCAPED_UNICODE));
            }
            if (in_array('all', $steps, true) || in_array('flow', $steps, true)) {
                $say('拉取资金流');
                $report['flow'] = (new EastMoney($this->db))->syncCapitalFlow($say);
                $this->logger->info('data', 'flow', json_encode($report['flow'], JSON_UNESCAPED_UNICODE));
            }
            if (isset($report['coverage']) && !$report['coverage']['ready']) {
                $this->logger->write('pipeline', 'daily_close', 'waiting', json_encode($report['coverage'], JSON_UNESCAPED_UNICODE));
                $this->status('waiting', $report);
                $say('收盘行情尚未齐全，等待下次重试');
                return $report;
            }
            if (in_array('all', $steps, true) || in_array('factors', $steps, true)) {
                $say('计算指标、估值分位、板块状态与七级价格带');
                $report['factors'] = (new Calculator($this->db))->rebuild($this->settings);
                $this->logger->info('factor', 'rebuild', json_encode($report['factors'], JSON_UNESCAPED_UNICODE));
                $say('指标完成');
            }
            if (in_array('all', $steps, true) || in_array('signals', $steps, true)) {
                $say('运行信号引擎');
                $engine = new Engine($this->db, $this->settings);
                $report['signals'] = $closeDate === null
                    ? $engine->runLatest(true)
                    : ['dates' => 1, 'signals' => $engine->runDate($closeDate), 'last' => $closeDate];
                $this->logger->info('signal', 'run', json_encode($report['signals'], JSON_UNESCAPED_UNICODE));
            }
            $last = (string) ($closeDate ?? $report['signals']['last'] ?? $this->db->value("SELECT MAX(trade_date) FROM daily_quotes WHERE ts_code <> 'BK0475'"));
            if ($last && (in_array('all', $steps, true) || in_array('narrative', $steps, true))) {
                $say('生成叙述');
                $narrator = new Narrator($this->db, $this->settings);
                $report['narrative'] = [
                    'signals' => $narrator->narrateSignals($last),
                    'daily' => $narrator->dailySummary($last),
                ];
            }
            if ($last && (in_array('all', $steps, true) || in_array('health', $steps, true))) {
                $say('更新信号健康与组合回撤');
                $monitor = new Monitor($this->db, $this->settings);
                $report['health'] = $monitor->refresh($last);
                $report['portfolio'] = $monitor->portfolio($last);
            }
            if ($last && (in_array('all', $steps, true) || in_array('push', $steps, true))) {
                $say('组装飞书推送');
                $feishu = new Feishu($this->db, $this->settings);
                $report['queued'] = $feishu->enqueueDaily($last);
                $report['push'] = $feishu->sendPending();
                $this->logger->info('push', 'feishu', json_encode($report['push'], JSON_UNESCAPED_UNICODE));
                if ($this->settings->enabled('dingtalk.enabled')) {
                    $say('推送钉钉机器人');
                    $report['dingtalk'] = (new DingTalk($this->db, $this->settings))->publish($last);
                    $delivery = $report['dingtalk'];
                    $this->logger->write('push', 'dingtalk', $delivery['failed'] ? 'error' : 'ok', json_encode($delivery, JSON_UNESCAPED_UNICODE));
                }
            }
            $this->status('done', $report);
            $say('完成');
            return $report;
        } catch (\Throwable $e) {
            $this->logger->error('pipeline', 'run', $e->getMessage());
            $this->status('error', ['message' => $e->getMessage()]);
            throw $e;
        }
    }

    public function seedDemo(): int
    {
        $stocks = $this->db->all('SELECT ts_code, sort_order FROM stocks WHERE is_index = 0 ORDER BY sort_order LIMIT 12');
        $dates = [];
        $cursor = strtotime('2024-01-02');
        $end = strtotime('2026-11-28');
        while ($cursor <= $end) {
            $w = (int) date('N', $cursor);
            if ($w <= 5) {
                $dates[] = date('Y-m-d', $cursor);
            }
            $cursor += 86400;
        }
        mt_srand(20241203);
        $saved = 0;
        $index = 1000.0;
        $this->db->transaction(function () use ($stocks, $dates, &$saved, &$index): void {
            $prices = [];
            foreach ($stocks as $stock) {
                $prices[$stock['ts_code']] = 4 + ((int) $stock['sort_order'] % 9) * 1.3;
            }
            foreach ($dates as $date) {
                $index = max(100, $index * (1 + (mt_rand(-80, 90) / 10000)));
                $this->db->upsert('daily_quotes', [
                    'trade_date' => $date,
                    'ts_code' => 'BK0475',
                    'open' => round($index * 0.998, 2),
                    'high' => round($index * 1.01, 2),
                    'low' => round($index * 0.99, 2),
                    'close' => round($index, 2),
                    'volume' => 100000000,
                    'amount' => $index * 1000000,
                    'pct_chg' => null,
                    'pre_close' => null,
                ], ['trade_date', 'ts_code']);
                $saved++;
                foreach ($prices as $code => $price) {
                    $shock = mt_rand(-120, 130) / 10000;
                    $open = $price * (1 + mt_rand(-30, 30) / 10000);
                    $close = max(0.5, $price * (1 + $shock));
                    $high = max($open, $close) * (1 + mt_rand(0, 40) / 10000);
                    $low = min($open, $close) * (1 - mt_rand(0, 40) / 10000);
                    $this->db->upsert('daily_quotes', [
                        'trade_date' => $date,
                        'ts_code' => $code,
                        'open' => round($open, 2),
                        'high' => round($high, 2),
                        'low' => round($low, 2),
                        'close' => round($close, 2),
                        'volume' => mt_rand(8000000, 40000000),
                        'amount' => $close * mt_rand(8000000, 40000000),
                        'pct_chg' => ($close / $price - 1) * 100,
                        'pre_close' => round($price, 4),
                    ], ['trade_date', 'ts_code']);
                    $pb = 0.45 + (mt_rand(0, 40) / 100);
                    $this->db->upsert('valuation', [
                        'trade_date' => $date,
                        'ts_code' => $code,
                        'pb' => round($pb, 4),
                        'pe_ttm' => round(4 + $pb * 6, 4),
                        'div_yield' => round(4.5 + mt_rand(-10, 10) / 10, 4),
                        'pb_pct_5y' => null,
                        'pe_pct_5y' => null,
                        'div_pct_5y' => null,
                    ], ['trade_date', 'ts_code']);
                    $prices[$code] = $close;
                    $saved++;
                }
                $north = mt_rand(-30, 40) * 1e8;
                $this->db->upsert('capital_flow', [
                    'trade_date' => $date,
                    'north_net' => $north,
                    'north_sum_5d' => $north * 3,
                    'north_sum_20d' => $north * 8,
                    'broad_etf_net' => $north / 10,
                    'broad_etf_sum_5d' => $north / 5,
                    'bank_etf_net' => $north / 20,
                    'bank_etf_sum_5d' => $north / 8,
                    'margin_bal' => null,
                ], ['trade_date']);
            }
        });
        $this->logger->info('data', 'demo', 'rows ' . $saved);
        return $saved;
    }

    private function status(string $state, mixed $detail): void
    {
        $path = root_path() . '/storage/pipeline.status.json';
        file_put_contents($path, json_encode([
            'state' => $state,
            'at' => date('Y-m-d H:i:s'),
            'detail' => $detail,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}
