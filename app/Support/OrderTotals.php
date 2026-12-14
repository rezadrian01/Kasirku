<?php

namespace App\Support;

/**
 * Single place where subtotal → tax → total is calculated, so checkout,
 * admin orders and printed receipts always agree. Amounts are whole IDR.
 */
final class OrderTotals
{
    public function __construct(
        public readonly float $subtotal,
        public readonly float $tax,
        public readonly float $total,
    ) {}

    public static function fromSubtotal(float|int|string $subtotal): self
    {
        $subtotal = round((float) $subtotal);
        $tax = round($subtotal * self::taxRate());

        return new self($subtotal, $tax, $subtotal + $tax);
    }

    public static function taxRate(): float
    {
        return (float) config('pos.tax_rate');
    }

    public static function taxLabel(): string
    {
        return 'Pajak ('.rtrim(rtrim(number_format(self::taxRate() * 100, 2, '.', ''), '0'), '.').'%)';
    }
}
