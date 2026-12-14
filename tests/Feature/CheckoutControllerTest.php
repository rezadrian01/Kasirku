<?php

use App\Http\Controllers\CheckoutController;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Services\MidtransService;

function fakeMidtransService(string $token = 'fake-snap-token'): void
{
    $mock = Mockery::mock(MidtransService::class);
    $mock->shouldReceive('createSnapToken')->andReturn($token);
    app()->instance(MidtransService::class, $mock);
}

test('checkout requires customer name, table number and cart', function () {
    fakeMidtransService();

    $response = $this->postJson('/checkout/process', []);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors(['customer_name', 'table_number', 'cart']);
});

test('checkout creates order, order items and a pending payment', function () {
    fakeMidtransService('snap-token-123');

    $product = Product::factory()->create(['price' => 20000]);

    $response = $this->postJson('/checkout/process', [
        'customer_name' => 'Budi',
        'table_number' => 5,
        'cart' => [
            ['product' => ['id' => $product->id], 'quantity' => 2, 'notes' => 'Pedas'],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonStructure(['snap_token', 'order_id', 'payment_id']);
    $response->assertJson(['snap_token' => 'snap-token-123']);

    $order = Order::where('public_id', $response->json('order_id'))->firstOrFail();
    expect($order->customer_name)->toBe('Budi');
    expect($order->table_number)->toBe(5);
    expect($order->status)->toBe('pending');

    $item = $order->orderItems->first();
    expect($item->quantity)->toBe(2);
    expect((float) $item->price)->toBe(20000.0);
    expect((float) $item->subtotal)->toBe(40000.0);

    $expectedTax = 40000 * config('pos.tax_rate');
    $payment = $order->payment;
    expect($payment->status)->toBe('pending');
    expect((float) $payment->amount)->toBe(40000 + $expectedTax);
});

test('checkout rounds fractional tax to whole IDR instead of truncating', function () {
    fakeMidtransService();

    // 33333 * 0.1 = 3333.3 — truncating (int) would give 3333, losing 0.3.
    $product = Product::factory()->create(['price' => 33333]);

    $response = $this->postJson('/checkout/process', [
        'customer_name' => 'Wati',
        'table_number' => 1,
        'cart' => [
            ['product' => ['id' => $product->id], 'quantity' => 1],
        ],
    ]);

    $response->assertOk();

    $order = Order::where('public_id', $response->json('order_id'))->firstOrFail();
    $expectedTax = round(33333 * config('pos.tax_rate'));

    expect((float) $order->payment->amount)->toBe(33333 + $expectedTax);
});

test('midtrans settlement status marks payment completed and order pending', function () {
    fakeMidtransService();
    $order = Order::factory()->create(['status' => 'pending']);
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'status' => 'pending',
        'transaction_id' => 'KASIR-TEST-1',
    ]);

    app(CheckoutController::class)
        ->applyTransactionStatus('settlement', 'bank_transfer', 'KASIR-TEST-1', null);

    expect($payment->fresh()->status)->toBe('completed');
    expect($payment->fresh()->paid_at)->not->toBeNull();
    expect($order->fresh()->status)->toBe('pending');
});

test('midtrans expire status marks payment failed and cancels the order', function () {
    fakeMidtransService();
    $order = Order::factory()->create(['status' => 'pending']);
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'status' => 'pending',
        'transaction_id' => 'KASIR-TEST-2',
    ]);

    app(CheckoutController::class)
        ->applyTransactionStatus('expire', 'bank_transfer', 'KASIR-TEST-2', null);

    expect($payment->fresh()->status)->toBe('failed');
    expect($order->fresh()->status)->toBe('cancelled');
});

test('midtrans notification route accepts posts without a CSRF token', function () {
    // Re-enable CSRF checking that the test suite normally bypasses.
    $this->withMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);

    $order = Order::factory()->create(['status' => 'pending']);
    Payment::factory()->create([
        'order_id' => $order->id,
        'status' => 'pending',
        'transaction_id' => 'KASIR-WEBHOOK',
    ]);

    $notification = new class {
        public $transaction_status = 'settlement';
        public $payment_type = 'qris';
        public $order_id = 'KASIR-WEBHOOK';
        public $fraud_status = null;
    };
    $mock = Mockery::mock(MidtransService::class);
    $mock->shouldReceive('notification')->andReturn($notification);
    app()->instance(MidtransService::class, $mock);

    $this->postJson('/checkout/notification', ['order_id' => 'KASIR-WEBHOOK'])
        ->assertOk()
        ->assertJson(['status' => 'success']);

    expect($order->payment->fresh()->status)->toBe('completed');
});

test('late failure notifications do not undo a completed payment', function () {
    $order = Order::factory()->create(['status' => 'pending']);
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'status' => 'pending',
        'transaction_id' => 'KASIR-IDEMP',
    ]);
    $controller = app(CheckoutController::class);

    $controller->applyTransactionStatus('settlement', 'qris', 'KASIR-IDEMP', null);
    $paidAt = $payment->fresh()->paid_at;

    $controller->applyTransactionStatus('expire', 'qris', 'KASIR-IDEMP', null);
    $controller->applyTransactionStatus('settlement', 'qris', 'KASIR-IDEMP', null);

    expect($payment->fresh()->status)->toBe('completed');
    expect($payment->fresh()->paid_at->equalTo($paidAt))->toBeTrue();
    expect($order->fresh()->status)->toBe('pending');
});

test('a failed payment does not cancel an order staff already completed', function () {
    $order = Order::factory()->create(['status' => 'completed']);
    Payment::factory()->create([
        'order_id' => $order->id,
        'status' => 'pending',
        'transaction_id' => 'KASIR-DONE',
    ]);

    app(CheckoutController::class)->applyTransactionStatus('cancel', 'qris', 'KASIR-DONE', null);

    expect($order->fresh()->status)->toBe('completed');
});

test('customer order pages are reached by public id, not sequential id', function () {
    $order = Order::factory()->create();

    $this->get("/order/{$order->id}/status")->assertNotFound();
    $this->get("/order/{$order->id}/check")->assertNotFound();
    $this->get('/order/' . \Illuminate\Support\Str::uuid() . '/check')->assertNotFound();

    $this->getJson("/order/{$order->public_id}/check")
        ->assertOk()
        ->assertJsonPath('order.id', $order->id);
});

test('checkout uses an unguessable midtrans order id', function () {
    fakeMidtransService();
    $product = Product::factory()->create(['price' => 10000]);

    $response = $this->postJson('/checkout/process', [
        'customer_name' => 'Ani',
        'table_number' => 2,
        'cart' => [['product' => ['id' => $product->id], 'quantity' => 1]],
    ])->assertOk();

    $order = Order::where('public_id', $response->json('order_id'))->firstOrFail();
    expect($order->payment->transaction_id)->toBe('KASIR-' . $order->public_id);
});

test('a midtrans outage cancels the order and hides the internal error', function () {
    $mock = Mockery::mock(MidtransService::class);
    $mock->shouldReceive('createSnapToken')->andThrow(new Exception('secret server key rejected'));
    app()->instance(MidtransService::class, $mock);
    $product = Product::factory()->create();

    $response = $this->postJson('/checkout/process', [
        'customer_name' => 'Ani',
        'table_number' => 2,
        'cart' => [['product' => ['id' => $product->id], 'quantity' => 1]],
    ]);

    $response->assertStatus(502);
    expect($response->getContent())->not->toContain('secret server key');

    $order = Order::latest('id')->firstOrFail();
    expect($order->status)->toBe('cancelled');
    expect($order->payment->status)->toBe('failed');
});

test('payment finish page resolves the midtrans order id to the public order id', function () {
    $order = Order::factory()->create();
    Payment::factory()->create(['order_id' => $order->id, 'transaction_id' => 'KASIR-' . $order->public_id]);

    $this->get('/checkout/finish?order_id=KASIR-' . $order->public_id . '&transaction_status=settlement')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('order_id', $order->public_id));
});
