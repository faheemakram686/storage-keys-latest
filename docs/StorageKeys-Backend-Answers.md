# StorageKeys Customer App: Answers to BACKEND_QUESTIONS.md

All JSON on this page is a **real response body** captured from the backend on 2026-12-11. Only repeated or very long parts have been cut, marked with `…`. The test customer data is made up.

Base URL: `{{base_url}}/customer-api`. Every protected call needs `Authorization: Bearer <token>` and `Accept: application/json`.

**Backend changes made while answering these questions** (all covered by automated tests):

| Change | Where |
|---|---|
| `has_password` is now also inside the `user` object | login, social-login |
| `POST /profile` returns `has_password` and `social_providers` at the top level | profile |
| Register refuses a phone number that another account already uses | register |
| `POST /reset-password` (change password) returns `409 PASSWORD_NOT_SET` for accounts that have no password | reset-password |
| Every move request has a new `progress` field: `pending`, `completed` or `cancelled` | move-requests |
| New endpoint `POST /move-request/cancel` | move requests |
| Contract detail has a new `signature_url` field | contract-detail |
| `GET /booking?status=open` lists every booking that is still in progress | booking |

---

## 1. Response samples

**How to read null values.** Laravel returns every database column, so you will see many fields. The tables below list only the fields the app should use. "Can be null" means you must handle `null`. Any field not listed can be ignored.

### 1.1 `POST /profile`

Request body: none.

```json
HTTP 200
{
  "data": {
    "id": 541,
    "customer_type": "individual",
    "company_name": "Mansoori Trading LLC",
    "customer_name": "Ahmed Al Mansoori",
    "full_display_name": "Ahmed Al Mansoori",
    "email": "ahmed.mansoori@example.com",
    "phone": "+971 50 123 4567",
    "mobile": null,
    "address": null,
    "country": null,
    "state": null,
    "city": "Dubai",
    "dob": null,
    "status": "Active",
    "invoice_reminders_enabled": 0,
    "created_at": "2026-12-11 11:00",
    "updated_at": "2026-12-11T11:23:26.000000Z",
    "primary_contact": {
      "id": 541,
      "customer_id": 541,
      "first_name": "Ahmed",
      "last_name": "Al Mansoori",
      "email": "ahmed.mansoori@example.com",
      "phone": "+971 50 123 4567",
      "contact_type": "primary",
      "profile_pic": null,
      "status": "Active",
      "active_email": "ahmed.mansoori@example.com"
    }
  },
  "status": true,
  "message": "Customer data",
  "has_password": true,
  "social_providers": []
}
```

| Field | Type | Can be null | Notes |
|---|---|---|---|
| `data.customer_name`, `data.full_display_name` | string | no | Use `full_display_name` as the display name |
| `data.company_name` | string | **yes** | Only for company customers |
| `data.email` | string | no | |
| `data.phone`, `data.mobile` | string | **yes** | Phone is optional at registration |
| `data.address`, `country`, `state`, `city`, `dob` | string | **yes** | |
| `data.primary_contact` | object | **yes** in theory | Always present for app users |
| `data.primary_contact.profile_pic` | string | **yes** | |
| `has_password` | bool | no | `false` for Google/Apple accounts that never set a password |
| `social_providers` | array of string | no | `[]`, `["google"]`, `["apple"]` or both |

### 1.2 `POST /contract-detail`

Request body: `{ "contract_id": 121 }`

```json
HTTP 200
{
  "status": true,
  "message": "Contract detail",
  "data": {
    "contract": {
      "id": 121,
      "customer_id": 541,
      "estimate_id": 1,
      "template_id": null,
      "subject": "Climate-Controlled Unit B-204",
      "contract_value": "8820",
      "insurance_id": null,
      "insurance_amount": null,
      "contract_type": null,
      "start_date": "2026-06-01",
      "end_date": "2027-05-31",
      "description": "12 month storage agreement",
      "sign_image": "6b1bce954ec17d74fe335.png",
      "status": "Approved",
      "is_accepted": 1,
      "is_signed": "Signed",
      "created_at": null,
      "updated_at": null,
      "hashid": "QpNO6N6Or6",
      "contract_template": null,
      "estimate": null,
      "contract_storage_units": [],
      "customer": { "id": 541, "customer_name": "Ahmed Al Mansoori", "…": "…" },
      "insurance": null
    },
    "agreement_html": null,
    "is_signed": true,
    "signature_url": "https://<domain>/storage/uploads/contract_sign_images/6b1bce954ec17d74fe335.png",
    "pdf_url": "https://<domain>/customer-api/contract-pdf/121",
    "currency": "AED"
  }
}
```

Not found or not yours:

```json
HTTP 404
{ "status": false, "message": "Contract not found" }
```

| Field | Type | Can be null | Notes |
|---|---|---|---|
| `contract.contract_value` | **string** | **yes** | A number sent as a string, e.g. `"8820"`. Parse it. |
| `contract.start_date`, `end_date` | string `YYYY-MM-DD` | **yes** | |
| `contract.description` | string | **yes** | |
| `contract.status` | string | no | `Approved`, `Pending`, … (shown to staff) |
| `contract.is_signed` | string | no | `"Signed"` or `"Unsigned"`. Prefer the boolean `data.is_signed`. |
| `contract.insurance_*`, `contract.insurance` | | **yes** | Null when no insurance |
| `contract.contract_storage_units` | array | no (may be empty) | Units on the contract |
| `contract.created_at`, `updated_at` | string | **yes** | Old contracts have no dates |
| `data.agreement_html` | string | **yes** | Contract text as HTML. Null when the contract has no template. Use the PDF in that case. |
| `data.is_signed` | bool | no | |
| `data.signature_url` | string | **yes** | Null until the customer signs |
| `data.pdf_url` | string | no | See section 6 |

### 1.3 `POST /invoice-detail`

Request body: `{ "invoice_id": 226 }`

```json
HTTP 200
{
  "status": true,
  "message": "Invoice detail",
  "data": {
    "invoice": {
      "id": 226,
      "customer_id": 541,
      "contract_id": 121,
      "order_id": null,
      "type": "invoice",
      "invoice_no": "INV-2026-0061-1124",
      "invoice_date": "2026-04-30",
      "due_date": "2026-05-10",
      "sub_total": 700,
      "vat": 5,
      "vat_type": "exclusive",
      "grand_total": 735,
      "note": null,
      "remarks": null,
      "payment_method": null,
      "status": "Active",
      "payment_status": "Paid",
      "created_at": "2026-12-11 11:00",
      "updated_at": "2026-12-11T11:23:27.000000Z",
      "hashid": "2krY4DdYn6",
      "payments": [ { "id": 105, "amount_received": "735.00", "…": "…" } ],
      "invoice_items": [],
      "contract": {
        "id": 121,
        "subject": "Climate-Controlled Unit B-204",
        "start_date": "2026-06-01",
        "end_date": "2027-05-31",
        "contract_value": "8820",
        "hashid": "QpNO6N6Or6"
      }
    },
    "totals": {
      "currency": "AED",
      "sub_total": 700,
      "vat_percent": 5,
      "vat_type": "exclusive",
      "vat_amount": 35,
      "grand_total": 735,
      "paid_amount": 735,
      "balance_amount": 0
    },
    "payments": [
      {
        "id": 105,
        "reference": "PAY-105",
        "payment_date": "2026-05-08",
        "amount": 735,
        "payment_method": 3,
        "payment_method_label": "Online",
        "status": "Active"
      }
    ],
    "pdf_url": "https://<domain>/customer-api/invoice-pdf/226"
  }
}
```

Not found or not yours: `HTTP 404 { "status": false, "message": "Invoice not found" }`

| Field | Type | Can be null | Notes |
|---|---|---|---|
| `invoice.contract_id` | int | **yes** | Null for shop-order invoices |
| `invoice.order_id` | int | **yes** | Set only for shop-order invoices |
| `invoice.due_date` | string | **yes** | |
| `invoice.note`, `remarks`, `payment_method` | | **yes** | |
| `invoice.payment_status` | string | no | `Pending`, `Partial`, `Paid` |
| `invoice.contract` | object | **yes** | Null when `contract_id` is null |
| `invoice.invoice_items` | array | no (may be empty) | |
| `totals.*` | number | no | **Use `totals` for money.** It is already calculated. |
| `payments[]` | array | no (may be empty) | Clean list for the UI |

### 1.4 `POST /pending-invoices`

Request body: `{}` for all contracts, or `{ "contract_id": 121 }` for one contract.

```json
HTTP 200
{
  "status": true,
  "message": "Pending invoices",
  "data": {
    "currency": "AED",
    "count": 1,
    "amount_due": 735,
    "invoices": [
      {
        "id": 225,
        "invoice_no": "INV-2026-0087-ce36",
        "contract_id": 121,
        "invoice_date": "2026-05-31",
        "due_date": "2026-06-10",
        "grand_total": 735,
        "paid_amount": 0,
        "balance_amount": 735,
        "payment_status": "Pending",
        "currency": "AED"
      }
    ]
  }
}
```

No pending invoices: `count: 0`, `amount_due: 0`, `invoices: []`. Only `contract_id` and `due_date` inside an invoice can be null.

### 1.5 `POST /move-requests`

Request body: `{}` for all, or `{ "type": "move_in" }` / `{ "type": "move_out" }`.

```json
HTTP 200
{
  "status": true,
  "message": "Move requests",
  "data": [
    {
      "id": 55,
      "customer_id": 541,
      "contract_id": 121,
      "type": "move_in",
      "note": "Arriving with a small van",
      "request_date": "2026-06-18",
      "status": "Active",
      "is_deleted": 0,
      "created_at": "2026-12-11T11:23:27.000000Z",
      "updated_at": "2026-12-11T11:23:27.000000Z",
      "progress": "pending",
      "contract": {
        "id": 121,
        "subject": "Climate-Controlled Unit B-204",
        "start_date": "2026-06-01",
        "end_date": "2027-05-31",
        "hashid": "QpNO6N6Or6"
      }
    }
  ]
}
```

| Field | Can be null | Notes |
|---|---|---|
| `note` | **yes** | |
| `contract` | **yes** | Null if the contract was removed |
| `progress` | no | **Use this for the status badge.** See section 5. |
| `status` | no | Record flag only (`Active` / `In-Active`). Do not show it. |

### 1.6 `POST /logout`

Request body: `{}` for this device, or `{ "all_devices": true }` for every device.

```json
HTTP 200
{ "status": true, "message": "Logged out successfully" }
```

### 1.7 `POST /set-password`

Request body: `{ "password": "NewPass123", "password_confirmation": "NewPass123" }`

```json
HTTP 200
{ "status": true, "message": "Password set successfully" }
```

```json
HTTP 422
{
  "status": false,
  "message": "validation error",
  "errors": { "password": ["The password must be at least 8 characters."] }
}
```

```json
HTTP 409
{
  "status": false,
  "message": "This account already has a password. Use change password instead.",
  "error_code": "PASSWORD_ALREADY_SET"
}
```

---

## 2. Registration and phone number

- **Phone is optional.** It can be left out.
- **Accepted formats**: `+971 50 123 4567`, `+971501234567`, `0501234567`, `00971501234567`. The rule is 7 to 20 characters made of digits, spaces, `-`, `(`, `)` and an optional leading `+`. A country code is **not** required. We store what you send. We recommend sending E.164 (`+971501234567`).
- **Duplicate phone**: now refused. Numbers are compared by digits, so `+971 50 123 4567` and `0501234567` count as the same number.

```json
HTTP 401
{
  "status": false,
  "message": "validation error",
  "errors": { "phone": ["This phone number is already used by another account."] }
}
```

> Register is one of the older endpoints. Its form errors come back as **401 with `errors`**, not 422. See section 8.

- A duplicate email gets the same shape with `errors.email`.
- Login also works with a phone number. Send it in the `login` field.

## 3. Set password and `has_password`

- **Where to read it**:
  - `user.has_password` in the login and social-login responses (also repeated at the top level as `has_password`).
  - `has_password` at the top level of `POST /profile`.
- **Email/password accounts** always have `true`.
- **Google/Apple accounts** start with `false` until they call `/set-password`.
- **After `/set-password`**:
  - No new token is returned.
  - The current token stays valid. Keep using it.
  - Call `/profile` again (or set `has_password = true` locally).
- **Change password** (`POST /reset-password` with `current_password`, `password`, `password_confirmation`) on an account without a password now returns:

```json
HTTP 409
{
  "status": false,
  "message": "This account has no password yet. Please set a password first.",
  "error_code": "PASSWORD_NOT_SET"
}
```

**Suggested UI**: if `has_password` is false, show "Set password" (calls `/set-password`). Otherwise show "Change password" (calls `/reset-password`).

## 4. Logout

- The token stops working **immediately**. The next call with it gets `401 {"message":"Unauthenticated."}`.
- `{"all_devices": true}` deletes every token of this user, so the user is logged out on all phones.
- Calling logout again with a token that is already invalid returns:

```json
HTTP 401
{ "message": "Unauthenticated." }
```

Treat this as a successful logout: clear the token locally and go to the login screen.
- Push notification tokens are not stored by the backend yet, so there is nothing to unregister.

## 5. Move requests

**Statuses.** Use the new `progress` field:

| `progress` | Meaning | Can cancel? |
|---|---|---|
| `pending` | Sent, the team has not done the move yet | yes |
| `completed` | Staff have recorded the move in or move out for this contract | no |
| `cancelled` | Cancelled by the customer or the team | no |

**Filter.** `type` can be `move_in`, `move_out`, or left out / `""` for all. Any other value gets 422.

**Create** (`POST /move-in-request` and `POST /move-out-request`):

| Field | Required | Notes |
|---|---|---|
| `contract_id` | yes | Must be the customer's own contract |
| `date` | yes | `YYYY-MM-DD` |
| `note` | no | Free text |
| `customer_id` | no | You can drop it. The server takes it from the token. If sent, it is ignored. |
| `request_type` | no | Old field. Used as the note only when `note` is empty. You can drop it. |

Create response:

```json
HTTP 200
{
  "movieRequest": {
    "customer_id": 541,
    "contract_id": 121,
    "type": "move_in",
    "request_date": "2026-06-18",
    "note": "Arriving with a small van",
    "status": "Active",
    "updated_at": "2026-12-11T11:23:27.000000Z",
    "created_at": "2026-12-11T11:23:27.000000Z",
    "id": 55
  },
  "status": true,
  "message": "Request save successfully"
}
```

(`movieRequest` is a spelling mistake in the old key. It is kept so older app builds keep working.)

**Move out is blocked when money is owed:**

```json
HTTP 422
{
  "status": false,
  "message": "Please pay outstanding balances before moving out.",
  "error_code": "PENDING_INVOICES",
  "pending_invoices": [
    {
      "id": 225,
      "invoice_no": "INV-2026-0087-ce36",
      "contract_id": 121,
      "invoice_date": "2026-05-31",
      "due_date": "2026-06-10",
      "grand_total": 735,
      "paid_amount": 0,
      "balance_amount": 735,
      "payment_status": "Pending",
      "currency": "AED"
    }
  ],
  "amount_due": 735
}
```

Show the list and a "Pay now" button (`POST /pay-invoice`).

**Cancel (new).** `POST /move-request/cancel` with `{ "id": 55 }`

```json
HTTP 200
{
  "status": true,
  "message": "Move request cancelled",
  "data": {
    "id": 55,
    "customer_id": 541,
    "contract_id": 121,
    "type": "move_in",
    "note": "Arriving with a small van",
    "request_date": "2026-06-18",
    "status": "In-Active",
    "is_deleted": 0,
    "created_at": "2026-12-11T11:23:27.000000Z",
    "updated_at": "2026-12-11T11:23:28.000000Z",
    "progress": "cancelled"
  }
}
```

| Case | Response |
|---|---|
| Already cancelled | `409 { "status": false, "message": "This request is already cancelled.", "error_code": "ALREADY_CANCELLED" }` |
| Move already done | `409`, `error_code: "MOVE_COMPLETED"` |
| Not found or not yours | `404` |

There is no edit endpoint. To change a date, cancel the request and create a new one.

## 6. PDFs

| | Contract | Invoice |
|---|---|---|
| URL | `GET /contract-pdf/{contract_id}` | `GET /invoice-pdf/{invoice_id}` |
| Also given as | `data.pdf_url` in contract-detail | `data.pdf_url` in invoice-detail |

- **Auth**: Bearer token required. The URL does not work in a browser without the header. Download it with your HTTP client, save it to a file, then open it with the PDF viewer or share sheet.
- **Response**: raw PDF bytes, `Content-Type: application/pdf`, `Content-Disposition: inline` with file name `contract-<id>.pdf` or `<invoice_no>.pdf`. It is not JSON and not base64.
- **Unsigned contract**: you get the same PDF without the signature block filled in.
- **Not yours or not found**: `404` with JSON `{ "status": false, "message": "…not found" }`. Check the status code before saving the file.
- **Size and limits**: a typical file is 50–300 KB. There is no size limit. The normal rate limit applies (60 requests per minute).

## 7. Booking: resume and payment

- **Find a booking to resume**:
  - `GET /booking?status=open` returns every booking that is still in progress (`draft`, `documents_pending`, `awaiting_signature`, `awaiting_payment`).
  - `GET /booking?status=awaiting_payment` returns only those waiting for payment.
  - Each booking has `status` and `hold_expires_at`. Open the screen that matches `status`: `draft` / `documents_pending` → documents, `awaiting_signature` → agreement, `awaiting_payment` → payment.
- **Pay again**: calling `POST /booking/{id}/pay` again is safe. It creates a fresh N-Genius order, returns a new `payment_url` and restarts the hold timer. The old link stops being useful.
- **Paid, but the app was closed before the redirect**:
  - When the app opens, call `GET /booking/{id}`. The server checks the payment with N-Genius and returns `status: "active"`.
  - The N-Genius webhook and a reconcile job also update it in the background, so nothing is lost.
- **Hold expired**:
  - The booking becomes `status: "expired"` and the units are freed.
  - Any change to an expired booking returns `410` with `error_code: "HOLD_EXPIRED"`.
  - Start a new booking in that case.

Full details are in `StorageKeys-Booking-API.md`.

## 8. Sessions and errors

**Expired or invalid token.** Every protected endpoint returns exactly this:

```json
HTTP 401
{ "message": "Unauthenticated." }
```

Tokens do not expire on a timer. They stop working only on logout or account deletion. A password change does not log out other devices; use logout with `all_devices: true` for that. On this 401, clear the token and show the login screen.

**Form errors.** Two styles exist, because older endpoints are kept the same for apps already released:

| Style | Endpoints |
|---|---|
| **401** + `errors` (old) | `customer/register`, `customer/verify-otp`, `customer/resend-otp`, `customer/login`, `customer/forgot-password`, `update-profile`, `reset-password`, `move-in-request`, `move-out-request` |
| **422** + `errors` (new) | Everything else: `sign-contract`, `set-password`, `contract-detail`, `invoice-detail`, `pending-invoices`, `move-requests`, `move-request/cancel`, `delete-account`, every `booking/*` endpoint, `customer/social-login`. (The estimate endpoints send 422 with only a `message`, no `errors`.) |

Both styles use the same body:

```json
{ "status": false, "message": "validation error", "errors": { "field": ["message"] } }
```

**Safe rule for the app**:
1. If the body has `errors`, it is a form error. Show the messages next to the fields. This applies even when the status is 401.
2. If it is 401 **without** `errors` and the message is `Unauthenticated.`, log the user out.
3. If the body has `error_code`, handle that case (see the codes below).
4. Otherwise, show `message`.

**Error codes you may see**: `PASSWORD_ALREADY_SET`, `PASSWORD_NOT_SET`, `PENDING_INVOICES`, `ALREADY_CANCELLED`, `MOVE_COMPLETED`, `ALREADY_SIGNED` (sign-contract on a signed contract, 409), `INVALID_SOCIAL_TOKEN`, `ACCOUNT_DISABLED`, and the booking codes in the booking document.

**Rate limits** (per user, or per IP before login):

| Limit | Endpoints |
|---|---|
| 5 / minute | register, resend-otp, forgot-password, delete-account |
| 10 / minute | login, verify-otp, social-login, booking create, booking pay |
| 60 / minute | everything else |

Going over the limit returns `429` with a `Retry-After` header (in seconds). Wait that long before trying again.

## 9. Google and Apple login

Answered in full in `StorageKeys-Social-Login-API.md`. In short:

- `POST /customer/social-login` with:
  - `provider` (`google` or `apple`)
  - `id_token`
  - for Apple, optional `first_name` / `last_name` from the first sign-in
- The response has the same shape as login, plus `is_new_user` and `has_password`.
- A disabled account gets `403` with `error_code: "ACCOUNT_DISABLED"`. A bad or expired token gets `401` with `INVALID_SOCIAL_TOKEN`.
- **Delete account for Apple users**: send `apple_authorization_code` (from a fresh Apple sign-in) so the backend can revoke the Apple link, as Apple requires. Accounts without a password send `confirm: true` instead of `password`.
- The Google Web client ID and the Apple key must be set on the server by the account owner before social login works in production.
