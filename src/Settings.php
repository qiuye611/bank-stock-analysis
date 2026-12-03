<?php
declare(strict_types=1);

namespace Bank;

final class Settings
{
    /** @var array<string, string> */
    private array $cache = [];

    public function __construct(private Db $db)
    {
        $this->reload();
    }

    public function reload(): void
    {
        $this->cache = [];
        foreach ($this->db->all('SELECT k, v FROM settings') as $row) {
            $this->cache[(string) $row['k']] = (string) $row['v'];
        }
    }

    public function get(string $key, ?string $default = null): ?string
    {
        return $this->cache[$key] ?? $default;
    }

    public function getFloat(string $key, float $default): float
    {
        $value = $this->get($key);
        return is_numeric($value) ? (float) $value : $default;
    }

    public function getInt(string $key, int $default): int
    {
        $value = $this->get($key);
        return is_numeric($value) ? (int) $value : $default;
    }

    public function enabled(string $key, bool $default = false): bool
    {
        $value = $this->get($key);
        if ($value === null) {
            return $default;
        }
        return $value === '1' || $value === 'true' || $value === 'on';
    }

    public function quoteAdjustment(): int
    {
        return match (strtolower(trim((string) $this->get('data.adjust')))) {
            'hfq', '2' => 2,
            'raw', 'none', 'bfq', '0' => 0,
            default => 1,
        };
    }

    public function set(string $key, string $value): void
    {
        $this->db->upsert('settings', ['k' => $key, 'v' => $value], ['k']);
        $this->cache[$key] = $value;
    }

    public function setMany(array $pairs): void
    {
        $this->db->transaction(function () use ($pairs): void {
            foreach ($pairs as $key => $value) {
                $this->db->upsert('settings', ['k' => (string) $key, 'v' => (string) $value], ['k']);
                $this->cache[(string) $key] = (string) $value;
            }
        });
    }

    /** @return array<string, float|int|string> */
    public function strategyParams(): array
    {
        return [
            'ma_trend' => $this->getInt('strategy.ma_trend', 120),
            'ma_mid' => $this->getInt('strategy.ma_mid', 60),
            'ma_pullback' => $this->getInt('strategy.ma_pullback', 30),
            'ma_short' => $this->getInt('strategy.ma_short', 20),
            'rsi_low' => $this->getFloat('strategy.rsi_low', 30),
            'rsi_high' => $this->getFloat('strategy.rsi_high', 70),
            'atr_stop' => $this->getFloat('strategy.atr_stop', 2.0),
            'k_weak' => $this->getFloat('strategy.k_weak', 0.3),
            'k_strong' => $this->getFloat('strategy.k_strong', 0.5),
            'cooldown' => $this->getInt('strategy.cooldown', 5),
            'quality_min' => $this->getInt('strategy.quality_min', 2),
            'position_cap' => $this->getFloat('strategy.position_cap', 0.25),
            'position_floor' => $this->getFloat('strategy.position_floor', 0.02),
            'kelly_p' => $this->getFloat('strategy.kelly_p', 0.35),
            'kelly_b' => $this->getFloat('strategy.kelly_b', 3.0),
            'trail_dd' => $this->getFloat('strategy.trail_dd', 0.08),
            'day_dd' => $this->getFloat('strategy.day_dd', 0.03),
            'month_dd' => $this->getFloat('strategy.month_dd', 0.08),
            'pullback_band' => $this->getFloat('strategy.pullback_band', 0.01),
            'volume_boost' => $this->getFloat('strategy.volume_boost', 1.2),
            'vol_low' => $this->getFloat('strategy.vol_low', 30),
            'vol_high' => $this->getFloat('strategy.vol_high', 90),
            'pb_block' => $this->getFloat('strategy.pb_block', 70),
            'pb_bonus' => $this->getFloat('strategy.pb_bonus', 30),
            'level_hold_days' => $this->getInt('strategy.level_hold_days', 5),
        ];
    }

    /** @return array<string, float> */
    public function costParams(): array
    {
        return [
            'commission' => $this->getFloat('cost.commission', 0.00025),
            'stamp' => $this->getFloat('cost.stamp', 0.0005),
            'slippage' => $this->getFloat('cost.slippage', 0.001),
            'impact' => $this->getFloat('cost.impact', 0.0005),
            'limit_pct' => $this->getFloat('cost.limit_pct', 0.10),
        ];
    }
}
