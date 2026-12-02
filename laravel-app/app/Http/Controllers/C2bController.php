<?php

namespace App\Http\Controllers;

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

    public function confirmation(Request $request): JsonResponse
    {
        Log::channel('single')->info('C2B confirmation received', [
            'TransID' => $request->input('TransID'),
            'TransAmount' => $request->input('TransAmount'),
            'BillRefNumber' => $request->input('BillRefNumber'),
            'MSISDN' => $request->input('MSISDN'),
            'BusinessShortCode' => $request->input('BusinessShortCode'),
        ]);

        return $this->accepted();
    }

    private function accepted(): JsonResponse
    {
        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
