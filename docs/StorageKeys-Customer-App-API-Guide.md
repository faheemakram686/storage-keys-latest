# StorageKeys Customer App — Complete API Guide

For the mobile app developer · Version 1.9 · 29 December 2026

This guide covers every backend API the StorageKeys customer app needs: sign up, sign in (email, phone, Google, Apple), home, contracts, invoices, payments (N-Genius), orders, profile, move-in / move-out, booking a unit or locker inside the app (section 14, new in v1.1) and account deletion. All examples are real responses from the server, shortened where marked with `…`. Section 19 is a checklist for handling responses, error codes and empty (`null`) fields in the app.

## Contents

- [1. Basics](#1-basics)
- [2. Screen to API map](#2-screen-to-api-map)
- [3. Sign up and verification code](#3-sign-up-and-verification-code)
- [4. Sign in, Google / Apple, logout, passwords](#4-sign-in-google--apple-logout-passwords)
- [5. Home (dashboard)](#5-home-dashboard)
- [6. Profile](#6-profile)
- [7. Contracts and signing](#7-contracts-and-signing)
- [8. Invoices and PDF](#8-invoices-and-pdf)
- [9. Paying an invoice (N-Genius)](#9-paying-an-invoice-n-genius)
- [10. Payments history](#10-payments-history)
- [11. Orders](#11-orders)
- [12. Move in / move out](#12-move-in--move-out)
- [13. Book a unit (public API)](#13-book-a-unit-public-api)
- [14. Book in the app (guest form, then sign in)](#14-book-in-the-app-guest-form-then-sign-in)
- [15. Estimates and documents](#15-estimates-and-documents)
- [16. Delete account](#16-delete-account)
- [17. Field values reference](#17-field-values-reference)
- [18. Postman collection and testing](#18-postman-collection-and-testing)
- [19. Handling responses in the app](#19-handling-responses-in-the-app)

## 1. Basics

| Item | Value |
| --- | --- |
| Customer API base URL | `https://storagekeys.com/customer-api` |
| Booking API base URL (public) | `https://storagekeys.com/api/website` (section 13) |
| Headers on every request | `Accept: application/json` and `Content-Type: application/json` File uploads use `multipart/form-data`. |
| Signed-in requests | `Authorization: Bearer <token>` |
| Currency | AED for every amount. Amounts are numbers, for example `735` or `"735.00"`. |
| Dates | `YYYY-MM-DD`, for example `2026-06-18` |

### Token

- Sign up (verify code), sign in and Google/Apple sign-in all return a `token`. Store it in the device's secure storage (Keychain / Keystore).
- Tokens do not expire. **"Remember me"** is handled in the app: if it is ticked, keep the token after the app closes; if not, delete it when the app closes.
- When any signed-in call returns **HTTP 401** with `"message": "Unauthenticated."`, the token is no longer valid. Delete it and show the Sign In screen.
- **Logout** must call `POST /logout` (section 4) so the token stops working on the server, then delete it on the device.

### Responses and errors

Every response has `status` (`true` / `false`) and `message`. The data is under a key named for each endpoint (for example `data`, `Invoices`, `Contracts`); each endpoint below shows its key.

| HTTP | Meaning and what the app should do |
| --- | --- |
| 200 | Success. |
| 401 | Either the token is invalid (`"Unauthenticated."`, sign the user out), a wrong password / code, or a **form error on the older endpoints** (see below). |
| 403 | This account type cannot use the API (for example a staff account). |
| 404 | Not found, or it belongs to another customer. |
| 409 | Conflict: password already set, or a booking conflict (read `code`, section 14). |
| 410 | Booking hold expired (`code: HOLD_EXPIRED`, section 14). |
| 422 | Form error on the newer endpoints, or a business rule (for example unpaid invoices before move-out). Read `errors` or `error_code`. |
| 429 | Too many attempts. Ask the user to wait a minute. |
| 500 / 502 / 503 | Server or payment gateway problem. Show "Please try again later." |

**Form errors.** Endpoints that were already live return form errors as **HTTP 401** with an `errors` object, and they were kept that way so existing builds do not break. Newer endpoints return **HTTP 422**. Rule for the app: **if the body has an `errors` object, it is a form error**; show each message under its field and do not sign the user out.

```json
{ "status": false, "message": "validation error",
  "errors": { "email": ["The email field is required."] } }
```

## 2. Screen to API map

| App screen (design) | API |
| --- | --- |
| Sign In | `POST /customer/login` |
| Create account / verification | `POST /customer/register` → `POST /customer/verify-otp` (`/customer/resend-otp`) |
| Google / Apple buttons | `POST /customer/social-login`, then optional `POST /set-password` |
| Forgot password / Check email | `POST /customer/forgot-password` |
| Home | `POST /customer` (use `data.summary`) |
| Contracts list / detail | `POST /contract-list`, `POST /contract-detail`, `GET /contract-pdf/{id}` |
| Sign contract | `POST /sign-contract` |
| Invoices (All / Unpaid / Paid) | `POST /invoice-list` with `status` |
| Invoice detail / Download PDF | `POST /invoice-detail`, `GET /invoice-pdf/{id}` |
| Pay / payment gateway / result | `POST /pay-invoice` → WebView → `POST /verify-payment` |
| Orders list / detail | `POST /order-list` (items included) |
| Payments list / detail | `POST /payment-list` |
| Profile / Edit profile | `POST /profile`, `POST /update-profile` |
| Change password | `POST /reset-password` |
| Move in / Move out | `POST /move-in-request`, `POST /move-out-request`, `POST /pending-invoices`, `POST /move-requests` |
| "Need more space?" booking (signed in) | `/booking/...` (section 14) |
| Book a unit as a guest | `/api/website/...` (section 13) |
| Logout | `POST /logout` |
| Delete account | `GET /delete-account-reasons`, `POST /delete-account` |

## 3. Sign up and verification code

Sign up is two steps. The server emails a 4-digit code; the account is created only after the code is checked.

#### `POST /customer/register` (Public, no token, Updated)

| Field | Required | Notes |
| --- | --- | --- |
| `first_name` | yes | max 100. The design's single "Name" field: split at the first space. |
| `last_name` | yes | max 100 |
| `email` | yes | The code is sent here. Must not belong to another account. |
| `phone` | no | **New.** e.g. `+971 50 123 4567`, `+971501234567` or `0501234567` (7–20 digits, spaces, `-`, `( )`, optional `+`). Lets the customer sign in with the phone number later. A number another account already uses is refused: HTTP 401, `errors.phone` "This phone number is already used by another account." |
| `password` | yes | min 8 |
| `password_confirmation` | yes | Same as `password` |
| `account_type` | no | `individual` (default) or `company` |
| `company_name` | no | Used when `account_type` = `company` |

```json
{
  "status": true,
  "verification_token": "VHr3pCkaHpV0j6fwGUi2nF2GIBCn7XkiFW3Pv8xOdBVIXQl9F5y8xiPQZLJJDm8L",
  "email_masked": "a***@example.com",
  "expires_in": 60,
  "message": "OTP has been sent to your email address."
}
```

If the code email cannot be sent, the server answers **HTTP 503** with `error_code: "EMAIL_SEND_FAILED"` (also on resend-otp): show the message and let the user try again later.

Keep `verification_token` for the next step. The code expires after `expires_in` seconds (60). Limit: 5 requests per minute.

#### `POST /customer/verify-otp` (Public, no token)

Body: `verification_token`, `otp` (4 digits). Success returns `user` and `token`, the same shape as sign in, so the user is signed in at once.

| HTTP | Case |
| --- | --- |
| 401 | `error_code: "OTP_INVALID"` wrong code, or `"OTP_EXPIRED"` (offer "Resend code") |
| 404 | "Registration session not found. Please register again." |

#### `POST /customer/resend-otp` (Public, no token)

Body: `verification_token`. Sends a new code. If asked too soon, returns `"Please wait before requesting another OTP."` with `retry_after: 60`.

## 4. Sign in, Google / Apple, logout, passwords

#### `POST /customer/login` (Public, no token, Updated)

| Field | Required | Notes |
| --- | --- | --- |
| `login` | yes* | **New.** Email **or** phone number from the "Email or phone" field. Any phone format works: `+971 50 123 4567`, `00971501234567`, `0501234567`. |
| `email` | yes* | Old field, still accepted. *Send `login` or `email`. |
| `password` | yes |  |

```json
{
  "user": {
    "id": 151, "customer_id": 151, "first_name": "Ahmed", "last_name": "Al Mansoori",
    "email": "ahmed.mansoori@example.com", "phone": "+971 50 123 4567",
    "contact_type": "primary", "status": "Active", "has_password": true,
    "customer": {
      "id": 151, "customer_type": "individual", "customer_name": "Ahmed Al Mansoori",
      "company_name": "Mansoori Trading LLC", "city": "Dubai", "email": "…", "phone": "…", …
    }
  },
  "status": true,
  "message": "Customer Logged In Successfully",
  "token": "112|XQDeTQILf2TwyBTZQynjlXJGJz0vlJWhuD5aOZGU079ec9fb",
  "has_password": true
}
```

Wrong details: HTTP 401, `"Email/phone and password do not match our records."` Limit: 10 attempts per minute.

#### `POST /customer/social-login` (Public, no token, Updated)

For the "Google" and "Apple" buttons. Sign the user in with the provider's SDK in the app, then send the **ID token** here. The server checks the token's signature (the provider's public keys), `iss`, `aud` and `exp`, and returns the same payload as `/customer/login` (`status`, `message`, `token`, `user`) plus two flags. Only the verified token is trusted; the names in the body are used only to fill in a new account.

| Field | Required | Notes |
| --- | --- | --- |
| `provider` | yes | `google` or `apple` |
| `id_token` | yes | Google: `idToken` from Google Sign-In. Apple: `identityToken` from Sign in with Apple. |
| `first_name`, `last_name` | no | Send them for Apple: Apple gives the name to the app only on the first sign-in. |
| `account_type` | new accounts | **New.** `individual` (Personal) or `company` (Business), as on the sign-up screen. Needed only when this sign-in creates the account; ignored for existing accounts. |
| `company_name` | if `company` | **New.** Max 150. Required when `account_type` is `company`. |

```json
{
  "user": { "id": 162, "first_name": "Ahmed", "email": "ahmed@gmail.com", "customer": { … } },
  "status": true,
  "message": "Account created successfully",
  "token": "118|…",
  "is_new_user": true,
  "is_new_account": true,
  "has_password": false
}
```

- `is_new_user`: `true` when this sign-in created the account. `is_new_account` is the same value, kept for older builds.
- The account is found by the provider's stable user ID (`sub`), so later Apple sign-ins work even though Apple sends the email only the first time, and with private relay addresses (`…@privaterelay.appleid.com`).
- If the Google/Apple email is **verified** and already has a StorageKeys account, that account is signed in and linked to Google/Apple. Otherwise a new account is created.
- `has_password: false`: the account has no StorageKeys password yet. The design's "Set a StorageKeys password" screen then calls `POST /set-password`. It is optional; the user can skip it.

| HTTP | `error_code` and meaning |
| --- | --- |
| 401 | `INVALID_SOCIAL_TOKEN`: token expired, made for another app, or not valid. Ask the user to try again. |
| 403 | `ACCOUNT_DISABLED`: the account was switched off by StorageKeys. Show the message. |
| 422 | `ACCOUNT_TYPE_REQUIRED`: no StorageKeys account exists for this Google/Apple user yet, and `account_type` was not sent. Nothing was created. See "New account" below. |
| 422 | `SOCIAL_EMAIL_REQUIRED`: the provider did not share a verified email (new accounts only). |
| 503 | `SOCIAL_LOGIN_NOT_CONFIGURED`: the server does not have this app's client ID yet. Hide or disable the button. |

> **Client IDs set on the server.** Google: the Web, iOS and Android (Play signing, upload and debug) client IDs of the StorageKeys Google project. In the app, use the **Web** client ID as `serverClientId` (Android) / `serverClientID` (iOS): `68282156396-ta4c0gpgjm38suoncjpnb50vqae3s9do.apps.googleusercontent.com`. Apple: bundle ID `com.storagekeys.customer.app`; Sign in with Apple must be on for this App ID. If sign-in returns `INVALID_SOCIAL_TOKEN` for a valid user, send the token's `aud` value to the backend team.

### New account: Personal or Business

Send the first request **without** `account_type`. An existing user is signed in straight away. For a new user the server answers 422 and creates nothing:

```json
{
  "status": false,
  "message": "Please choose a personal or business account.",
  "error_code": "ACCOUNT_TYPE_REQUIRED",
  "profile": { "first_name": "Ahmed", "last_name": "Ali", "email": "ahmed@gmail.com" }
}
```

1. Show the sign-up screen's **Personal / Business** choice (and the company name field for Business). Pre-fill the name from `profile`.
2. Send `POST /customer/social-login` again with the **same** `provider` and `id_token` (and the Apple name, if you have it), plus `account_type` and, for Business, `company_name`. Do not start Google/Apple sign-in again; the token stays valid for several minutes (Apple about 10, Google about 60). If it has expired (401 `INVALID_SOCIAL_TOKEN`), sign in with the provider again.
3. The answer is the normal sign-in payload with `is_new_user: true`.

If the user's email belonged to a customer that StorageKeys deleted, it is free again: a new account is created (sign-up also accepts that email). `ACCOUNT_DISABLED` (403) now means only an account that StorageKeys switched off.

**Phone number:** booking, contracts and payments work without one. Ask for a verified mobile number only when the email cannot reach the customer: when `user.email_is_private_relay` is true (Apple "Hide My Email") and `user.phone_verified` is false. Let other users skip it. See "Mobile number verification" below.

### Mobile number verification (New)

Every `user` object (login, social-login, verify-otp, profile, update-profile) now has `phone_verified` (true / false) and `email_is_private_relay` (true for `@privaterelay.appleid.com` addresses).

#### `POST /phone/send-otp` (New)

```
Request:  { "phone": "+971 50 123 4567" }
Response: { "status": true, "message": "We sent a 6-digit code to +971*****567.",
            "phone": "+971501234567", "already_verified": false, "expires_in": 300, "resend_in": 60 }
```

Any format is accepted: `+971 50 123 4567`, `00971501234567`, `0501234567` or `501234567` (a number without a country code is taken as UAE). `phone` in the answer is the number in international format. If the number is already verified on this account, `already_verified` is true and no SMS is sent.

#### `POST /phone/verify-otp` (New)

```
Request:  { "code": "482913" }
Response: { "status": true, "message": "Your mobile number is verified.",
            "phone": "+971501234567", "phone_verified": true, "user": { …contact, with customer… } }
```

| HTTP | error_code | Meaning / what to show |
| --- | --- | --- |
| 422 | `INVALID_PHONE` | Not a mobile number (`errors.phone`). |
| 409 | `PHONE_IN_USE` | Another account uses this number. Ask for a different one. (A number left by a customer StorageKeys deleted is free.) |
| 429 | `TOO_MANY_REQUESTS` | A new code at most once a minute and 5 times an hour (per account and per number). Wait `Retry-After` seconds (also in `retry_after`). |
| 503 | `SMS_NOT_CONFIGURED` / `SMS_SEND_FAILED` | SMS is not available right now. Let the user continue and ask again later. |
| 422 | `INVALID_CODE` | Wrong code (`errors.code`). Five wrong codes end the code. |
| 429 | `TOO_MANY_ATTEMPTS` | Five wrong codes: ask for a new code. |
| 422 | `CODE_EXPIRED` | The code is older than 5 minutes, or already used: ask for a new code. |

The code has 6 digits and works once. After verification the number is saved on the account and works for sign-in by phone. Changing the number in `/update-profile` sets `phone_verified` back to false.

#### `POST /set-password` (New)

Sets a first password on an account created with Google/Apple. Body: `password` (min 8), `password_confirmation`. If the account already has a password: HTTP 409, `error_code: "PASSWORD_ALREADY_SET"`. Success: `{"status": true, "message": "Password set successfully"}`. No new token is sent; the current token stays valid.

#### `POST /reset-password`

The "Change password" screen. Body: `current_password`, `password`, `password_confirmation`. A wrong current password returns HTTP 401 with `errors.current_password`. An account with no password yet (`has_password: false`) gets HTTP 409, `error_code: "PASSWORD_NOT_SET"`: show "Set password" instead.

#### `POST /customer/forgot-password` (Public, no token)

Body: `email`. Always answers `"If the email exists, a password reset link has been sent."`, then show the "Check your email" screen. The link opens the website's reset page. Limit: 5 per minute.

#### `POST /logout` (New)

Ends the session on the server. Optional body `{"all_devices": true}` signs the customer out on every device. Response: `{"status": true, "message": "Logged out successfully"}`. Delete the stored token afterwards. The token stops working at once; calling logout again with it returns 401 `{"message": "Unauthenticated."}`, which the app can treat as logged out.

## 5. Home (dashboard)

#### `POST /customer` (Updated)

No body. Use `data.summary` for the home screen: the "Amount due" card, the **Pay Now** button (`next_due_invoice.id`) and the overview tiles.

```json
{
  "data": {
    "contract": { …latest contract… },
    "invoice":  { …latest invoice… },
    "customer": { "id": 151, "customer_name": "Ahmed Al Mansoori", "company_name": "Mansoori Trading LLC", "city": "Dubai", … },
    "summary": {
      "currency": "AED",
      "amount_due": 735,
      "next_due_invoice": {
        "id": 77, "invoice_no": "INV-2026-0087", "contract_id": 38,
        "invoice_date": "2026-05-31", "due_date": "2026-06-10",
        "grand_total": 735, "paid_amount": 0, "balance_amount": 735,
        "payment_status": "Pending", "currency": "AED"
      },
      "counts": { "contracts": 1, "signed_contracts": 0, "invoices": 2,
                  "unpaid_invoices": 1, "orders": 1, "payments": 1 }
    }
  },
  "status": true,
  "message": "Customer data"
}
```

`next_due_invoice` is `null` when nothing is owed. Use the `summary` figures rather than `data.invoice`, whose payment status can lag behind.

## 6. Profile

#### `POST /profile`

No body. Returns the customer under `data`, with `primary_contact` (name, email, phone). Company and city are `data.company_name` and `data.city`.

**New:** `has_password` (true / false) and `social_providers` (for example `["apple"]`) next to `data`. When `has_password` is false, show "Set a password" (`POST /set-password`) instead of "Change password", and do not ask for a password when deleting the account.

#### `POST /update-profile` (Updated)

| Field | Required | Notes |
| --- | --- | --- |
| `first_name`, `last_name` | yes |  |
| `email` | yes | Must not belong to another account |
| `phone` | no | **Changed in v1.7.** Leave it out to keep the saved number (for example when only the company changes). A number used by another account returns `errors.phone`. A new number sets `phone_verified` to false. |
| `company_name`, `city`, `address` | no | **New.** Changed only when sent. |
| `id` | no | No longer needed; the signed-in customer is always updated. |

Returns `user` (the contact with `customer`). Company, city and address are saved for the account's main (primary) contact. Form errors return **HTTP 422** with `errors` (before v1.7 this endpoint answered 401).

## 7. Contracts and signing

#### `POST /contract-list`

No body. Returns `Contracts` (newest first). Fields for the list: `id`, `subject`, `status`, `start_date`, `end_date`, `contract_value`, `is_signed` (`"Signed"` / `"Not Signed"`), and `estimate.term_length` for the term.

#### `POST /contract-detail` (New)

Body: `contract_id`. Returns everything for the contract detail screen.

```json
{
  "status": true,
  "message": "Contract detail",
  "data": {
    "contract": {
      "id": 38, "subject": "Climate-Controlled Unit B-204", "status": "Approved Level 1",
      "contract_value": "8820", "start_date": "2026-06-01", "end_date": "2027-05-31",
      "is_signed": "Not Signed", "sign_image": null,
      "contract_storage_units": [ { "storageunit": { "storage_unit_name": "B-204", "width": …, "length": …, "storagesize": { … } } } ],
      "estimate": { "term_length": { "title": "12 Months", … }, … },
      "insurance": null, "customer": { … }, "contract_template": { … }
    },
    "agreement_html": "<p>This agreement is made between StorageKeys and Ahmed Al Mansoori …</p>",
    "is_signed": false,
    "signature_url": null,
    "pdf_url": "https://storagekeys.com/customer-api/contract-pdf/38",
    "currency": "AED"
  }
}
```

- `agreement_html` is the agreement text with the customer's details filled in. Show it in a WebView. It is `null` when the contract has no template.
- Use `data.is_signed` (true / false) to show or hide the **Sign** button. `signature_url` is the image of the customer's signature once signed, otherwise `null`.
- Another customer's contract returns 404.

#### `GET /contract-pdf/{id}` (New)

Returns the contract PDF (`application/pdf`). Send the Bearer token in the header, then save or open the file.

#### `POST /sign-contract`

| Field | Notes |
| --- | --- |
| `contract_id` | The contract to sign |
| `signed` | The drawn signature as a data URL: `data:image/png;base64,iVBORw0KGgo…`. Must be a real PNG or JPEG, up to 2 MB. |

Success: `{"status": true, "message": "Contract signed successfully", "contract_id": 38}`. Another customer's contract: 403. Already signed: 409 `ALREADY_SIGNED`. A signature that is not a PNG/JPEG image: 422 with `errors.signed`.

## 8. Invoices and PDF

#### `POST /invoice-list` (Updated)

Optional body `{"status": "unpaid"}` or `{"status": "paid"}` for the tabs. No status returns all.

```json
{
  "Invoices": [
    {
      "id": 77, "invoice_no": "INV-2026-0087", "invoice_date": "2026-05-31", "due_date": "2026-06-10",
      "sub_total": 700, "vat": 5, "vat_type": "exclusive", "vat_amount": 35, "grand_total": 735,
      "paid_amount": 0, "balance_amount": 735, "payment_status": "Pending", "currency": "AED",
      "invoice_items": [ … ], "payments": [ … ], "contract": { … }, "estimate": { … }, …
    }
  ],
  "counts": { "all": 2, "unpaid": 1, "paid": 1 },
  "status": true,
  "message": "Customer Invoices"
}
```

- `counts` gives the numbers for the tab labels: "All (2)", "Unpaid (1)", "Paid (1)". It always counts every invoice, whatever filter is used.
- Show **Pay** when `balance_amount > 0`. The unit name ("Unit B-204") is `storage_unit_name` under `estimate.storageunit` or `estimate.estimate_storage_units[].storageunit`.

#### `POST /invoice-detail` (New)

Body: `invoice_id`. Returns the invoice with line items, totals and payments.

```json
{
  "status": true,
  "message": "Invoice detail",
  "data": {
    "invoice": {
      "id": 78, "invoice_no": "INV-2026-0061", "due_date": "2026-05-10", "payment_status": "Paid",
      "invoice_items": [ { "item_name": "Climate-Controlled Unit B-204 (June)", "quantity": 1,
                           "unit_price": 700, "total_price": 700 } ],
      "contract": { "id": 38, "subject": "Climate-Controlled Unit B-204", … }, …
    },
    "totals": { "currency": "AED", "sub_total": 700, "vat_percent": 5, "vat_type": "exclusive",
                "vat_amount": 35, "grand_total": 735, "paid_amount": 735, "balance_amount": 0 },
    "payments": [ { "id": 29, "reference": "PAY-29", "payment_date": "2026-05-08", "amount": 735,
                    "payment_method": 3, "payment_method_label": "Online", "status": "Active" } ],
    "pdf_url": "https://storagekeys.com/customer-api/invoice-pdf/78"
  }
}
```

Use `totals` for the Subtotal / VAT (5%) / Grand total / Balance due rows. `vat_type` `inclusive` means the VAT is already inside `sub_total`. Another customer's invoice returns 404.

#### `GET /invoice-pdf/{id}` (New)

The "Download PDF" button. Returns `application/pdf` (same layout as the website). Send the Bearer token in the header.

## 9. Paying an invoice (N-Genius)

Payment happens on the N-Genius secure page (card, Apple Pay, Google Pay). The app opens it in a WebView or in-app browser.

1. **Start**: `POST /pay-invoice` with `invoice_id` (and optional `save_card: true`). It always charges the full `balance_amount`.

   ```json
   { "status": true, "message": "Payment initiated",
     "payment_url": "https://paypage.ngenius-payments.com/?code=…",
     "reference": "d3b1c6c2-…", "invoice_id": 77, "amount": 735, "currency": "AED", "save_card": false }
   ```
2. **Open** `payment_url` in a WebView.
3. **Watch the URL.** When the WebView loads a URL containing `/redirect-response` (payment finished) or `/invoice-to-customer/` (user cancelled), close the WebView.
4. **Confirm**: `POST /verify-payment` with `invoice_id`.

   | HTTP | Result screen |
   | --- | --- |
   | 200 | "Payment verified successfully" (or "Payment already recorded"). Show success, then refresh the invoice. |
   | 402 | "Payment not completed". `payment_state` tells why (for example `FAILED`, `STARTED`). Show "Payment incomplete" with "Try again". |
   | 502 | Could not reach the gateway. Show "Gateway error, please try again". |

`pay-invoice` errors: 404 invoice not found, 422 already paid, 502 the gateway could not start the payment. The server also receives the result directly from N-Genius, so a payment is recorded even if the app closes during payment.

## 10. Payments history

#### `POST /payment-list` (Updated)

No body. Returns `Payments`, newest first. The payment detail screen uses the same object.

```json
{
  "Payments": [
    {
      "id": 29, "reference": "PAY-29", "payment_date": "2026-05-08", "amount_received": "735.00",
      "payment_method": 3, "payment_method_label": "Online", "status": "Active",
      "invoice_id": 78, "order_id": null,
      "invoice": { "id": 78, "invoice_no": "INV-2026-0061", "invoice_date": "2026-04-30",
                   "due_date": "2026-05-10", "grand_total": 735, "contract_id": 38 },
      "order": null
    }
  ],
  "status": true,
  "message": "Customer Payments"
}
```

**New fields:** `invoice` (number shown next to each payment), `order` (for shop orders), `payment_method_label` and `reference`.

## 11. Orders

#### `POST /order-list` (Updated)

No body. Returns `Orders`, newest first, each with `order_items` (new). The order detail screen uses the same object.

```json
{
  "Orders": [
    {
      "id": 14, "notes": "Packing supplies", "payment_method": "online",
      "sub_amount": 50, "tax": 3, "total_amount": 53, "status": "Active",
      "created_at": "2026-12-11 07:00",
      "order_items": [ { "item_name": "Large moving box", "qty": 5, "price": 10, "total": 50 } ],
      "customer": { … }
    }
  ],
  "status": true,
  "message": "Customer Orders"
}
```

Use `"Order #" + id` as the order name. The order date is `created_at`.

## 12. Move in / move out

Both screens send the customer's contract and a preferred date. **Move-out is accepted only when the contract has no unpaid invoices.**

#### `POST /pending-invoices` (New)

Body (optional): `contract_id`. Fills the "Pending invoices" section of the move-out screen. Without `contract_id` it returns every unpaid invoice of the customer.

```json
{
  "status": true,
  "message": "Pending invoices",
  "data": {
    "currency": "AED", "count": 1, "amount_due": 735,
    "invoices": [ { "id": 77, "invoice_no": "INV-2026-0087", "contract_id": 38, "invoice_date": "2026-05-31",
                    "due_date": "2026-06-10", "grand_total": 735, "paid_amount": 0,
                    "balance_amount": 735, "payment_status": "Pending", "currency": "AED" } ]
  }
}
```

Show "`count` due" and a **Pay now** button for each invoice (section 9). When `count` is 0, show "No pending invoices. You're all paid up."

#### `POST /move-in-request`

#### `POST /move-out-request` (Updated)

| Field | Required | Notes |
| --- | --- | --- |
| `contract_id` | yes | One of the customer's contracts |
| `date` | yes | Preferred date, `YYYY-MM-DD` |
| `note` | no | Free text for the team |

```json
{ "movieRequest": { "id": 20, "customer_id": 151, "contract_id": 38, "type": "move_in",
                    "request_date": "2026-06-18", "note": "Arriving with a small van", "status": "Active" },
  "status": true, "message": "Request save successfully" }
```

The key is spelled `movieRequest` (kept for older builds). `type` is `move_in` or `move_out`. Move-out with unpaid invoices returns **HTTP 422**:

```json
{ "status": false, "message": "Please pay outstanding balances before moving out.",
  "error_code": "PENDING_INVOICES", "amount_due": 735,
  "pending_invoices": [ { "id": 77, "invoice_no": "INV-2026-0087", "balance_amount": 735, … } ] }
```

Other errors: 404 "Contract not found" (not the customer's contract), 401 with `errors` when a field is missing.

#### `POST /move-requests` (New)

Body (optional): `type` = `move_in` or `move_out` (empty = all). Returns the customer's requests in `data`, newest first, each with `contract` (id, subject, dates) and **new** `progress`:

| `progress` | Meaning |
| --- | --- |
| `pending` | Sent; the team has not done the move yet. Can be cancelled. |
| `completed` | Staff recorded the move in / move out for the contract |
| `cancelled` | Cancelled |

Show `progress` as the badge. The old `status` (`Active` / `In-Active`) is a record flag only.

#### `POST /move-request/cancel` (New)

Body: `id` (the move request id). Cancels a pending request.

```json
{ "status": true, "message": "Move request cancelled",
  "data": { "id": 55, "contract_id": 121, "type": "move_in", "request_date": "2026-06-18",
            "status": "In-Active", "progress": "cancelled", … } }
```

Errors: 409 `ALREADY_CANCELLED`, 409 `MOVE_COMPLETED`, 404 when the request is not the customer's. There is no edit: to change the date, cancel and send a new request. `customer_id` is never needed on move requests; the server takes it from the token.

## 13. Book a unit (public API)

Guests (not signed in) book through the website's booking API. It needs no token. **Signed-in customers use the in-app booking in section 14.** Base URL: `https://storagekeys.com/api/website`. Its responses use `success`, `status`, `message` and `data`; form errors are HTTP 422.

| Request | Purpose |
| --- | --- |
| `GET /form-options` | Every dropdown: storage levels, types, sizes, term lengths, add-ons, insurance packages, terms HTML |
| `GET /countries` | Countries; pre-select `is_default: true` |
| `GET /cities?country_id=1` | Cities of a country |
| `GET /locations?city_id=3` | Areas of a city (with lat / lng) |
| `GET /warehouses?location_id=7` | Warehouses of an area |
| `GET /storage-units` | Units free to book. Filters: `country_id`, `city_id`, `location_id`, `warehouse_id`, `level_ids[]`, `type_ids[]`, `size_id` |
| `GET /storage-units/{id}` | One unit; 404 if it was booked meanwhile. Call it before the reservation form. |
| `POST /reservations` | Book: `storage_unit_ids[]`, `type`, `move_in_date`, `first_name`, `last_name`, `email`, `phone`, `accept_terms: true`, plus optional `company_name`, `term_length_id`, `addon_ids[]`, `insurance_id`, `goods_value`. Returns `reference` (e.g. `SK-L00512`). |
| `POST /inquiries` | "Get a free quote": `name`, `email`, `phone`, `storage_type`, optional `message`, `source` |

`reservations` and `inquiries` allow 5 requests per minute. The full field list, with examples, is in the project file `docs/WEBSITE-FORMS-API.md`.

## 14. Book in the app (guest form, then sign in)

A customer can book a unit or a locker from the "Need more space?" banner on Home, or from "Book Your Unit" before signing in. Every request below starts with `/customer-api/booking`. The customer's name, email and phone come from the token, so the app never sends them.

> **Guests can fill the form first.** `GET /booking/config`, `GET /booking/warehouses`, `GET /booking/warehouses/{id}/floors`, `GET /booking/warehouses/{id}/units` and `POST /booking/quote` work **without a token**, so a user who is not signed in can choose a warehouse, units, start date, term and extras and see the price. Keep the selection in the app. When the user taps **Continue / Book now**, show Sign in or Sign up (or Google / Apple), then send the same selection to `POST /booking` with the new token. `POST /booking` and every later step (documents, agreement, sign, pay, list, cancel) need the token and return 401 without it. If a token is sent to the five public endpoints it is fine; an invalid one is treated as a guest.

> **Different response style.** These booking endpoints follow the new format from the booking requirements: the data is the top-level JSON, with no `status` / `message` wrapper. Errors are `{ "message", "code" }`. Form errors are **HTTP 422** with `{ "message", "errors": { "field": ["…"] } }`.

### Flow

```
config → warehouses → floors → units → quote (as often as needed)   ← no token needed
  → sign in / sign up (if not signed in yet)
  → POST /booking (holds the units)  → documents  → agreement  → sign
  → pay (N-Genius page in a WebView) → verify-payment → confirmation
```

| Status | Meaning, and what the app shows |
| --- | --- |
| `draft` | Just created. The units are held until `hold_expires_at`. |
| `documents_pending` | A document was uploaded, but a required one is still missing. |
| `awaiting_signature` | All required documents are in (uploaded, or already on file). Show the agreement. |
| `awaiting_payment` | Signed. The contract and invoice exist. Show the payment step. |
| `active` | Paid. Show the confirmation. The booking is in Contracts, Invoices, Payments and Home. |
| `cancelled` | The customer left the booking (`DELETE /booking/{id}`). The units were released. |
| `expired` | Not paid in time. The units were released. Send the user back to the unit picker. |

A locker booking skips the "Space needed", "Estimate" and "Review" steps. A booking never becomes `active` without a payment confirmed by N-Genius.

### Errors (booking endpoints)

| HTTP | `code` | When, and what the app should do |
| --- | --- | --- |
| 401 | – | `"Unauthenticated."` Sign the user out. |
| 403 | `FORBIDDEN` | The booking belongs to another customer. |
| 404 | `NOT_FOUND` | Unknown booking, warehouse or document. |
| 409 | `UNIT_UNAVAILABLE` | Someone else took a unit. `unavailable_unit_ids` lists them. Go back to the unit picker. |
| 409 | `NOT_SIGNED` | `pay` or `verify-payment` before signing. |
| 409 | `ALREADY_SIGNED` | Documents cannot change after signing. |
| 409 | `BOOKING_ACTIVE` / `BOOKING_CANCELLED` | The booking is already paid, or was cancelled. Refresh with `GET /booking/{id}`. |
| 409 | `PAYMENT_IN_PROGRESS` | Cancel refused while a payment is still being processed. Try again in a few minutes. |
| 410 | `HOLD_EXPIRED` | The hold ran out and the units were released. Go back to the unit picker. |
| 422 | – | Form error. Show `errors.<field>`. |
| 429 | – | Too many requests. Wait a minute. |
| 500 / 502 | `SERVER_ERROR`, `NOT_CONFIGURED`, `PAYMENT_GATEWAY_ERROR` | Show "Please try again later." |

```json
{ "message": "Some of the selected units are no longer available.",
  "code": "UNIT_UNAVAILABLE", "unavailable_unit_ids": [165, 166] }
```

### 14.1 Catalog

#### `GET /booking/config` (New)

Everything the booking screens need. Do not hard-code prices, discounts, add-ons or documents in the app.

```json
{
  "currency": "AED", "vat_rate": 0.05, "vat_inclusive": true,
  "extras": [ { "key": "84", "label": "Insurance", "category": "insurance", "price": 100 },
              { "key": "83", "label": "Tape", "category": "packing", "price": 75 } ],
  "billing_frequencies": [ { "id": 124, "months": 1,  "label": "Monthly",        "discount_rate": 0 },
                           { "id": 125, "months": 6,  "label": "Every 6 months", "discount_rate": 0.1 },
                           { "id": 126, "months": 12, "label": "Yearly",         "discount_rate": 0.15 } ],
  "min_space_sqft": 25, "min_start_date": "2026-12-11", "hold_minutes": 30,
  "documents": [ { "type": "emirates_id", "label": "Emirates ID", "required": true },
                 { "type": "passport", "label": "Passport", "required": false },
                 { "type": "trade_licence", "label": "Trade Licence", "required": false } ],
  "document_rules": { "max_size_mb": 5, "mime": ["application/pdf", "image/jpeg", "image/png"] },
  "payment_methods": ["card"],
  "images": { "login_background": "https://storagekeys.com/sk-assets/app/login-gradient.jpg",
              "home_banner": "https://storagekeys.com/sk-assets/app/home-banner.jpg",
              "type_unit": "https://storagekeys.com/storage/uploads/app-images/type_unit-a1B2c3D4.jpg",
              "type_locker": "https://storagekeys.com/sk-assets/app/type-locker.jpg" },
  "terms": { "version": "42-20261211102108", "html": "<p>Booking terms for …</p>" }
}
```

- `extras[].key` is the add-on id, as a string. Send these keys back in `extras`.
- `billing_frequencies` come from the term lengths set up in the admin panel. Show only these; there is no 3-month option unless the admin adds one.
- `payment_methods` lists the buttons to show. It is `["card"]` until wallets are switched on (see 14.5).
- `images` (new in v1.8) are the photos for fixed screens of the design, as full URLs. They are never `null`: until staff upload a photo in Admin → App Images, the design image is returned.

| Key | Screen in the design |
| --- | --- |
| `login_background` | Orange gradient behind the logo on Sign in and Create account |
| `home_banner` | Photo on the Home card "Need more space?" |
| `type_unit` | "Storage Unit" card on "Choose the type of storage" |
| `type_locker` | "Locker" card on the same screen |

`GET /booking/config` works without a token, so the app can load these before sign-in. Cache them, and refresh when the app starts: staff can change a photo at any time, and the URL changes when they do.

#### `GET /booking/warehouses` (New)

```json
{ "data": [ { "id": 62, "name": "Sharjah Warehouse", "location": "Industrial Area 13, Sharjah",
              "total_sqft": 1840, "available_sqft": 1325, "availability_percent": 72,
              "available_units": 24,
              "image_url": "https://storagekeys.com/storage/uploads/app-images/warehouse-62-Xy12Ab34.jpg",
              "active": true } ] }
```

`availability_percent` is free space ÷ total space and drives the progress bar. `image_url` is the warehouse card photo, set in Admin → App Images (v1.8). It is `null` while no photo is uploaded: show a grey placeholder then.

#### `GET /booking/warehouses/{id}/floors?type=unit` (New)

`type` is optional: `unit` or `locker`.

```json
{ "data": [ { "key": "62", "name": "Ground Floor", "description": "Drive-up loading",
              "image_url": "https://storagekeys.com/storage/uploads/app-images/floor-62-Qw98Er76.jpg",
              "rate_per_sqft_month": 20, "available_units": 3, "total_units": 3, "available_sqft": 100 } ] }
```

`image_url` (new in v1.8) is the floor photo on "Select a floor", set in Admin → App Images. It is `null` while no photo is uploaded.

`key` is the floor id, as a string. Use it as `floor` in the units request. `rate_per_sqft_month` is the floor's total monthly price ÷ total sq ft, so it already includes any warehouse difference.

#### `GET /booking/warehouses/{id}/units?floor=62&type=unit` (New)

Optional: `floor`, `type`, `min_sqft`, `start_date`. Unavailable units are included with `"available": false` so the app can grey them out.

```json
{ "data": [
  { "id": 165, "code": "A-01", "type": "unit", "floor": "62", "size_sqft": 25,
    "dimensions": "5 × 5 × 8", "monthly_price": 500, "available": true },
  { "id": 166, "code": "A-02", "type": "unit", "floor": "62", "size_sqft": 50,
    "dimensions": "5 × 10 × 8", "monthly_price": 1000, "available": false } ] }
```

A unit is `available` only if it is vacant today, not under maintenance, not under another contract and not held by another customer's unfinished booking. Units that free up later (for example after a move-out) show as available once staff record the move-out, so `start_date` does not change the result.

### 14.2 Price and hold

#### `POST /booking/quote` (New)

Call it whenever the selection changes. It creates nothing. The app shows these numbers and never calculates the price itself.

```
Request:  { "warehouse_id": 62, "type": "unit", "unit_ids": [165, 166], "billing_months": 6,
            "extras": ["83", "84"], "start_date": "2026-12-14" }
Response: { "capacity_sqft": 75, "rate_per_sqft_month": 20, "monthly_rent": 1500, "billing_months": 6,
            "term_length_id": 125, "rent": 9000, "discount_rate": 0.1, "discount": 900, "extras": 175,
            "extras_breakdown": [ { "key": "83", "label": "Tape", "amount": 75 },
                                  { "key": "84", "label": "Insurance", "amount": 100 } ],
            "subtotal": 8275, "vat_rate": 0.05, "vat_inclusive": true, "vat": 394.05,
            "total_excl_vat": 7880.95, "total": 8275, "currency": "AED" }
```

Rule: `rent = monthly_rent × billing_months`, `discount = rent × discount_rate`, `subtotal = rent − discount + extras`.

**VAT is included in the prices (v1.9).** When `vat_inclusive` is `true` (now the default), unit prices and add-ons already contain 5% VAT: `total = subtotal`, and `vat = subtotal − subtotal ÷ (1 + vat_rate)` is the VAT inside it. `total_excl_vat = total − vat`. Show the rows as: Rent, Discount, Extras, **Total**, then a line such as "Includes VAT 5%: AED 394.05". Do not add `vat` to the total. The invoice created for the booking has `vat_type: "inclusive"` and the same total. If `vat_inclusive` is `false`, VAT is added on top: `vat = subtotal × vat_rate`, `total = subtotal + vat`. `monthly_rent` is the sum of the units' monthly prices. Add-ons are a one-off flat price. 422 when a unit is not in the warehouse or not of the chosen type, a locker booking has more than one locker, the billing frequency is not offered, an extra is unknown, or `start_date` is in the past.

#### `POST /booking` (New)

Same body as the quote, plus `space_needed_sqft` for units (at least `min_space_sqft`; the units must add up to at least this). Lockers take exactly one locker and no `space_needed_sqft`. Optional header `Idempotency-Key: <uuid>`.

```
HTTP 201
{ "booking_id": 40, "reference": "SK-2026-00040", "status": "draft",
  "hold_expires_at": "2026-12-11T10:51:08Z",
  "quote": { …same as /quote… },
  "required_documents": ["emirates_id"],
  "already_on_file": [],
  "documents": [ { "type": "emirates_id", "label": "Emirates ID", "required": true,
                   "uploaded": false, "already_on_file": false, "file_name": null, "size_bytes": null }, … ],
  "created": true }
```

- The units are held for `hold_minutes` (30). Show a countdown from `hold_expires_at` (UTC).
- Sending the same units again while the hold runs, or the same `Idempotency-Key`, returns the existing booking with HTTP 200 and `"created": false`.
- 409 `UNIT_UNAVAILABLE` if another customer holds or has booked a unit.
- `already_on_file` lists document types the customer uploaded for an earlier booking. The app can skip those uploads; the saved copy is reused when signing.

### 14.3 Documents

#### `POST /booking/{id}/documents` (New)

`multipart/form-data`: `type` (`emirates_id`, `passport` or `trade_licence`) and `file` (PDF, JPG or PNG, up to 5 MB). Uploading the same type again replaces the file.

```json
{ "type": "emirates_id", "file_name": "eid.pdf", "size_bytes": 184320, "uploaded": true, "status": "awaiting_signature" }
```

422 with `errors.file` for a wrong type or a file that is too large. The files are private; they are not reachable by URL.

#### `DELETE /booking/{id}/documents/{type}` (New)

```json
{ "type": "passport", "deleted": true, "status": "awaiting_signature" }
```

404 if nothing of that type was uploaded. Documents cannot change after signing (409 `ALREADY_SIGNED`).

### 14.4 Agreement and signature

#### `GET /booking/{id}/agreement` (New)

```json
{ "booking_id": 40, "reference": "SK-2026-00040", "status": "awaiting_signature",
  "customer": { "name": "Sara Khan", "email": "sara@example.com", "phone": "+971 50 1234567", "company_name": null },
  "warehouse": "Sharjah Warehouse",
  "units": [ { "id": 165, "code": "A-01", "size_sqft": 25, "monthly_price": 500 }, … ],
  "start_date": "2026-12-14", "end_date": "2027-06-13", "billing_months": 6,
  "quote": { … },
  "terms_version": "42-20261211102108",
  "terms_html": "<p>… Units: A-01, A-02. Start 14 Dec 2026 …</p>",
  "signed": false, "pdf_url": null }
```

`terms_html` is the contract template from the admin panel, with the customer's and the booking's details filled in. Show it in a WebView. After signing, `pdf_url` is the contract PDF (`/customer-api/contract-pdf/{contract_id}`, needs the Bearer token).

#### `POST /booking/{id}/sign` (New)

JSON or multipart. `signature` is a base64 PNG/JPG (a data URL like `data:image/png;base64,…` also works) or, in multipart, an image file, up to 2 MB. `terms_accepted` and `open_ended_accepted` must both be `true`. Send `terms_version` from the agreement.

```
Request:  { "signature": "data:image/png;base64,iVBORw0…", "terms_accepted": true,
            "open_ended_accepted": true, "terms_version": "42-20261211102108" }
Response: { "signed": true, "booking_id": 40, "status": "awaiting_payment", "contract_id": 66,
            "contract_hashid": "B3AgRMrOD4", "invoice_id": 132,
            "signature_url": "https://storagekeys.com/storage/uploads/contract_sign_images/6b1bce95….png",
            "hold_expires_at": "2026-12-11T10:51:09Z" }
```

- Signing creates the estimate, the signed contract and the invoice straight away, so they show in `contract-list` and `invoice-list` (unpaid). The hold restarts for another 30 minutes.
- 422: `errors.documents` (a required document is missing), `errors.terms_accepted` / `errors.open_ended_accepted`, `errors.signature`, or `errors.terms_version` (the terms changed: load the agreement again).
- Signing twice returns the same contract.

### 14.5 Payment

#### `POST /booking/{id}/pay` (New)

```
Request:  { "method": "card", "return_to": "app" }
Response: { "booking_id": 40, "invoice_id": 132, "amount": 8275, "currency": "AED", "method": "card",
            "payment_url": "https://paypage.ngenius-payments.com/?code=…",
            "order_reference": "3f6b1e2a-…", "hold_expires_at": "2026-12-11T10:51:09Z" }
```

`method`: one of `config.payment_methods` (`card`, `apple_pay`, `google_pay`, `samsung_pay`); any other returns 422. Every method opens the same N-Genius page, which shows the wallet buttons the outlet has switched on. `return_to` (optional): `webview` (default) or `app`.

**With `return_to: "app"` (recommended; needed for Apple Pay and Google Pay):**

1. Open `payment_url` in the system browser sheet: `ASWebAuthenticationSession` or `SFSafariViewController` on iOS, a Chrome Custom Tab on Android. Wallets do not work in an embedded WebView.
2. After the payment (or Cancel), N-Genius opens the server page `/customer-api/booking/{id}/payment-return`. It confirms the payment with N-Genius and opens the app at `storagekeys://payment-result?booking_id=40&status=paid&order_reference=3f6b1e2a-…`. It also shows a "Return to the app" button.
3. `status`: `paid`, `pending`, `failed`, `cancelled` or `unknown`. It is only a hint: always call `verify-payment` and show its answer.

Register the URL scheme `storagekeys` in the app (iOS `CFBundleURLTypes`, Android intent filter for `storagekeys://payment-result`). With `ASWebAuthenticationSession`, use `callbackURLScheme: "storagekeys"`. The return address is a server setting; ask the backend team before using another scheme.

**Without `return_to` (WebView, works for cards only):**

1. Open `payment_url` in a WebView. Card details are entered on the N-Genius page, never in the app.
2. Close the WebView when its URL contains `/redirect-response` (finished) or `/invoice-to-customer/` (cancelled), the same as section 9.
3. Call `verify-payment`.

The whole booking period is charged at once (for example 6 months). The custom card form in the design becomes a "Pay by card" button, plus one button per wallet in `config.payment_methods`. Show only what that list contains: it is `["card"]` until Network International switches the wallets on for the StorageKeys outlet.

#### `POST /booking/{id}/verify-payment` (New)

Body: `order_reference` from `pay` (optional; the latest payment is used without it).

```
Paid:     { "paid": true, "status": "active", "booking_id": 40, "reference": "SK-2026-00040",
            "paid_via": "Card", "paid_amount": 8275, "paid_at": "2026-12-11T10:21:09Z",
            "invoice_id": 132, "contract_id": 66, "contract_hashid": "B3AgRMrOD4", "start_date": "2026-12-14" }
Not paid: { "paid": false, "status": "awaiting_payment", "reference": "SK-2026-00040",
            "message": "The payment is still being processed. Please check again shortly.",
            "payment_state": "STARTED", "hold_expires_at": "2026-12-11T10:51:09Z" }
```

Both answers are HTTP 200; check `paid`. On `paid: true` show the confirmation and refresh Home, Contracts, Invoices and Payments. On `paid: false` the user can pay again until the hold expires. A `pay` call keeps the units held for at least 60 minutes, so a slow payment is not lost. 502 `PAYMENT_GATEWAY_ERROR` means N-Genius could not be reached: try again. If the app closes during payment, the server still records the payment, and `GET /booking/{id}` then shows `active`.

### 14.6 Resume, list and cancel

#### `GET /booking/{id}` (New)

```json
{ "booking_id": 40, "reference": "SK-2026-00040", "status": "awaiting_payment",
  "hold_expires_at": "2026-12-11T10:51:09Z",
  "selection": { "warehouse_id": 62, "warehouse": "Sharjah Warehouse", "type": "unit", "space_needed_sqft": 60,
                 "unit_ids": [165, 166], "units": [ { "id": 165, "code": "A-01", "floor": "62", "size_sqft": 25,
                 "monthly_price": 500 }, … ], "start_date": "2026-12-14", "billing_months": 6, "extras": ["83", "84"] },
  "quote": { … }, "documents": [ … same as POST /booking … ], "required_documents": ["emirates_id"],
  "signed": true, "signed_at": "…", "contract_id": 66, "contract_hashid": "B3AgRMrOD4", "invoice_id": 132,
  "paid": false, "paid_at": null, "cancelled_at": null, "created_at": "2026-12-11T10:21:08Z" }
```

Use it to resume after the app was closed. An expired booking still returns 200 with `"status": "expired"`; every change to it returns 410 `HOLD_EXPIRED`.

#### `GET /booking?status=active` (New)

The customer's bookings, newest first (up to 100). `status` is optional: any booking status, or `open` for every booking still in progress (`draft`, `documents_pending`, `awaiting_signature`, `awaiting_payment`). Use `?status=open` on app start to offer "Continue your booking".

```json
{ "data": [ { "booking_id": 40, "reference": "SK-2026-00040", "status": "active", "type": "unit",
              "warehouse": "Sharjah Warehouse", "start_date": "2026-12-14", "billing_months": 6,
              "total": 8275, "currency": "AED", "hold_expires_at": null,
              "contract_id": 66, "invoice_id": 132, "created_at": "2026-12-11T10:21:08Z" } ] }
```

#### `DELETE /booking/{id}` (New)

"Exit booking". Releases the units and, if the booking was signed, removes the unpaid contract and invoice.

```json
{ "booking_id": 42, "reference": "SK-2026-00042", "status": "cancelled", "cancelled": true }
```

409 `BOOKING_ACTIVE` for a paid booking. Cancelling an expired or cancelled booking is harmless (200 with its status).

### 14.7 Answers to the backend questions

| Question | Answer |
| --- | --- |
| 1. Pricing rule? 3-month option? | Yes, the rule in 14.2: each unit's monthly price, the term-length discount, flat add-ons, 5% VAT. Billing options are the active term lengths in the admin panel; a 3-month option exists only if the admin adds one. |
| 2. Payment methods? | N-Genius hosted page (card). Wallets are added later by switching them on in N-Genius and in the server setting; the app reads `config.payment_methods`. |
| 3. Charged once or per period? | Once, for the whole period chosen (one invoice). |
| 4. Deposit or admin fee? | No. |
| 5. Hold time? | 30 minutes from creation, restarted on signing and on starting a payment. A started payment keeps the hold for at least 60 minutes. |
| 6. Mandatory documents? Reuse? | Emirates ID is required; passport and trade licence are optional. A document from an earlier booking is reused (`already_on_file`). |
| 7. Several units? Several drafts? | Yes: many units in one booking, and more than one open booking, each with its own units. |
| 8. Lockers vs units? | Same inventory. A locker is a storage unit whose storage type name contains "Locker". Size = width × length; `dimensions` = width × length × height; price = the unit's monthly price. |
| 9. Contract and invoice: when? | At signing. The booking becomes `active` only after payment. Unpaid ones are removed when the hold expires or the booking is cancelled. |
| 10. Test data | Ask the StorageKeys team for a staging customer and sample units. |
| Profile fields needed | Name and email (always present). Phone is shown if set; it is not required to book. |

## 15. Estimates and documents

A customer who booked receives an estimate (quotation). The team may ask for documents (Emirates ID, trade licence) before the contract.

| Request | Purpose |
| --- | --- |
| `POST /estimate-list` | The customer's estimates, in `data` |
| `POST /estimate-required-documents` | Body `estimate_id`. Returns `data`: `[{ id, title, description, uploaded }]` |
| `POST /upload-estimate-documents` | `multipart/form-data`: `estimate_id` and one file per required document as `files[<document id>]`, e.g. `files[3]`. All required documents not yet uploaded must be sent together, otherwise 422 lists the missing ones. Allowed files: PDF, JPG, PNG, WEBP, HEIC or Word, up to 10 MB each; other files get 422. |

## 16. Delete account

#### `GET /delete-account-reasons`

Returns `data`: `[{ "key": "no_longer_need_storage", "label": "I no longer need storage" }, …, { "key": "other", "label": "Other" }]`.

#### `POST /delete-account` (Updated)

| Field | Required | Notes |
| --- | --- | --- |
| `reason` | yes | A `key` from the list |
| `comments` | if reason = `other` | Up to 1000 characters |
| `password` | if `has_password` | The account's password |
| `confirm` | if no password | `true`, for Google/Apple accounts without a password |
| `apple_authorization_code` | no | Apple accounts: run Sign in with Apple again just before deleting and send its `authorizationCode`. The server then revokes the Apple sign-in, as Apple requires. |

```json
{ "status": true, "message": "Your account has been deleted successfully.", "apple_revoked": true }
```

On success, sign the user out and delete the token. 422 with `errors.password` or `errors.confirm` when missing or wrong. Limit: 5 per minute.

## 17. Field values reference

| Field | Values |
| --- | --- |
| Invoice `payment_status` | `Pending` (nothing paid), `Partial`, `Paid` |
| Invoice `balance_amount` | Amount still to pay. `0` means paid. |
| Contract `status` | `Not Approved`, `Approved Level 1`, `Approved Level 2`, `Approved` |
| Contract `is_signed` (in lists) | `Signed` / `Not Signed`. In `/contract-detail` use `data.is_signed` (true / false). |
| Payment `payment_method` | `1` Cash, `2` Bank, `3` Online (card / wallet). Use `payment_method_label`. |
| Move request `type` | `move_in`, `move_out` |
| `status` on orders, payments, move requests | `Active` / `In-Active` |
| Customer `customer_type` | `individual`, `company` |
| Name initials (avatar) | First letters of `first_name` and `last_name` |

### Rate limits (per minute)

| Endpoint | Limit |
| --- | --- |
| `register`, `resend-otp`, `forgot-password`, `delete-account` | 5 |
| `login`, `verify-otp`, `social-login` | 10 |
| Booking `reservations`, `inquiries` | 5 |
| In-app booking: `POST /booking`, `/booking/{id}/pay` | 10 |
| In-app booking: every other `/booking` request | 60 |
| Every other signed-in request | 60 per customer |

Over the limit the server answers **429** with a `Retry-After` header (seconds). Wait that long before trying again.

## 18. Postman collection and testing

- File: `StorageKeys-Customer-App-API.postman_collection.json` (in the same `docs` folder). Import it into Postman.
- Set the collection variable `base_url` (default `https://storagekeys.com`). Run **Sign in** first: it saves the token into the `token` variable for every other request.
- Ask the StorageKeys team for a test customer account. Test payments only against the N-Genius sandbox, never with a real card on the live site.
- Booking and quote requests on the live site create real leads and emails. Tell the StorageKeys team before sending test entries.
- An in-app booking (section 14) holds real units. Cancel test bookings with `DELETE /booking/{id}`, and do not sign or pay them on the live site: signing creates a real contract and invoice.

### Summary of changes for builds that already use this API

| Endpoint | Change (old fields are unchanged) |
| --- | --- |
| `/customer/login` | New `login` field (email or phone); `email` still works |
| `/customer/register` | Optional `phone` |
| `/customer` | New `data.summary` and `data.customer` |
| `/invoice-list` | Optional `status` filter; new `counts`, `vat_amount`, `currency` |
| `/payment-list` | New `invoice`, `order`, `payment_method_label`, `reference` |
| `/order-list` | New `order_items`. The list now always uses the signed-in customer; sending `customer_id` is no longer needed. |
| `/update-profile` | `id` optional; new `company_name`, `city`, `address`; email must not belong to another account |
| `/move-out-request` | Saved as a real move-out (`type: move_out`); refused with 422 while the contract has unpaid invoices |
| New in v1.3 | **v1.9:** VAT is included in booking prices: `vat_inclusive` in `/booking/config` and the quote, `total_excl_vat` in the quote, `total` no longer adds VAT, and booking invoices are `vat_type: "inclusive"`. Discounts per billing frequency come from `discount_rate` (6 months 5%, yearly 10%). **v1.8:** photos from Admin → App Images: `images` in `/booking/config`, and `image_url` on warehouses (no longer always `null`) and floors. **v1.7:** `/update-profile`: `phone` is optional and form errors return 422. Mobile number verification: `/phone/send-otp`, `/phone/verify-otp`, and `phone_verified` / `email_is_private_relay` on every `user`. **v1.6:** `/booking/{id}/pay` takes `return_to: "app"`: pay in Safari / a Chrome Custom Tab (needed for Apple Pay and Google Pay) and come back through `storagekeys://payment-result`. Email/password login no longer signs in a customer deleted by StorageKeys. `/move-request/cancel` and `progress` on `/move-requests`. `user.has_password` in login and social-login. `/reset-password`: 409 `PASSWORD_NOT_SET`. `/customer/register`: duplicate phone refused. `/contract-detail`: `signature_url`. `/booking?status=open`. **v1.5:** `/customer/social-login` asks for `account_type` (and `company_name` for Business) before creating a new account: 422 `ACCOUNT_TYPE_REQUIRED`. Unit `size_sqft` now comes from the unit's size name (for example "100 SQFT"). **v1.4:** the booking config, warehouses, floors, units and quote work without a token (guest booking form). `/sign-contract`: 409 `ALREADY_SIGNED`, 422 for a signature that is not an image. `/upload-estimate-documents`: only PDF, image or Word files. |
| New in v1.2 | `/customer/social-login`: `is_new_user`, 403 `ACCOUNT_DISABLED`. `/customer/login` and `/profile`: `has_password`. `/delete-account`: `confirm` for accounts without a password, `apple_authorization_code`. |
| New in v1.1 | The 15 in-app booking endpoints under `/booking` (section 14) |
| New endpoints | `/customer/social-login`, `/set-password`, `/logout`, `/contract-detail`, `/contract-pdf/{id}`, `/invoice-detail`, `/invoice-pdf/{id}`, `/pending-invoices`, `/move-requests` |

## 19. Handling responses in the app

### Rules

1. **Form error:** the body has an `errors` object. Show each message under its field. This is true even when the status is 401 (older endpoints), so do **not** sign the user out.
2. **Signed out:** HTTP 401 **without** `errors` and with `"message": "Unauthenticated."`. Delete the token and show Sign In. Tokens never expire on a timer; they stop working after logout or account deletion. A password change does not sign out other devices.
3. **Known case:** the body has `error_code` (or `code` on `/booking` endpoints). Handle it with the table below.
4. **Anything else:** show `message`.

Old endpoints that return form errors as **401**: `customer/register`, `customer/verify-otp`, `customer/resend-otp`, `customer/login`, `customer/forgot-password`, `reset-password`, `move-in-request`, `move-out-request`. Every other endpoint uses **422** (`update-profile` too, since v1.7).

### Error codes

| Code | HTTP | Endpoint | What to do |
| --- | --- | --- | --- |
| `OTP_INVALID` / `OTP_EXPIRED` | 401 | verify-otp | Ask for the code again / offer "Resend code" |
| `EMAIL_SEND_FAILED` | 503 | register, resend-otp | The code email could not be sent. Show the message and let the user try again in a few minutes |
| `INVALID_SOCIAL_TOKEN` | 401 | social-login | Ask the user to try again |
| `ACCOUNT_TYPE_REQUIRED` | 422 | social-login | New user: ask Personal / Business (and company name), then send the same id_token again with `account_type` (section 4) |
| `ACCOUNT_DISABLED` | 403 | social-login | Show the message; StorageKeys switched the account off |
| `SOCIAL_EMAIL_REQUIRED` | 422 | social-login | The provider did not share a verified email |
| `SOCIAL_LOGIN_NOT_CONFIGURED` | 503 | social-login | Hide or disable that button |
| `PASSWORD_ALREADY_SET` | 409 | set-password | Show "Change password" instead |
| `PASSWORD_NOT_SET` | 409 | reset-password | Show "Set password" instead |
| `ALREADY_SIGNED` | 409 | sign-contract | Reload the contract; it is already signed |
| `PENDING_INVOICES` | 422 | move-out-request | Show `pending_invoices` and `amount_due` with "Pay now" |
| `ALREADY_CANCELLED` / `MOVE_COMPLETED` | 409 | move-request/cancel | Reload the list |
| `HOLD_EXPIRED` and other booking codes | 409 / 410 / 422 | `/booking/...` | See section 14 |

### Fields that can be `null`

Laravel returns every database column, so responses carry more fields than the app needs. Use the fields shown in each section. These are the ones that are often `null`:

| Where | Fields |
| --- | --- |
| Profile (`/profile` `data`) | `company_name`, `phone`, `mobile`, `address`, `country`, `state`, `city`, `dob`, `primary_contact.profile_pic` |
| Contract | `start_date`, `end_date`, `description`, `insurance_*`, `insurance`, `estimate`, `contract_template`, `created_at`, `updated_at`; in `/contract-detail`: `agreement_html` (no template: use the PDF) and `signature_url` (not signed yet) |
| Invoice | `contract_id` and `contract` (shop-order invoices), `order_id`, `due_date`, `note`, `remarks`, `payment_method` |
| Move request | `note`, `contract` |
| Booking | `hold_expires_at` (once paid or cancelled), `contract_id`, `invoice_id`, `paid_at`, `signed_at`, `cancelled_at` |
| Booking catalog | `image_url` on warehouses and floors (no photo uploaded yet) |

Money: `contract_value` and `amount_received` come as **strings** (`"8820"`, `"735.00"`); most other amounts are numbers. Parse both. For invoices, use the calculated `totals` / `balance_amount` rather than adding up items yourself.

### PDFs

`GET /contract-pdf/{id}` and `GET /invoice-pdf/{id}` return the raw PDF (`application/pdf`, shown inline), not JSON. Send the Bearer token, save the bytes to a file, then open or share it. A contract that is not signed yet comes without the signature. Check the status code first: 404 returns JSON (`"…not found"`).
