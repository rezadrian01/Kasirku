<?php

use App\Models\Order;
use App\Models\OrderItems;
use App\Models\Product;
use App\Models\User;

beforeEach(function () {
    $this->device = tempnam(sys_get_temp_dir(), 'receipt');
    config(['pos.printer.device' => $this->device, 'pos.tax_rate' => 0.1]);
    $this->actingAs(User::factory()->admin()->create(['name' => 'Siti']));
});

afterEach(function () {
    @unlink($this->device);
});

test('receipt is built from the stored order, not client-sent prices', function () {
    $order = Order::factory()->create();
    $product = Product::factory()->create(['name' => 'Nasi Goreng', 'price' => 15000]);
    OrderItems::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'quantity' => 2,
    ]);

    // A later menu price change must not affect an existing order's receipt.
    $product->update(['price' => 99999]);

    $this->postJson('/admin/print', [
        'order_id' => $order->id,
        'paid' => 50000,
        // Ignored: the old API trusted these.
        'items' => [['name' => 'Nasi Goreng', 'quantity' => 2, 'price' => 1]],
    ])->assertOk();

    $receipt = file_get_contents($this->device);
    expect($receipt)
        ->toContain('Nasi Goreng (2x)')
        ->toContain('Rp 30.000')   // subtotal from the stored order
        ->toContain('Rp 3.000')    // 10% tax
        ->toContain('Rp 33.000')   // total
        ->toContain('Rp 17.000')   // change from 50.000
        ->toContain('Kasir: Siti')
        ->not->toContain('30,000'); // the old hard-coded placeholder
});

test('print requires an existing order', function () {
    $this->postJson('/admin/print', ['order_id' => 999999])->assertStatus(422);
    $this->postJson('/admin/print', [])->assertStatus(422);
});
