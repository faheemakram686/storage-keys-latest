<?php

/*
| Customer app booking (routes/customer_api.php, /customer-api/booking/...).
| Prices come from the existing catalog: each storage unit's monthly price,
| term lengths (billing frequency + discount), add-ons and VAT below.
*/

return [
    'currency' => 'AED',

    // VAT rate (0.05 = 5%).
    'vat_rate' => (float) env('BOOKING_VAT_RATE', 0.05),

    // true: unit prices and add-ons already include VAT. The total is what
    // the customer sees, and the VAT inside it is shown on the quote and the
    // invoice. false: VAT is added on top of the subtotal.
    'vat_inclusive' => filter_var(env('BOOKING_VAT_INCLUSIVE', true), FILTER_VALIDATE_BOOLEAN),

    // Minutes the selected units stay reserved while the customer finishes
    // documents, signing and payment. Starting a payment extends it once.
    'hold_minutes' => (int) env('BOOKING_HOLD_MINUTES', 30),

    // Smallest space a unit booking may ask for.
    'min_space_sqft' => (float) env('BOOKING_MIN_SPACE_SQFT', 25),

    // Storage types whose name contains this word are lockers; every other
    // storage type is a unit.
    'locker_type_keyword' => env('BOOKING_LOCKER_TYPE_KEYWORD', 'locker'),

    // Documents the app asks for. Required ones must be uploaded (or already
    // on file from an earlier booking) before signing.
    'documents' => [
        ['type' => 'emirates_id', 'label' => 'Emirates ID', 'required' => true],
        ['type' => 'passport', 'label' => 'Passport', 'required' => false],
        ['type' => 'trade_licence', 'label' => 'Trade Licence', 'required' => false],
    ],
    'document_max_size_mb' => 5,
    'document_mimes' => ['application/pdf', 'image/jpeg', 'image/png'],

    // Every method opens the N-Genius hosted payment page. Wallets show there
    // only when they are enabled on the N-Genius outlet, so list them here
    // only after N-Genius has switched them on.
    'payment_methods' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('BOOKING_PAYMENT_METHODS', 'card'))
    ))),

    // Where the payment return page sends the shopper when the app paid with
    // return_to=app (Safari / Chrome Custom Tab). The page adds booking_id,
    // status and order_reference. Must match the scheme the app registers.
    'app_return_url' => env('BOOKING_APP_RETURN_URL', 'storagekeys://payment-result'),

    // Contract template used for the agreement text. Empty = newest active template.
    'contract_template_id' => env('BOOKING_CONTRACT_TEMPLATE_ID'),

    // Staff user recorded as the owner of app bookings (contracts.user_id).
    // Empty = the first "App Admin" user, then the first user.
    'staff_user_id' => env('BOOKING_STAFF_USER_ID'),

    // Optional address that gets an email when an app booking is paid.
    'notify_email' => env('BOOKING_NOTIFY_EMAIL'),
];
