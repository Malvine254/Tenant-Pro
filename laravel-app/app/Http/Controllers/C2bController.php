<?php

namespace App\Http\Controllers;

use App\Services\C2bSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class C2bController extends Controller
{
    public function validation(Request $request): JsonResponse
    {
        Log::channel('single')->info('C2B validation received', ['payload' => $request->all()]);

        return $this->accepted();
    }

    public function confirmation(Request $request, C2bSettlementService $settlement): JsonResponse
    {
        Log::channel('single')->info('C2B confirmation received', [
            'TransID' => $request->input('TransID'),
            'TransAmount' => $request->input('TransAmount'),
            'BillRefNumber' => $request->input('BillRefNumber'),
            'MSISDN' => $request->input('MSISDN'),
            'BusinessShortCode' => $request->input('BusinessShortCode'),
        ]);

        // Safaricom must always get an acceptance, even if our matching fails.
        try {
            $settlement->settle($request->all());
        } catch (\Throwable $error) {
            Log::error('C2B settlement failed', ['TransID' => $request->input('TransID'), 'error' => $error->getMessage()]);
        }

        return $this->accepted();
    }

    private function accepted(): JsonResponse
    {
        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
