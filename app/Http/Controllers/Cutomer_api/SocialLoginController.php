<?php

namespace App\Http\Controllers\Cutomer_api;

use App\Http\Controllers\Controller;
use App\Models\ContactSocialAccount;
use App\Services\Auth\SocialSignIn;
use App\Services\Auth\SocialTokenVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Mobile API: sign in with Google or Apple.
 *
 * The app signs the user in with the provider's SDK and sends the ID token
 * here. We verify it, and SocialSignIn finds, links or creates the account
 * (shared with the website). A new account needs account_type: without it
 * the answer is 422 ACCOUNT_TYPE_REQUIRED and nothing is created, so the app
 * can ask "Personal or Business" and send the same id_token again.
 */
class SocialLoginController extends Controller
{
    public function login(Request $request, SocialTokenVerifier $verifier, SocialSignIn $signIn)
    {
        $validator = Validator::make($request->all(), [
            'provider' => 'required|in:' . implode(',', ContactSocialAccount::PROVIDERS),
            'id_token' => 'required|string|max:8192',
            // Apple sends the name to the app only on the first sign-in.
            'first_name' => 'nullable|string|max:100',
            'last_name' => 'nullable|string|max:100',
            // Used only when this sign-in creates the account, as in /customer/register.
            'account_type' => 'nullable|in:individual,company',
            'company_name' => 'required_if:account_type,company|nullable|string|max:150',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $provider = $request->input('provider');
        if (!$verifier->isConfigured($provider)) {
            return response()->json([
                'status' => false,
                'message' => ucfirst($provider) . ' sign-in is not available yet.',
                'error_code' => 'SOCIAL_LOGIN_NOT_CONFIGURED',
            ], 503);
        }

        try {
            $identity = $verifier->verify($provider, $request->input('id_token'));
        } catch (\RuntimeException $e) {
            Log::info('Customer social login rejected', ['provider' => $provider, 'reason' => $e->getMessage()]);

            return response()->json([
                'status' => false,
                'message' => 'Could not verify your ' . ucfirst($provider) . ' sign-in. Please try again.',
                'error_code' => 'INVALID_SOCIAL_TOKEN',
            ], 401);
        }

        $outcome = $signIn->resolve($provider, $identity, $request->only(['account_type', 'company_name', 'first_name', 'last_name']));

        if ($outcome['result'] === SocialSignIn::EMAIL_REQUIRED) {
            return response()->json([
                'status' => false,
                'message' => 'Your ' . ucfirst($provider) . ' account did not share a verified email address.',
                'error_code' => 'SOCIAL_EMAIL_REQUIRED',
            ], 422);
        }
        if ($outcome['result'] === SocialSignIn::DISABLED) {
            return $this->disabledResponse();
        }
        if ($outcome['result'] === SocialSignIn::ACCOUNT_TYPE_REQUIRED) {
            // Nothing is created yet: the app asks "Personal or Business",
            // then sends the same id_token again with account_type.
            return response()->json([
                'status' => false,
                'message' => 'Please choose a personal or business account.',
                'error_code' => 'ACCOUNT_TYPE_REQUIRED',
                'profile' => $outcome['profile'],
            ], 422);
        }

        $contact = $outcome['contact'];
        $isNew = $outcome['is_new'];
        $contact->load('customer');
        $hasPassword = !empty($contact->getRawOriginal('password'));
        $contact->setAttribute('has_password', $hasPassword);

        return response()->json([
            'user' => $contact,
            'status' => true,
            'message' => $isNew ? 'Account created successfully' : 'Customer Logged In Successfully',
            'token' => $contact->createToken('API TOKEN')->plainTextToken,
            'is_new_user' => $isNew,
            // Same value as is_new_user, kept for builds that read it.
            'is_new_account' => $isNew,
            'has_password' => $hasPassword,
        ], 200);
    }

    private function disabledResponse()
    {
        return response()->json([
            'status' => false,
            'message' => 'This account is disabled. Please contact StorageKeys support.',
            'error_code' => 'ACCOUNT_DISABLED',
        ], 403);
    }
}
