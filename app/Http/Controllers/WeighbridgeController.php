<?php

namespace App\Http\Controllers;

use App\Models\DeliveryNote;
use App\Models\SalesOrder;
use App\Models\Truck;
use App\Models\WeighbridgeTicket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
        $request->validate([
            'gross_weight_kg' => ['required', 'numeric', 'gt:'.$ticket->tare_weight_kg],
        ]);

        if ($ticket->status !== WeighbridgeTicket::STATUS_PENDING) {
            return back()->with('error', 'Tiket tidak dapat ditimbang pada status saat ini.');
        }

        $grossWeight = (float) $request->input('gross_weight_kg');
        $netWeight = $grossWeight - $ticket->tare_weight_kg;
        $overloadKg = max(0, $netWeight - $ticket->truck->max_net_weight_kg);

        $ticket->update([
            'gross_weight_kg' => $grossWeight,
            'net_weight_kg' => $netWeight,
            'is_overload' => $overloadKg > 0,
            'overload_kg' => $overloadKg,
            'status' => $overloadKg > 0
                ? WeighbridgeTicket::STATUS_OVERLOAD_HOLD
                : WeighbridgeTicket::STATUS_APPROVED,
            'weighed_at' => now(),
        ]);

        return back()->with($overloadKg > 0 ? 'error' : 'success', $overloadKg > 0
            ? 'Muatan melebihi batas truk; tiket ditahan untuk timbang ulang.'
            : 'Penimbangan lolos dan tiket siap diterbitkan.');
    }

    public function resolveOverload(Request $request, WeighbridgeTicket $ticket): RedirectResponse
    {
        $request->validate([
            'new_gross_weight_kg' => ['required', 'numeric', 'gt:'.$ticket->tare_weight_kg],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        if ($ticket->status !== WeighbridgeTicket::STATUS_OVERLOAD_HOLD) {
            return back()->with('error', 'Hanya tiket overload yang dapat ditimbang ulang.');
        }

        $grossWeight = (float) $request->input('new_gross_weight_kg');
        $netWeight = $grossWeight - $ticket->tare_weight_kg;
        $overloadKg = max(0, $netWeight - $ticket->truck->max_net_weight_kg);

        $ticket->update([
            'gross_weight_kg' => $grossWeight,
            'net_weight_kg' => $netWeight,
            'is_overload' => $overloadKg > 0,
            'overload_kg' => $overloadKg,
            'status' => $overloadKg > 0
                ? WeighbridgeTicket::STATUS_OVERLOAD_HOLD
                : WeighbridgeTicket::STATUS_APPROVED,
            'notes' => trim(implode("\n", array_filter([$ticket->notes, $request->input('notes')]))),
            'weighed_at' => now(),
        ]);

        return back()->with($overloadKg > 0 ? 'error' : 'success', $overloadKg > 0
            ? 'Muatan masih melebihi batas truk; tiket tetap ditahan.'
            : 'Timbang ulang lolos dan tiket siap diterbitkan.');
    }

    public function dispatch(WeighbridgeTicket $ticket): RedirectResponse
    {
        $result = DB::transaction(function () use ($ticket): ?string {
            $lockedTicket = WeighbridgeTicket::query()->lockForUpdate()->findOrFail($ticket->id);
            $salesOrder = SalesOrder::query()->lockForUpdate()->findOrFail($lockedTicket->sales_order_id);

            if ($lockedTicket->status !== WeighbridgeTicket::STATUS_APPROVED || $lockedTicket->is_overload || $lockedTicket->deliveryNote()->exists()) {
                return 'Tiket harus lolos penimbangan dan belum memiliki Surat Jalan.';
            }

            $netWeight = (float) $lockedTicket->net_weight_kg;
            if ($netWeight <= 0 || $netWeight > $lockedTicket->truck->max_net_weight_kg) {
                return 'Berat bersih tidak aman untuk diterbitkan.';
            }

            $remainingQty = $salesOrder->ordered_qty_kg - $salesOrder->shipped_qty_kg;
            if ($netWeight > $remainingQty) {
                return 'Berat muatan melebihi sisa pesanan Sales Order.';
            }

            DeliveryNote::create([
                'delivery_number' => 'SJ-'.Str::uuid(),
                'weighbridge_ticket_id' => $lockedTicket->id,
                'sales_order_id' => $lockedTicket->sales_order_id,
                'truck_id' => $lockedTicket->truck_id,
                'dispatched_qty_kg' => $netWeight,
                'issued_at' => now(),
            ]);

            $lockedTicket->update(['status' => WeighbridgeTicket::STATUS_DISPATCHED]);
            $newShippedQty = $salesOrder->shipped_qty_kg + $netWeight;
            $salesOrder->update([
                'shipped_qty_kg' => $newShippedQty,
                'status' => $newShippedQty >= $salesOrder->ordered_qty_kg
                    ? SalesOrder::STATUS_COMPLETED
                    : SalesOrder::STATUS_PARTIALLY_SHIPPED,
            ]);

            return null;
        });

        if ($result !== null) {
            return back()->with('error', $result);
        }

        return back()->with('success', 'Surat Jalan berhasil diterbitkan.');
    }
}
