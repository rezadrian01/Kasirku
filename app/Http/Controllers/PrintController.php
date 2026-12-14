<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Support\OrderTotals;
use Illuminate\Http\Request;
use Mike42\Escpos\Printer;
use Mike42\Escpos\PrintConnectors\FilePrintConnector;

class PrintController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'order_id' => 'required|integer|exists:orders,id',
            'paid' => 'nullable|numeric|min:0',
        ]);

        $order = Order::with(['orderItems.product', 'payment'])->findOrFail($validated['order_id']);
        $paid = isset($validated['paid']) ? (float) $validated['paid'] : null;

        $result = $this->printReceipt($this->formatOrderToText($order, $paid));

        if ($result['success']) {
            return response()->json(['message' => 'Print job initiated'], 200);
        }

        return response()->json(['error' => $result['message']], 500);
    }

    /**
     * Build the receipt body from the stored order, never from client input,
     * so the printed totals always match what was charged.
     */
    private function formatOrderToText(Order $order, ?float $paid): string
    {
        $formattedText = "";

        foreach ($order->orderItems as $item) {
            $name = $item->product->name ?? 'Produk';
            $formattedText .= $name . " (" . $item->quantity . "x)|" . $this->rupiah($item->subtotal) . "\n";
        }

        $totals = OrderTotals::fromSubtotal($order->orderItems->sum('subtotal'));

        $formattedText .= "SUMMARY\n";
        $formattedText .= "Subtotal|" . $this->rupiah($totals->subtotal) . "\n";
        $formattedText .= OrderTotals::taxLabel() . "|" . $this->rupiah($totals->tax) . "\n";
        $formattedText .= "TOTAL|" . $this->rupiah($totals->total) . "\n";

        if ($paid !== null && $paid > 0) {
            $formattedText .= "PAYMENT\n";
            $formattedText .= "Bayar|" . $this->rupiah($paid) . "\n";
            $formattedText .= "Kembali|" . $this->rupiah(max(0, $paid - $totals->total)) . "\n";
        }

        return $formattedText;
    }

    private function rupiah(float|int|string $amount): string
    {
        return "Rp " . number_format((float) $amount, 0, ',', '.');
    }

    private function printReceipt($text)
    {
        try {
            $connector = new FilePrintConnector(config('pos.printer.device'));
            $printer = new Printer($connector);

            // Header
            $this->printHeader($printer);

            // Content (text dari parameter)
            $this->printContent($printer, $text);

            // Footer
            $this->printFooter($printer);

            $printer->cut();
            $printer->close();

            return [
                'success' => true,
                'message' => 'Printed successfully'
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => $e->getMessage()
            ];
        }
    }

    private function printHeader($printer)
    {
        // Logo or brand name
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->selectPrintMode(Printer::MODE_DOUBLE_WIDTH | Printer::MODE_DOUBLE_HEIGHT);
        $printer->text(mb_strtoupper(config('pos.store.name')) . "\n");
        $printer->selectPrintMode();

        // Tagline
        $printer->text("Point of Sale System\n");
        $printer->text("================================\n");

        // Store info
        $printer->setJustification(Printer::JUSTIFY_LEFT);
        foreach (['address' => 'Alamat', 'phone' => 'Telp', 'email' => 'Email'] as $key => $label) {
            if ($value = config("pos.store.$key")) {
                $printer->text("$label: $value\n");
            }
        }

        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->text("================================\n");

        // Date and time with Indonesia timezone
        $printer->setJustification(Printer::JUSTIFY_LEFT);
        $datetime = new \DateTime('now', new \DateTimeZone('Asia/Jakarta'));
        $printer->text("Tanggal: " . $datetime->format('d/m/Y H:i:s') . " WIB\n");
        $printer->text("Kasir: " . (auth()->user()?->name ?? '-') . "\n");
        $printer->text("--------------------------------\n\n");
    }

    private function printContent($printer, $text)
    {
        // Content area
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->selectPrintMode(Printer::MODE_EMPHASIZED);
        $printer->text("DETAIL TRANSAKSI\n");
        $printer->selectPrintMode();
        $printer->text("--------------------------------\n");

        // Main content from parameter with proper formatting
        $printer->setJustification(Printer::JUSTIFY_LEFT);

        // Parse items with separator |
        $lines = explode("\n", $text);
        $summaryStarted = false;

        foreach ($lines as $lineIndex => $line) {
            $line = trim($line);
            if (empty($line)) continue;

            // Check if summary section starts
            if ($line === "SUMMARY") {
                $summaryStarted = true;
                $printer->text("--------------------------------\n");
                continue;
            }

            // Check if payment section starts
            if ($line === "PAYMENT") {
                $printer->text("--------------------------------\n");
                continue;
            }

            if (strpos($line, '|') !== false) {
                $parts = explode('|', $line);
                $leftSide = trim($parts[0]);
                $rightSide = trim($parts[1]);

                // If in summary section and item is TOTAL, make it bold
                if ($summaryStarted && strpos($leftSide, 'TOTAL') !== false) {
                    $printer->selectPrintMode(Printer::MODE_EMPHASIZED);
                    $this->printFormattedLine($printer, $leftSide . ":", $rightSide);
                    $printer->selectPrintMode();
                } else {
                    $this->printFormattedLine($printer, $leftSide . ":", $rightSide);
                }
            } else {
                $printer->text($line . "\n");
            }
        }

        $printer->text("--------------------------------\n\n");
    }

    private function printFooter($printer)
    {
        // Thank you message
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->text("Terima kasih atas kunjungan Anda\n");
        $printer->text("Barang yang sudah dibeli\n");
        $printer->text("tidak dapat dikembalikan\n\n");

        // QR Code atau info tambahan
        if ($footer = config('pos.store.footer')) {
            $printer->text($footer . "\n\n");
        }

        // Separator
        $printer->text("================================\n");
        $printer->text("Powered by KASIRKU POS v1.0\n");
        $printer->text("================================\n\n");
    }

    private function printFormattedLine($printer, $item, $price, $width = 32)
    {
        $priceLength = strlen($price);
        $maxItemLength = $width - $priceLength - 1; // 1 space minimum

        // If item name fits in one line
        if (strlen($item) <= $maxItemLength) {
            $spacesNeeded = $width - strlen($item) - $priceLength;
            if ($spacesNeeded < 1) $spacesNeeded = 1;

            $printer->text($item . str_repeat(' ', $spacesNeeded) . $price . "\n");
        } else {
            // Item name is too long, wrap to multiple lines
            $words = explode(' ', $item);
            $currentLine = '';
            $lines = [];

            foreach ($words as $word) {
                if (strlen($currentLine . ' ' . $word) <= $maxItemLength) {
                    $currentLine .= ($currentLine ? ' ' : '') . $word;
                } else {
                    if ($currentLine) {
                        $lines[] = $currentLine;
                        $currentLine = $word;
                    } else {
                        // Single word is too long, truncate it
                        $lines[] = substr($word, 0, $maxItemLength - 3) . '...';
                        $currentLine = '';
                    }
                }
            }
            if ($currentLine) {
                $lines[] = $currentLine;
            }

            // Print all lines except the last one (without price)
            for ($i = 0; $i < count($lines) - 1; $i++) {
                $printer->text($lines[$i] . "\n");
            }

            // Print last line with price aligned to the right
            $lastLine = $lines[count($lines) - 1];
            $spacesNeeded = $width - strlen($lastLine) - $priceLength;
            if ($spacesNeeded < 1) $spacesNeeded = 1;

            $printer->text($lastLine . str_repeat(' ', $spacesNeeded) . $price . "\n");
        }
    }
}
