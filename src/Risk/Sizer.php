<?php
declare(strict_types=1);

namespace Bank\Risk;

final class Sizer
{
    /**
     * 半凯利 × ATR 修正 × 估值梯度，单名硬上下限。
     * @return array{fraction:float,kelly:float,multiplier:float,cold:bool}
     */
    public static function compute(
        float $winRate,
        float $payoff,
        float $atrTarget,
        float $atrCurrent,
        ?float $pbPct,
        float $cap = 0.25,
        float $floor = 0.02,
        float $healthFactor = 1.0,
        bool $cold = true
    ): array {
        $payoff = max($payoff, 0.0001);
        $kelly = 0.5 * ($winRate * ($payoff + 1) - 1) / $payoff;
        $atrRatio = ($atrCurrent > 0 && $atrTarget > 0) ? ($atrTarget / $atrCurrent) : 1.0;
        $atrRatio = min(max($atrRatio, 0.5), 1.8);
        $multiplier = self::valuationMultiplier($pbPct);
        $fraction = $kelly * $atrRatio * $multiplier * max($healthFactor, 0);
        if ($fraction > $cap) {
            $fraction = $cap;
        }
        if ($fraction < $floor) {
            $fraction = $healthFactor <= 0 ? 0.0 : $floor;
        }
        return [
            'fraction' => $fraction,
            'kelly' => $kelly,
            'multiplier' => $multiplier,
            'cold' => $cold,
        ];
    }

    public static function valuationMultiplier(?float $pbPct): float
    {
        if ($pbPct === null) {
            return 1.0;
        }
        if ($pbPct < 30) {
            return 1.2;
        }
        if ($pbPct < 50) {
            return 1.0;
        }
        if ($pbPct < 70) {
            return 0.7;
        }
        return 0.3;
    }
}
