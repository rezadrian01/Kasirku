<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItems;
use App\Models\Payment;
use App\Models\Product;
use App\Services\MidtransService;
use App\Support\OrderTotals;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class CheckoutController extends Controller
{
  private const SUCCESS = 'success';
  private const PENDING = 'pending';
  private const FAILED = 'failed';

  public function __construct(private MidtransService $midtransService)
  {
  }

  public function index()
  {
    return Inertia::render('customer/checkout/index');
  }

  public function processCheckout(Request $request)
  {
    $validated = $request->validate([
      'customer_name' => 'required|string|max:255',
      'table_number' => 'required|integer|min:1',
      'cart' => 'required|array|min:1',
      'cart.*.product.id' => 'required|exists:products,id',
      'cart.*.quantity' => 'required|integer|min:1',
      'cart.*.notes' => 'nullable|string|max:255',
    ]);

    $products = Product::whereIn('id', collect($validated['cart'])->pluck('product.id'))
      ->get()
      ->keyBy('id');

    // Persist the order first and commit, so no database locks are held
    // while we wait on the Midtrans API below.
    [$order, $payment, $lines, $totals] = DB::transaction(function () use ($validated, $products) {
      $order = Order::create([
        'customer_name' => $validated['customer_name'],
        'table_number' => $validated['table_number'],
        'status' => 'pending',
      ]);

      $lines = [];
      $subtotal = 0;

      foreach ($validated['cart'] as $cartItem) {
        $product = $products[$cartItem['product']['id']];
        $lineSubtotal = $product->price * $cartItem['quantity'];

        OrderItems::create([
          'order_id' => $order->id,
          'product_id' => $product->id,
          'quantity' => $cartItem['quantity'],
          'notes' => $cartItem['notes'] ?? null,
          'price' => $product->price,
          'subtotal' => $lineSubtotal,
        ]);

        $lines[] = [
          'id' => $product->id,
          'price' => (int) round($product->price),
          'quantity' => $cartItem['quantity'],
          'name' => mb_substr($product->name, 0, 50),
        ];
        $subtotal += $lineSubtotal;
      }

      $totals = OrderTotals::fromSubtotal($subtotal);

      $payment = Payment::create([
        'order_id' => $order->id,
        'amount' => $totals->total,
        'status' => 'pending',
        'payment_method' => 'midtrans',
        // Derived from the order's random public_id so it can't be guessed.
        'transaction_id' => 'KASIR-' . $order->public_id,
      ]);

      return [$order, $payment, $lines, $totals];
    });

    $params = [
      'transaction_details' => [
        'order_id' => $payment->transaction_id,
        'gross_amount' => (int) $totals->total,
      ],
      'customer_details' => [
        'first_name' => $validated['customer_name'],
      ],
      'item_details' => [
        ...$lines,
        [
          'id' => 'TAX',
          'price' => (int) $totals->tax,
          'quantity' => 1,
          'name' => OrderTotals::taxLabel(),
        ],
      ],
      'callbacks' => [
        'finish' => route('checkout.finish'),
        'unfinish' => route('checkout.unfinish'),
        'error' => route('checkout.error'),
      ],
    ];

    try {
      $snapToken = $this->midtransService->createSnapToken($params);
    } catch (\Throwable $e) {
      Log::error('Midtrans Snap token request failed', [
        'order_id' => $order->id,
        'error' => $e->getMessage(),
      ]);

      $payment->update(['status' => 'failed']);
      $order->update(['status' => 'cancelled']);

      return response()->json([
        'error' => 'Gagal menghubungi layanan pembayaran. Silakan coba lagi.',
      ], 502);
    }

    return response()->json([
      'snap_token' => $snapToken,
      'order_id' => $order->public_id,
      'payment_id' => $payment->id,
    ]);
  }

  public function paymentFinish(Request $request)
  {
    // Midtrans sends back its own order_id (our payment transaction_id).
    $payment = Payment::with('order')
      ->where('transaction_id', (string) $request->query('order_id'))
      ->first();

    return Inertia::render('customer/payment/finish', [
      'order_id' => $payment?->order?->public_id,
      'status' => $request->query('transaction_status'),
    ]);
  }

  public function paymentUnfinish(Request $request)
  {
    return Inertia::render('customer/payment/unfinish');
  }

  public function paymentError(Request $request)
  {
    return Inertia::render('customer/payment/error');
  }

  public function paymentNotification(Request $request)
  {
    try {
      // The SDK ignores the posted body's status and re-fetches the
      // transaction from Midtrans' API, so a forged POST can't mark an
      // order paid.
      $notification = $this->midtransService->notification();

      $this->applyTransactionStatus(
        $notification->transaction_status,
        $notification->payment_type,
        $notification->order_id,
        $notification->fraud_status
      );

      return response()->json(['status' => 'success']);
    } catch (\Throwable $e) {
      Log::error('Midtrans notification handling failed', ['error' => $e->getMessage()]);

      return response()->json(['status' => 'error'], 500);
    }
  }

  /**
   * Apply a Midtrans transaction status to the matching payment/order.
   *
   * Midtrans may deliver notifications more than once and out of order, so
   * this is idempotent: a completed payment is never moved back to pending
   * or failed, and only a still-pending order is cancelled.
   */
  public function applyTransactionStatus(string $transactionStatus, ?string $paymentType, string $orderId, ?string $fraudStatus): void
  {
    $outcome = $this->classify($transactionStatus, $paymentType, $fraudStatus);

    if ($outcome === null) {
      return;
    }

    DB::transaction(function () use ($outcome, $orderId) {
      $payment = Payment::where('transaction_id', $orderId)->lockForUpdate()->firstOrFail();

      if ($payment->status === 'completed') {
        return;
      }

      $order = Order::whereKey($payment->order_id)->lockForUpdate()->firstOrFail();

      if ($outcome === self::SUCCESS) {
        $payment->update(['status' => 'completed', 'paid_at' => now()]);
      } elseif ($outcome === self::FAILED) {
        $payment->update(['status' => 'failed']);

        if ($order->status === 'pending') {
          $order->update(['status' => 'cancelled']);
        }
      }
    });
  }

  private function classify(string $transactionStatus, ?string $paymentType, ?string $fraudStatus): ?string
  {
    return match ($transactionStatus) {
      'capture' => ($paymentType === 'credit_card' && $fraudStatus === 'challenge') ? self::PENDING : self::SUCCESS,
      'settlement' => self::SUCCESS,
      'pending' => self::PENDING,
      'deny', 'expire', 'cancel', 'failure' => self::FAILED,
      default => null,
    };
  }

  public function orderStatus(string $publicId)
  {
    return Inertia::render('customer/order/status', [
      'order' => $this->findCustomerOrder($publicId),
    ]);
  }

  public function checkOrderStatus(string $publicId)
  {
    return response()->json([
      'order' => $this->findCustomerOrder($publicId),
    ]);
  }

  private function findCustomerOrder(string $publicId): Order
  {
    return Order::with(['orderItems.product.photos', 'payment'])
      ->where('public_id', $publicId)
      ->firstOrFail();
  }
}
