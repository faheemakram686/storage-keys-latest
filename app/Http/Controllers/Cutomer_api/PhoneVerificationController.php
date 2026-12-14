<?php

namespace App\Http\Controllers\Cutomer_api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Services\Auth\PhoneVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Verify the signed-in customer's mobile number with an SMS code. */
class PhoneVerificationController extends Controller
{
    public function __construct(private PhoneVerification $verification)
    {
    }

    public function sendOtp(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['phone' => 'required|string|max:40']);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->respond($this->verification->sendCode($this->contact($request), (string) $request->input('phone')));
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['code' => 'required|digits:6']);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->respond($this->verification->verifyCode($this->contact($request), (string) $request->input('code')));
    }

    private function contact(Request $request): Contact
    {
        return Contact::with('customer')->findOrFail($request->user()->id);
    }

    private function respond(array $result): JsonResponse
    {
        $response = response()->json($result['body'], $result['status']);
        if (!empty($result['retry_after'])) {
            $response->header('Retry-After', (string) $result['retry_after']);
        }

        return $response;
    }

    private function invalid(array $errors): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'validation error', 'errors' => $errors], 422);
    }
}
