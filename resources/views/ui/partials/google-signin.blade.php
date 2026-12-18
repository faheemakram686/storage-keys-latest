{{--
    "Continue with Google" for the website (Google Identity Services).
    Google signs the visitor in, then skGoogleCredential() posts the ID token
    to customer.google with the CSRF token. Hidden when no web client ID is set.
--}}
@php $googleWebClientId = (string) config('services.google_signin.web_client_id'); @endphp
@if ($googleWebClientId !== '')
    <div class="ca-social">
        <form method="POST" action="{{ route('customer.google') }}" id="skGoogleForm">
            @csrf
            <input type="hidden" name="credential" id="skGoogleCredential">
        </form>
        <div id="g_id_onload"
             data-client_id="{{ $googleWebClientId }}"
             data-callback="skGoogleCredential"
             data-auto_prompt="false"
             data-context="{{ $context ?? 'signin' }}"
             data-ux_mode="popup"></div>
        <div class="g_id_signin ca-google-btn"
             data-type="standard"
             data-theme="outline"
             data-size="large"
             data-shape="pill"
             data-text="continue_with"
             data-logo_alignment="center"
             data-width="320"></div>
        <div class="ca-or"><span>or {{ ($context ?? 'signin') === 'signup' ? 'sign up' : 'sign in' }} with email</span></div>
    </div>
    <script>
        function skGoogleCredential(response) {
            if (!response || !response.credential) return;
            document.getElementById('skGoogleCredential').value = response.credential;
            document.getElementById('skGoogleForm').submit();
        }
    </script>
    <script src="https://accounts.google.com/gsi/client" async defer></script>
@endif
