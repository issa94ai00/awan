<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PurchaseReceiptDraft;
use Illuminate\Http\Request;

class PurchaseReceiptDraftController extends Controller
{
    private function mine(Request $request)
    {
        return PurchaseReceiptDraft::where('user_id', $request->user()->id);
    }

    private function row(PurchaseReceiptDraft $d, bool $withPayload = false): array
    {
        return [
            'id' => $d->id,
            'supplier_id' => $d->supplier_id,
            'supplier_name' => $d->supplier?->name,
            'items_count' => $d->items_count,
            'updated_at' => $d->updated_at?->toIso8601String(),
        ] + ($withPayload ? ['payload' => $d->payload] : []);
    }

    private function fill(Request $request): array
    {
        $data = $request->validate(['form' => 'required|array']);
        $form = $data['form'];
        $supplierId = $form['supplier_id'] ?? null;

        return [
            'supplier_id' => $supplierId && \App\Models\Supplier::whereKey($supplierId)->exists() ? $supplierId : null,
            'items_count' => count($form['items'] ?? []),
            'payload' => $form,
        ];
    }

    public function index(Request $request)
    {
        $rows = $this->mine($request)->with('supplier:id,name')->latest('updated_at')->get();

        return response()->json(['data' => $rows->map(fn ($d) => $this->row($d))]);
    }

    public function show(Request $request, $id)
    {
        return response()->json(['data' => $this->row($this->mine($request)->findOrFail($id), true)]);
    }

    public function store(Request $request)
    {
        $d = PurchaseReceiptDraft::create($this->fill($request) + ['user_id' => $request->user()->id]);

        return response()->json(['data' => $this->row($d)], 201);
    }

    public function update(Request $request, $id)
    {
        $d = $this->mine($request)->findOrFail($id);
        $d->update($this->fill($request));

        return response()->json(['data' => $this->row($d)]);
    }

    public function destroy(Request $request, $id)
    {
        $this->mine($request)->where('id', $id)->delete();

        return response()->json(['message' => 'deleted']);
    }
}
