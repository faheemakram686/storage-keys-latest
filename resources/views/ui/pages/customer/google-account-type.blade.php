@extends('ui.layouts.frontend')
@section('title', '| Create Account')
@section('metaTitle', 'Create Account | StorageKeys')
@section('metaDescription', 'Finish creating your StorageKeys account.')

@section('content')
<div class="sk-home">

    <section class="ps-hero">
        <div class="sk-container">
            <div class="ps-crumb">
                <a href="{{ url('/') }}">Home</a>
                <i class="fas fa-chevron-right" aria-hidden="true"></i>
                <span>Create Account</span>
            </div>
            <span class="sk-eyebrow" style="color:#ffcf9e;">Customer Account</span>
            <h1>One last <span>step</span></h1>
            <p class="lead">Tell us whether this account is for you or for a company.</p>
        </div>
    </section>

    <section class="sk-section" style="background:var(--sk-soft);">
        <div class="sk-container">
            <div class="ca-auth-grid sk-reveal in">
                <div class="ca-auth-card">
                    <h2>Personal or business?</h2>
                    <p>We will create your StorageKeys account with your Google account.</p>

                    <div class="ca-google-who">
                        <i class="fab fa-google" aria-hidden="true"></i>
                        <div>
                            <strong>{{ trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? '')) }}</strong>
                            <span>{{ $profile['email'] ?? '' }}</span>
                        </div>
                    </div>

                    @if ($errors->any())
                        <div class="ca-alert ca-alert-error">
                            <ul>
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <form method="POST" action="{{ route('customer.google.create') }}" class="ca-auth-form">
                        @csrf
                        <div class="ca-type-toggle" role="radiogroup" aria-label="Account type">
                            <div class="ca-type-option">
                                <input type="radio" name="customer_type" id="type_individual" value="individual" {{ old('customer_type', 'individual') === 'individual' ? 'checked' : '' }}>
                                <label for="type_individual">Individual</label>
                            </div>
                            <div class="ca-type-option">
                                <input type="radio" name="customer_type" id="type_company" value="company" {{ old('customer_type') === 'company' ? 'checked' : '' }}>
                                <label for="type_company">Company</label>
                            </div>
                        </div>

                        <div class="ca-field" id="company_name_field" hidden>
                            <label for="company_name">Company name</label>
                            <input id="company_name" type="text" name="company_name" value="{{ old('company_name') }}" placeholder="Your company name" autocomplete="organization">
                        </div>

                        <button type="submit" class="sk-btn sk-btn-primary">
                            <i class="fas fa-user-plus" aria-hidden="true"></i> Create Account
                        </button>

                        <p class="ca-agree">
                            By creating an account, you agree to our
                            <a href="{{ url('/privacy-policy') }}">Privacy Policy</a>
                            and
                            <a href="{{ url('/terms-of-service') }}">Terms of Service</a>.
                        </p>
                    </form>
                </div>

                <div class="ca-auth-card ca-auth-aside">
                    <div class="ic"><i class="fas fa-user-check" aria-hidden="true"></i></div>
                    <h2>Not you?</h2>
                    <p>Go back and sign in with a different Google account, or use your email and password.</p>
                    <a href="{{ route('customer.login') }}" class="sk-btn sk-btn-outline">
                        <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to sign in
                    </a>
                </div>
            </div>
        </div>
    </section>

</div>
@endsection

@section('javascriptWork')
<script>
document.addEventListener('DOMContentLoaded', function () {
    var typeCompany = document.getElementById('type_company');
    var typeIndividual = document.getElementById('type_individual');
    var companyField = document.getElementById('company_name_field');
    var companyInput = document.getElementById('company_name');
    if (!typeCompany || !typeIndividual || !companyField || !companyInput) return;

    function toggleCompany() {
        companyField.hidden = !typeCompany.checked;
        if (typeCompany.checked) {
            companyInput.setAttribute('required', 'required');
        } else {
            companyInput.removeAttribute('required');
        }
    }

    typeIndividual.addEventListener('change', toggleCompany);
    typeCompany.addEventListener('change', toggleCompany);
    toggleCompany();
});
</script>
@endsection
