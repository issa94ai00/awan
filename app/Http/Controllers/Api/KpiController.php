<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\KpiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KpiController extends Controller
{
    public function index(Request $request, KpiService $kpis): JsonResponse
    {
        $data = $request->validate([
            'days' => 'sometimes|integer|min:7|max:365',
            'dead_stock_days' => 'sometimes|integer|min:30|max:730',
        ]);

        return response()->json($kpis->all($data['days'] ?? 90, $data['dead_stock_days'] ?? 90));
    }
}
