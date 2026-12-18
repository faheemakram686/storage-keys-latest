<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactSocialAccount;
use App\Services\Auth\SocialSignIn;
use App\Services\Auth\SocialTokenVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Website: "Continue with Google" on the customer login and register pages.
 *
 * Google's button (Google Identity Services) signs the visitor in and hands
 * the page an ID token, which the page posts here with the CSRF token. The
 * token is checked like the app's, and SocialSignIn finds, links or creates
 * the account, so a customer uses the same Google account on the app and
 * the website. A new customer first chooses Personal or Business.
 */
class CustomerGoogleLoginController extends Controller
{
    use RedirectsCustomerHome;

    /** Session key for a verified Google identity waiting for an account type. */
    private const PENDING = 'customer_google_signup';

    /** How long a verified identity may wait for the account type, in minutes. */
    private const PENDING_MINUTES = 15;

    public function __construct()
    {
        $this->middleware('guest:contact');
    }

    public function login(Request $request, SocialTokenVerifier $verifier, SocialSignIn $signIn)
    {
        $request->validate(['credential' => ['required', 'string', 'max:8192']]);

        $provider = ContactSocialAccount::PROVIDER_GOOGLE;
        if (!$verifier->isConfigured($provider)) {
            return $this->failed('Google sign-in is not available right now. Please sign in with your email and password.');
        }

        try {
            $identity = $verifier->verify($provider, (string) $request->input('credential'));
        } catch (\RuntimeException $e) {
            Log::info('Website Google sign-in rejected', ['reason' => $e->getMessage()]);

            return $this->failed('We could not verify your Google sign-in. Please try again.');
        }

        $outcome = $signIn->resolve($provider, $identity);

        if ($outcome['result'] === SocialSignIn::ACCOUNT_TYPE_REQUIRED) {
            $request->session()->put(self::PENDING, [
                'identity' => $identity,
                'profile' => $outcome['profile'],
                'expires_at' => now()->addMinutes(self::PENDING_MINUTES)->timestamp,
            ]);

            return redirect()->route('customer.google.account-type');
        }

        return $this->finish($request, $outcome);
    }

    /** "Personal or Business" for a new customer who signed in with Google. */
    public function accountTypeForm(Request $request)
    {
        $pending = $this->pending($request);
        if (!$pending) {
            return $this->failed('Your Google sign-in has expired. Please continue with Google again.');
        }

        return view('ui.pages.customer.google-account-type', ['profile' => $pending['profile']]);
    }

    public function createAccount(Request $request, SocialSignIn $signIn)
    {
        $pending = $this->pending($request);
        if (!$pending) {
            return $this->failed('Your Google sign-in has expired. Please continue with Google again.');
        }

        $data = $request->validate([
            'customer_type' => ['required', 'in:individual,company'],
            'company_name' => ['required_if:customer_type,company', 'nullable', 'string', 'max:150'],
        ], [
            'company_name.required_if' => 'Please enter your company name.',
        ]);

        $outcome = $signIn->resolve(ContactSocialAccount::PROVIDER_GOOGLE, $pending['identity'], [
            'account_type' => $data['customer_type'],
            'company_name' => $data['company_name'] ?? null,
        ]);
        $request->session()->forget(self::PENDING);

        return $this->finish($request, $outcome);
    }

    private function finish(Request $request, array $outcome)
    {
        if ($outcome['result'] === SocialSignIn::EMAIL_REQUIRED) {
            return $this->failed('Your Google account did not share a verified email address. Please sign up with your email instead.');
        }
        if ($outcome['result'] === SocialSignIn::DISABLED || !$outcome['contact'] instanceof Contact) {
            return $this->failed('This account is disabled. Please contact StorageKeys support.');
        }

        Auth::guard('contact')->login($outcome['contact'], true);
        $request->session()->regenerate();

        $redirect = $this->redirectCustomerHome($request);

        return $outcome['is_new']
            ? $redirect->with('status', 'Welcome to StorageKeys! Your account has been created.')
            : $redirect;
    }

    /** The verified identity waiting for an account type, if it has not expired. */
    private function pending(Request $request): ?array
    {
        $pending = $request->session()->get(self::PENDING);
        if (!is_array($pending) || ($pending['expires_at'] ?? 0) < now()->timestamp) {
            $request->session()->forget(self::PENDING);

            return null;
        }

        return $pending;
    }

    private function failed(string $message)
    {
        return redirect()->route('customer.login')->withErrors(['google' => $message]);
    }
}
