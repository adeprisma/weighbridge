<?php

namespace App\Http\Controllers;

use App\Models\SalesOrder;
use App\Models\Truck;
use App\Models\WeighbridgeTicket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalesOrderController extends Controller
{
    public function createNextTicket(Request $request, SalesOrder $salesOrder): RedirectResponse
    {
        $validated = $request->validate([
            'truck_id' => ['required', 'exists:trucks,id'],
        ]);

        $result = DB::transaction(function () use ($salesOrder, $validated) {
            $lockedSalesOrder = SalesOrder::whereKey($salesOrder->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedSalesOrder->status === SalesOrder::STATUS_COMPLETED
                || $lockedSalesOrder->remaining_qty_kg <= 0
            ) {
                return [
                    'ok' => false,
                    'message' => 'Sales Order sudah terpenuhi seluruhnya, tidak dapat membuat tiket baru.',
                ];
            }

            $truck = Truck::findOrFail($validated['truck_id']);

            $sequence = (WeighbridgeTicket::max('id') ?? 0) + 1;
            do {
                $ticketNumber = 'WB-' . now()->format('Y') . '-' . str_pad((string) $sequence, 3, '0', STR_PAD_LEFT);
                $sequence++;
            } while (WeighbridgeTicket::where('ticket_number', $ticketNumber)->exists());

            WeighbridgeTicket::create([
                'ticket_number' => $ticketNumber,
                'sales_order_id' => $lockedSalesOrder->id,
                'truck_id' => $truck->id,
                'tare_weight_kg' => $truck->tare_weight_kg,
                'status' => WeighbridgeTicket::STATUS_PENDING,
                'notes' => 'Ritase lanjutan untuk sisa muatan ' . number_format($lockedSalesOrder->remaining_qty_kg) . ' kg.',
            ]);

            return [
                'ok' => true,
                'message' => "Tiket {$ticketNumber} berhasil dibuat untuk ritase lanjutan.",
            ];
        });

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    public function update(Request $request, SalesOrder $salesOrder): RedirectResponse
    {
        if ($salesOrder->status === SalesOrder::STATUS_COMPLETED) {
            return back()->with('error', "Sales Order {$salesOrder->so_number} sudah selesai (completed) dan tidak dapat diubah.");
        }

        $validated = $request->validate([
            'customer_name' => ['required', 'string', 'max:255'],
            'item_name' => ['required', 'string', 'max:255'],
            'ordered_qty_kg' => ['required', 'numeric', 'min:' . max(1, $salesOrder->shipped_qty_kg)],
        ]);

        $newOrderedQty = (float) $validated['ordered_qty_kg'];
        $status = $salesOrder->status;

        if ($salesOrder->shipped_qty_kg > 0) {
            $status = $salesOrder->shipped_qty_kg >= $newOrderedQty
                ? SalesOrder::STATUS_COMPLETED
                : SalesOrder::STATUS_PARTIALLY_SHIPPED;
        }

        $salesOrder->update([
            'customer_name' => $validated['customer_name'],
            'item_name' => $validated['item_name'],
            'ordered_qty_kg' => $newOrderedQty,
            'status' => $status,
        ]);

        return back()->with('success', "Sales Order {$salesOrder->so_number} berhasil diperbarui.");
    }

    public function cancel(SalesOrder $salesOrder): RedirectResponse
    {
        if (in_array($salesOrder->status, [
            SalesOrder::STATUS_PROCESSED,
            SalesOrder::STATUS_PARTIALLY_SHIPPED,
            SalesOrder::STATUS_COMPLETED,
        ], true)) {
            return back()->with(
                'error',
                "Sales Order {$salesOrder->so_number} berstatus {$salesOrder->status} dan tidak boleh dibatalkan sesuai aturan operasional."
            );
        }

        return back()->with('error', "Sales Order {$salesOrder->so_number} tidak dapat dibatalkan.");
    }
}
