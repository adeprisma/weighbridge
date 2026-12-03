<?php

namespace App\Http\Controllers;

use App\Models\DeliveryNote;
use App\Models\SalesOrder;
use App\Models\Truck;
use App\Models\WeighbridgeTicket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class WeighbridgeController extends Controller
{
    public function index(): View
    {
        $tickets = WeighbridgeTicket::with(['salesOrder', 'truck', 'deliveryNote'])
            ->orderBy('id')
            ->get();

        $salesOrders = SalesOrder::orderBy('id')->get();
        $trucks = Truck::orderBy('id')->get();
        $deliveryNotes = DeliveryNote::with(['salesOrder', 'truck', 'weighbridgeTicket'])
            ->latest('issued_at')
            ->get();

        return view('weighbridge.index', compact('tickets', 'salesOrders', 'trucks', 'deliveryNotes'));
    }

    public function weigh(Request $request, WeighbridgeTicket $ticket): RedirectResponse
    {
        $validated = $request->validate([
            'gross_weight_kg' => ['required', 'numeric', 'gt:' . $ticket->tare_weight_kg],
        ]);

        if ($ticket->status !== WeighbridgeTicket::STATUS_PENDING) {
            return back()->with('error', 'Tiket ini tidak dalam status menunggu penimbangan.');
        }

        $grossWeight = (float) $validated['gross_weight_kg'];
        $netWeight = $grossWeight - $ticket->tare_weight_kg;
        $maxNetWeight = $ticket->truck->max_net_weight_kg;
        $isOverload = $netWeight > $maxNetWeight;
        $overloadKg = $isOverload ? $netWeight - $maxNetWeight : 0;

        $ticket->update([
            'gross_weight_kg' => $grossWeight,
            'net_weight_kg' => $netWeight,
            'is_overload' => $isOverload,
            'overload_kg' => $overloadKg,
            'status' => $isOverload
                ? WeighbridgeTicket::STATUS_OVERLOAD_HOLD
                : WeighbridgeTicket::STATUS_APPROVED,
            'weighed_at' => now(),
        ]);

        if ($isOverload) {
            return back()->with(
                'error',
                'Muatan overload sebesar ' . number_format($overloadKg) . ' kg (batas maksimal ' . number_format($maxNetWeight) . ' kg). Tiket ditahan dan harus bongkar sebagian lalu timbang ulang.'
            );
        }

        return back()->with('success', 'Penimbangan berhasil. Muatan aman dan tiket siap diterbitkan Surat Jalan.');
    }

    public function resolveOverload(Request $request, WeighbridgeTicket $ticket): RedirectResponse
    {
        $validated = $request->validate([
            'new_gross_weight_kg' => ['required', 'numeric', 'gt:' . $ticket->tare_weight_kg],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        if ($ticket->status !== WeighbridgeTicket::STATUS_OVERLOAD_HOLD) {
            return back()->with('error', 'Hanya tiket berstatus overload_hold yang dapat ditimbang ulang.');
        }

        $newGrossWeight = (float) $validated['new_gross_weight_kg'];
        $netWeight = $newGrossWeight - $ticket->tare_weight_kg;
        $maxNetWeight = $ticket->truck->max_net_weight_kg;
        $isOverload = $netWeight > $maxNetWeight;
        $overloadKg = $isOverload ? $netWeight - $maxNetWeight : 0;

        $ticket->update([
            'gross_weight_kg' => $newGrossWeight,
            'net_weight_kg' => $netWeight,
            'is_overload' => $isOverload,
            'overload_kg' => $overloadKg,
            'status' => $isOverload
                ? WeighbridgeTicket::STATUS_OVERLOAD_HOLD
                : WeighbridgeTicket::STATUS_APPROVED,
            'notes' => filled($validated['notes'] ?? null) ? $validated['notes'] : $ticket->notes,
            'weighed_at' => now(),
        ]);

        if ($isOverload) {
            return back()->with(
                'error',
                'Hasil timbang ulang masih overload sebesar ' . number_format($overloadKg) . ' kg. Bongkar muatan kembali hingga maksimal ' . number_format($maxNetWeight) . ' kg.'
            );
        }

        return back()->with('success', 'Timbang ulang berhasil. Muatan kini aman dan siap diterbitkan Surat Jalan tanpa membatalkan Sales Order.');
    }

    public function dispatch(WeighbridgeTicket $ticket): RedirectResponse
    {
        $result = DB::transaction(function () use ($ticket) {
            $lockedTicket = WeighbridgeTicket::whereKey($ticket->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedTicket->status === WeighbridgeTicket::STATUS_DISPATCHED || $lockedTicket->deliveryNote()->exists()) {
                return [
                    'ok' => false,
                    'message' => 'Surat Jalan untuk tiket ini sudah pernah diterbitkan.',
                ];
            }

            if (
                $lockedTicket->status !== WeighbridgeTicket::STATUS_APPROVED
                || $lockedTicket->is_overload
                || ($lockedTicket->net_weight_kg ?? 0) <= 0
            ) {
                return [
                    'ok' => false,
                    'message' => 'Surat Jalan ditolak. Truk belum lolos penimbangan atau masih dalam kondisi overload (ODOL).',
                ];
            }

            DeliveryNote::create([
                'delivery_number' => 'SJ-' . now()->format('YmdHis') . '-' . $lockedTicket->id,
                'weighbridge_ticket_id' => $lockedTicket->id,
                'sales_order_id' => $lockedTicket->sales_order_id,
                'truck_id' => $lockedTicket->truck_id,
                'dispatched_qty_kg' => $lockedTicket->net_weight_kg,
                'issued_at' => now(),
            ]);

            $lockedTicket->update([
                'status' => WeighbridgeTicket::STATUS_DISPATCHED,
            ]);

            $salesOrder = SalesOrder::whereKey($lockedTicket->sales_order_id)
                ->lockForUpdate()
                ->firstOrFail();

            $newShippedQty = $salesOrder->shipped_qty_kg + $lockedTicket->net_weight_kg;
            $salesOrder->update([
                'shipped_qty_kg' => $newShippedQty,
                'status' => $newShippedQty >= $salesOrder->ordered_qty_kg
                    ? SalesOrder::STATUS_COMPLETED
                    : SalesOrder::STATUS_PARTIALLY_SHIPPED,
            ]);

            return [
                'ok' => true,
                'message' => 'Surat Jalan berhasil diterbitkan.',
            ];
        });

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    public function update(Request $request, WeighbridgeTicket $ticket): RedirectResponse
    {
        if ($ticket->status === WeighbridgeTicket::STATUS_DISPATCHED) {
            return back()->with('error', 'Tiket yang sudah diterbitkan Surat Jalan tidak dapat diubah.');
        }

        $validated = $request->validate([
            'truck_id' => ['nullable', 'exists:trucks,id'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $updates = [
            'notes' => $validated['notes'] ?? null,
        ];

        if (! empty($validated['truck_id']) && (int) $validated['truck_id'] !== (int) $ticket->truck_id) {
            if ($ticket->status !== WeighbridgeTicket::STATUS_PENDING) {
                return back()->with('error', 'Armada truk hanya dapat diganti sebelum tiket ditimbang.');
            }

            $truck = Truck::findOrFail($validated['truck_id']);
            $updates['truck_id'] = $truck->id;
            $updates['tare_weight_kg'] = $truck->tare_weight_kg;
        }

        $ticket->update($updates);

        return back()->with('success', "Tiket {$ticket->ticket_number} berhasil diperbarui.");
    }
}
