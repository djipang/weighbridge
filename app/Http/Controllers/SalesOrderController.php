<?php

namespace App\Http\Controllers;

use App\Models\SalesOrder;
use App\Models\Truck;
use App\Models\WeighbridgeTicket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SalesOrderController extends Controller
{
    public function createNextTicket(Request $request, SalesOrder $salesOrder): RedirectResponse
    {
        $request->validate([
            'truck_id' => ['required', 'exists:trucks,id'],
        ]);

        $created = DB::transaction(function () use ($salesOrder, $request): bool {
            $lockedSalesOrder = SalesOrder::query()->lockForUpdate()->findOrFail($salesOrder->id);

            if ($lockedSalesOrder->status === SalesOrder::STATUS_COMPLETED || $lockedSalesOrder->remaining_qty_kg <= 0) {
                return false;
            }

            $truck = Truck::findOrFail($request->integer('truck_id'));
            WeighbridgeTicket::create([
                'ticket_number' => 'WB-'.now()->format('Ymd').'-'.Str::upper(Str::random(8)),
                'sales_order_id' => $lockedSalesOrder->id,
                'truck_id' => $truck->id,
                'tare_weight_kg' => $truck->tare_weight_kg,
                'status' => WeighbridgeTicket::STATUS_PENDING,
            ]);

            return true;
        });

        return $created
            ? back()->with('success', 'Tiket timbang lanjutan berhasil dibuat.')
            : back()->with('error', 'Sales Order sudah terpenuhi seluruhnya.');
    }
}
