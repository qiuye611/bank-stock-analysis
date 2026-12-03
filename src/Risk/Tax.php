<?php
declare(strict_types=1);

namespace Bank\Risk;

final class Tax
{
    /** A 股红利税：持有不足 1 个月 20%，1 个月至 1 年 10%，超过 1 年 0%。 */
    public static function rate(int $holdingDays): float
    {
        if ($holdingDays < 30) {
            return 0.20;
        }
        if ($holdingDays <= 365) {
            return 0.10;
        }
        return 0.0;
    }

    public static function rateForDates(string $entryDate, string $exitDate): float
    {
        $entry = new \DateTimeImmutable($entryDate);
        $exit = new \DateTimeImmutable($exitDate);
        $monthStart = $entry->modify('first day of this month');
        $day = (int) $entry->format('j');
        $nextMonth = $monthStart->modify('+1 month');
        $nextYear = $monthStart->modify('+1 year');
        $monthEnd = $nextMonth->setDate((int) $nextMonth->format('Y'), (int) $nextMonth->format('n'), min($day, (int) $nextMonth->format('t')));
        $yearEnd = $nextYear->setDate((int) $nextYear->format('Y'), (int) $nextYear->format('n'), min($day, (int) $nextYear->format('t')));
        return $exit <= $monthEnd ? 0.20 : ($exit <= $yearEnd ? 0.10 : 0.0);
    }

    public static function rateLabel(int $holdingDays): string
    {
        $rate = self::rate($holdingDays);
        if ($rate >= 0.20) {
            return '20%（持有不足1个月）';
        }
        if ($rate >= 0.10) {
            return '10%（持有1个月至1年）';
        }
        return '0%（持有超过1年）';
    }

    /**
     * 盈亏平衡填权幅度 = (交易成本 + 税负) / 除权前股价。
     * 交易成本按往返佣金、卖出印花税、双边滑点与冲击估算。
     * @param array<string,float> $cost
     * @return array<string,float|string|int>
     */
    public static function assess(float $price, float $dps, int $holdingDays, int $shares, array $cost): array
    {
        $price = max($price, 0.0001);
        $rate = self::rate($holdingDays);
        $gross = $dps * $shares;
        $tax = $gross * $rate;
        $net = $gross - $tax;
        $tradePerShare = $price * (
            ($cost['commission'] ?? 0) * 2
            + ($cost['stamp'] ?? 0)
            + ($cost['slippage'] ?? 0) * 2
            + ($cost['impact'] ?? 0)
        );
        $taxPerShare = $dps * $rate;
        $breakeven = ($tradePerShare + $taxPerShare) / $price;
        $advice = self::advice($holdingDays, $breakeven);
        return [
            'rate' => $rate,
            'rate_label' => self::rateLabel($holdingDays),
            'gross' => $gross,
            'tax' => $tax,
            'net' => $net,
            'breakeven' => $breakeven * 100,
            'advice' => $advice,
            'holding_days' => $holdingDays,
        ];
    }

    public static function holdingNote(?int $daysToEx): string
    {
        if ($daysToEx === null) {
            return '暂无即将到来的除权日';
        }
        if ($daysToEx < 0) {
            return '已过除权日 ' . abs($daysToEx) . ' 天';
        }
        if ($daysToEx < 30) {
            return '距除权日 ' . $daysToEx . ' 天，短期持有税负 20%，建议除权后再评估';
        }
        if ($daysToEx <= 365) {
            return '距除权日 ' . $daysToEx . ' 天，税率 10%，可考虑持有至除权后';
        }
        return '距除权日 ' . $daysToEx . ' 天';
    }

    private static function advice(int $holdingDays, float $breakeven): string
    {
        if ($holdingDays < 30) {
            return '持有不足1个月，税负20%。若预估填权幅度低于 ' . number_format($breakeven * 100, 2) . '%，抢权不划算，建议除权后观察';
        }
        if ($holdingDays <= 365) {
            return '税率10%。盈亏平衡填权幅度 ' . number_format($breakeven * 100, 2) . '%，除权后观察 3–5 日再评估';
        }
        return '持有已超过1年，分红免税，分红收益完整';
    }
}
