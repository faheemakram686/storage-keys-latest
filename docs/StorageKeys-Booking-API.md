# StorageKeys Customer App: Booking API

**Audience:** mobile app developer
**Version:** 1.0, 11 December 2026
**Built from:** `BOOKING_API_REQUIREMENTS.md`

This document covers booking a storage unit or locker inside the app by a **signed-in customer** (the "Need more space?" banner on Home). It follows the booking requirements document: the response shapes are the ones asked for there, and the examples are real server responses. Everything else in the app (sign in, contracts, invoices, payments) is in the full *StorageKeys Customer App API Guide*.

## Contents

1. [Basics](#1-basics)
2. [Flow and statuses](#2-flow-and-statuses)
3. [Errors](#3-errors)
4. [Catalog](#4-catalog)
5. [Price and hold](#5-price-and-hold)
6. [Documents](#6-documents)
7. [Agreement and signature](#7-agreement-and-signature)
8. [Payment](#8-payment)
9. [Resume, list and cancel](#9-resume-list-and-cancel)
10. [Answers to the backend questions](#10-answers-to-the-backend-questions)
11. [Endpoint summary and testing](#11-endpoint-summary-and-testing)

---

## 1. Basics

| Item | Value |
|---|---|
| Base URL | `https://storagekeys.com/customer-api/booking` |
| Headers | `Accept: application/json`, `Authorization: Bearer <token>` (the token from sign in). JSON bodies use `Content-Type: application/json`; document upload uses `multipart/form-data`. |
| Currency / dates | AED. Dates are `YYYY-MM-DD`. Times such as `hold_expires_at` are UTC (`2026-12-11T10:51:08Z`). |
| Rate limits | `POST /booking` and `/booking/{id}/pay`: 10 per minute. Every other booking request: 60 per minute. |

The customer's name, email and phone come from the token, so the app never sends them.

> **Response style.** These booking endpoints use the new format from the booking requirements. The data is the top-level JSON, with no `status` / `message` wrapper. Errors are `{ "message", "code" }`. Form errors are **HTTP 422** with `{ "message", "errors": { "field": ["…"] } }`.

---

## 2. Flow and statuses

```
config → warehouses → floors → units → quote (as often as needed)
  → POST /booking (holds the units) → documents → agreement → sign
  → pay (N-Genius page in a WebView) → verify-payment → confirmation
```

| Status | Meaning, and what the app shows |
|---|---|
| `draft` | Just created. The units are held until `hold_expires_at`. |
| `documents_pending` | A document was uploaded, but a required one is still missing. |
| `awaiting_signature` | All required documents are in (uploaded, or already on file). Show the agreement. |
| `awaiting_payment` | Signed. The contract and invoice exist. Show the payment step. |
| `active` | Paid. Show the confirmation. The booking is in Contracts, Invoices, Payments and Home. |
| `cancelled` | The customer left the booking (`DELETE /booking/{id}`). The units were released. |
| `expired` | Not paid in time. The units were released. Send the user back to the unit picker. |

- A locker booking skips the "Space needed", "Estimate" and "Review" steps.
- A booking never becomes `active` without a payment confirmed by N-Genius.

---

## 3. Errors

| HTTP | `code` | When, and what the app should do |
|---|---|---|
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
{
  "message": "Some of the selected units are no longer available.",
  "code": "UNIT_UNAVAILABLE",
  "unavailable_unit_ids": [165, 166]
}
```

```json
{
  "message": "This billing frequency is not offered.",
  "errors": { "billing_months": ["This billing frequency is not offered."] }
}
```

---

## 4. Catalog

### `GET /booking/config`

Everything the booking screens need. Do not hard-code prices, discounts, add-ons or documents in the app.

```json
{
  "currency": "AED",
  "vat_rate": 0.05,
  "extras": [
    { "key": "84", "label": "Insurance", "category": "insurance", "price": 100 },
    { "key": "83", "label": "Tape", "category": "packing", "price": 75 }
  ],
  "billing_frequencies": [
    { "id": 124, "months": 1,  "label": "Monthly",        "discount_rate": 0 },
    { "id": 125, "months": 6,  "label": "Every 6 months", "discount_rate": 0.1 },
    { "id": 126, "months": 12, "label": "Yearly",         "discount_rate": 0.15 }
  ],
  "min_space_sqft": 25,
  "min_start_date": "2026-12-11",
  "hold_minutes": 30,
  "documents": [
    { "type": "emirates_id",   "label": "Emirates ID",   "required": true },
    { "type": "passport",      "label": "Passport",      "required": false },
    { "type": "trade_licence", "label": "Trade Licence", "required": false }
  ],
  "document_rules": { "max_size_mb": 5, "mime": ["application/pdf", "image/jpeg", "image/png"] },
  "payment_methods": ["card"],
  "terms": { "version": "42-20261211102108", "html": "<p>Booking terms for …</p>" }
}
```

- `extras[].key` is the add-on id, as a string. Send these keys back in `extras`.
- `billing_frequencies` come from the term lengths set up in the admin panel. Show only these. There is no 3-month option unless the admin adds one.
- `payment_methods` lists the buttons to show. It is `["card"]` until wallets are switched on (see [section 8](#8-payment)).

### `GET /booking/warehouses`

```json
{
  "data": [
    {
      "id": 62,
      "name": "Sharjah Warehouse",
      "location": "Industrial Area 13, Sharjah",
      "total_sqft": 1840,
      "available_sqft": 1325,
      "availability_percent": 72,
      "available_units": 24,
      "image_url": null,
      "active": true
    }
  ]
}
```

`availability_percent` is free space ÷ total space. It drives the progress bar.

### `GET /booking/warehouses/{id}/floors?type=unit`

`type` is optional: `unit` or `locker`.

```json
{
  "data": [
    {
      "key": "62",
      "name": "Ground Floor",
      "description": "Drive-up loading",
      "rate_per_sqft_month": 20,
      "available_units": 3,
      "total_units": 3,
      "available_sqft": 100
    }
  ]
}
```

- `key` is the floor id, as a string. Use it as `floor` in the units request.
- `rate_per_sqft_month` is the floor's total monthly price ÷ total sq ft, so it already includes any difference between warehouses.

### `GET /booking/warehouses/{id}/units?floor=62&type=unit`

Optional query: `floor`, `type`, `min_sqft`, `start_date`. Unavailable units are included with `"available": false` so the app can grey them out.

```json
{
  "data": [
    { "id": 165, "code": "A-01", "type": "unit", "floor": "62", "size_sqft": 25,
      "dimensions": "5 × 5 × 8", "monthly_price": 500, "available": true },
    { "id": 166, "code": "A-02", "type": "unit", "floor": "62", "size_sqft": 50,
      "dimensions": "5 × 10 × 8", "monthly_price": 1000, "available": false }
  ]
}
```

A unit is `available` only if all of these are true:

- it is vacant today
- it is not under maintenance
- it is not under another contract
- it is not held by another customer's unfinished booking

`start_date` does not change the result. A unit that frees up later (for example after a move-out) shows as available once staff record the move-out.

---

## 5. Price and hold

### `POST /booking/quote`

Call it whenever the selection changes. It creates nothing. The app shows these numbers and never calculates the price itself.

Request:

```json
{
  "warehouse_id": 62,
  "type": "unit",
  "unit_ids": [165, 166],
  "billing_months": 6,
  "extras": ["83", "84"],
  "start_date": "2026-12-14"
}
```

Response:

```json
{
  "capacity_sqft": 75,
  "rate_per_sqft_month": 20,
  "monthly_rent": 1500,
  "billing_months": 6,
  "term_length_id": 125,
  "rent": 9000,
  "discount_rate": 0.1,
  "discount": 900,
  "extras": 175,
  "extras_breakdown": [
    { "key": "83", "label": "Tape", "amount": 75 },
    { "key": "84", "label": "Insurance", "amount": 100 }
  ],
  "subtotal": 8275,
  "vat_rate": 0.05,
  "vat": 413.75,
  "total": 8688.75,
  "currency": "AED"
}
```

Pricing rule:

```
monthly_rent = sum of the selected units' monthly prices
rent         = monthly_rent × billing_months
discount     = rent × discount_rate
subtotal     = rent − discount + extras      (add-ons are a one-off flat price)
vat          = subtotal × vat_rate
total        = subtotal + vat
```

The quote returns 422 when:

- a unit is not in the warehouse, or not of the chosen type
- a locker booking has more than one locker
- the billing frequency is not offered
- an extra is unknown
- `start_date` is in the past

### `POST /booking`: create and hold

The body is the same as the quote, plus `space_needed_sqft` for units. `space_needed_sqft` must be at least `min_space_sqft`, and the units must add up to at least this size. A locker booking takes exactly one locker and no `space_needed_sqft`.

Optional header: `Idempotency-Key: <uuid>`.

```json
{
  "warehouse_id": 62,
  "type": "unit",
  "space_needed_sqft": 60,
  "unit_ids": [165, 166],
  "start_date": "2026-12-14",
  "billing_months": 6,
  "extras": ["83", "84"]
}
```

Response `201`:

```json
{
  "booking_id": 40,
  "reference": "SK-2026-00040",
  "status": "draft",
  "hold_expires_at": "2026-12-11T10:51:08Z",
  "quote": { "...": "same as /quote" },
  "required_documents": ["emirates_id"],
  "already_on_file": [],
  "documents": [
    { "type": "emirates_id", "label": "Emirates ID", "required": true,
      "uploaded": false, "already_on_file": false, "file_name": null, "size_bytes": null }
  ],
  "created": true
}
```

- The units are held for `hold_minutes` (30). Show a countdown from `hold_expires_at` (UTC).
- Sending the same units again while the hold runs, or the same `Idempotency-Key`, returns the existing booking with HTTP 200 and `"created": false`.
- If another customer holds or has booked a unit, the response is 409 `UNIT_UNAVAILABLE`.
- `already_on_file` lists document types the customer uploaded for an earlier booking. The app can skip those uploads; the saved copy is reused when signing.

---

## 6. Documents

### `POST /booking/{id}/documents`

Send `multipart/form-data` with two fields:

- `type`: `emirates_id`, `passport` or `trade_licence`
- `file`: PDF, JPG or PNG, up to 5 MB

Uploading the same type again replaces the file.

```json
{ "type": "emirates_id", "file_name": "eid.pdf", "size_bytes": 184320, "uploaded": true, "status": "awaiting_signature" }
```

A wrong file type or a file that is too large returns 422 with `errors.file`. The files are private and cannot be opened by URL.

### `DELETE /booking/{id}/documents/{type}`

```json
{ "type": "passport", "deleted": true, "status": "awaiting_signature" }
```

If nothing of that type was uploaded, the response is 404. Documents cannot change after signing (409 `ALREADY_SIGNED`).

---

## 7. Agreement and signature

### `GET /booking/{id}/agreement`

```json
{
  "booking_id": 40,
  "reference": "SK-2026-00040",
  "status": "awaiting_signature",
  "customer": { "name": "Sara Khan", "email": "sara@example.com", "phone": "+971 50 1234567", "company_name": null },
  "warehouse": "Sharjah Warehouse",
  "units": [ { "id": 165, "code": "A-01", "size_sqft": 25, "monthly_price": 500 } ],
  "start_date": "2026-12-14",
  "end_date": "2027-06-13",
  "billing_months": 6,
  "quote": { "...": "..." },
  "terms_version": "42-20261211102108",
  "terms_html": "<p>… Units: A-01, A-02. Start 14 Dec 2026 …</p>",
  "signed": false,
  "pdf_url": null
}
```

- `terms_html` is the contract template from the admin panel, with the customer's and the booking's details filled in. Show it in a WebView.
- After signing, `pdf_url` is the contract PDF (`/customer-api/contract-pdf/{contract_id}`). It needs the Bearer token.

### `POST /booking/{id}/sign`

JSON or multipart. The fields:

- `signature`: a base64 PNG or JPG, up to 2 MB. A data URL like `data:image/png;base64,…` also works. In multipart, send an image file instead.
- `terms_accepted` and `open_ended_accepted`: both must be `true`.
- `terms_version`: send the value from the agreement.

```json
{
  "signature": "data:image/png;base64,iVBORw0…",
  "terms_accepted": true,
  "open_ended_accepted": true,
  "terms_version": "42-20261211102108"
}
```

Response:

```json
{
  "signed": true,
  "booking_id": 40,
  "status": "awaiting_payment",
  "contract_id": 66,
  "contract_hashid": "B3AgRMrOD4",
  "invoice_id": 132,
  "signature_url": "https://storagekeys.com/storage/uploads/contract_sign_images/6b1bce95….png",
  "hold_expires_at": "2026-12-11T10:51:09Z"
}
```

- Signing creates the estimate, the signed contract and the invoice straight away. They show in `contract-list` and `invoice-list` (the invoice as unpaid). The hold restarts for another 30 minutes.
- 422 errors:
  - `errors.documents`: a required document is missing
  - `errors.terms_accepted` or `errors.open_ended_accepted`
  - `errors.signature`
  - `errors.terms_version`: the terms changed, so load the agreement again
- Signing twice returns the same contract.

---

## 8. Payment

### `POST /booking/{id}/pay`

Request:

```json
{ "method": "card" }
```

Response:

```json
{
  "booking_id": 40,
  "invoice_id": 132,
  "amount": 8688.75,
  "currency": "AED",
  "method": "card",
  "payment_url": "https://paypage.ngenius-payments.com/?code=…",
  "order_reference": "3f6b1e2a-…",
  "hold_expires_at": "2026-12-11T10:51:09Z"
}
```

1. Open `payment_url` in a WebView. Card details are entered on the N-Genius page, never in the app.
2. Close the WebView when its URL contains `/redirect-response` (payment finished) or `/invoice-to-customer/` (user cancelled). This is the same as the existing invoice payment flow.
3. Call `verify-payment`.

Payment rules:

- The whole booking period is charged at once (for example 6 months).
- The custom card form in the design becomes a "Pay by card" button.
- Apple Pay, Google Pay and Samsung Pay are not offered yet. Show only what `config.payment_methods` lists; any other method returns 422.

### `POST /booking/{id}/verify-payment`

Body: `order_reference` from `pay`. It is optional; without it the latest payment is used.

Paid:

```json
{
  "paid": true,
  "status": "active",
  "booking_id": 40,
  "reference": "SK-2026-00040",
  "paid_via": "Card",
  "paid_amount": 8688.75,
  "paid_at": "2026-12-11T10:21:09Z",
  "invoice_id": 132,
  "contract_id": 66,
  "contract_hashid": "B3AgRMrOD4",
  "start_date": "2026-12-14"
}
```

Not paid:

```json
{
  "paid": false,
  "status": "awaiting_payment",
  "reference": "SK-2026-00040",
  "message": "The payment is still being processed. Please check again shortly.",
  "payment_state": "STARTED",
  "hold_expires_at": "2026-12-11T10:51:09Z"
}
```

- Both answers are HTTP 200. Check `paid`.
- On `paid: true`, show the confirmation and refresh Home, Contracts, Invoices and Payments.
- On `paid: false`, the user can pay again until the hold expires.
- After a `pay` call the units stay held for at least 60 minutes, so a slow payment is not lost.
- 502 `PAYMENT_GATEWAY_ERROR` means N-Genius could not be reached. Try again.
- If the app closes during payment, the server still records the payment, and `GET /booking/{id}` then shows `active`.

---

## 9. Resume, list and cancel

### `GET /booking/{id}`

Use it to resume after the app was closed.

```json
{
  "booking_id": 40,
  "reference": "SK-2026-00040",
  "status": "awaiting_payment",
  "hold_expires_at": "2026-12-11T10:51:09Z",
  "selection": {
    "warehouse_id": 62,
    "warehouse": "Sharjah Warehouse",
    "type": "unit",
    "space_needed_sqft": 60,
    "unit_ids": [165, 166],
    "units": [ { "id": 165, "code": "A-01", "floor": "62", "size_sqft": 25, "monthly_price": 500 } ],
    "start_date": "2026-12-14",
    "billing_months": 6,
    "extras": ["83", "84"]
  },
  "quote": { "...": "..." },
  "documents": [ { "type": "emirates_id", "uploaded": true, "already_on_file": false, "...": "..." } ],
  "required_documents": ["emirates_id"],
  "signed": true,
  "signed_at": "2026-12-11T10:21:09Z",
  "contract_id": 66,
  "contract_hashid": "B3AgRMrOD4",
  "invoice_id": 132,
  "paid": false,
  "paid_at": null,
  "cancelled_at": null,
  "created_at": "2026-12-11T10:21:08Z"
}
```

An expired booking still returns 200 with `"status": "expired"`. Any change to it returns 410 `HOLD_EXPIRED`.

### `GET /booking?status=active`

Returns the customer's bookings, newest first, up to 100. `status` is optional.

```json
{
  "data": [
    {
      "booking_id": 40,
      "reference": "SK-2026-00040",
      "status": "active",
      "type": "unit",
      "warehouse": "Sharjah Warehouse",
      "start_date": "2026-12-14",
      "billing_months": 6,
      "total": 8688.75,
      "currency": "AED",
      "hold_expires_at": null,
      "contract_id": 66,
      "invoice_id": 132,
      "created_at": "2026-12-11T10:21:08Z"
    }
  ]
}
```

### `DELETE /booking/{id}`

This is "Exit booking". It releases the units. If the booking was signed, it also removes the unpaid contract and invoice.

```json
{ "booking_id": 42, "reference": "SK-2026-00042", "status": "cancelled", "cancelled": true }
```

- A paid booking returns 409 `BOOKING_ACTIVE`.
- Cancelling an expired or cancelled booking is harmless: it returns 200 with the current status.

---

## 10. Answers to the backend questions

| Question | Answer |
|---|---|
| 1. Pricing rule? 3-month option? | Yes, the rule in [section 5](#5-price-and-hold): each unit's monthly price, the term-length discount, flat add-ons and 5% VAT. Billing options are the active term lengths in the admin panel; a 3-month option exists only if the admin adds one. |
| 2. Payment methods? | Card, through the N-Genius hosted page. Wallets can be added later by switching them on in N-Genius and in the server setting; the app reads `config.payment_methods`. |
| 3. Charged once or per period? | Once, for the whole period chosen (one invoice). |
| 4. Deposit or admin fee? | No. |
| 5. Hold time? | 30 minutes from creation, restarted on signing and on starting a payment. A started payment keeps the hold for at least 60 minutes. |
| 6. Mandatory documents? Reuse? | Emirates ID is required; passport and trade licence are optional. A document from an earlier booking is reused (`already_on_file`). |
| 7. Several units? Several drafts? | Yes. A booking can have many units, and a customer can have more than one open booking, each with its own units. |
| 8. Lockers vs units? | Same inventory. A locker is a storage unit whose storage type name contains "Locker". Size = width × length; `dimensions` = width × length × height; price = the unit's monthly price. |
| 9. Contract and invoice: when? | At signing. The booking becomes `active` only after payment. Unpaid ones are removed when the hold expires or the booking is cancelled. |
| 10. Test data | Ask the StorageKeys team for a staging customer and sample units. |
| Profile fields needed | Name and email, which every account has. Phone is shown if it is set; it is not required to book. |

---

## 11. Endpoint summary and testing

| # | Method | Path (after `/customer-api`) | Purpose |
|---|---|---|---|
| 1 | GET | `/booking/config` | Prices, VAT, extras, billing frequencies, documents, payment methods, terms |
| 2 | GET | `/booking/warehouses` | Warehouses with location and availability |
| 3 | GET | `/booking/warehouses/{id}/floors` | Floors, rate and availability |
| 4 | GET | `/booking/warehouses/{id}/units` | Units or lockers with availability |
| 5 | POST | `/booking/quote` | Server-side price |
| 6 | POST | `/booking` | Create the booking and hold the units |
| 7 | POST | `/booking/{id}/documents` | Upload a document |
| 8 | DELETE | `/booking/{id}/documents/{type}` | Remove a document |
| 9 | GET | `/booking/{id}/agreement` | Agreement text and summary |
| 10 | POST | `/booking/{id}/sign` | Signature and acceptance; creates the contract and invoice |
| 11 | POST | `/booking/{id}/pay` | Start the N-Genius payment |
| 12 | POST | `/booking/{id}/verify-payment` | Confirm the payment and activate the booking |
| 13 | GET | `/booking/{id}` | Status, for refresh and resume |
| 14 | DELETE | `/booking/{id}` | Cancel an unpaid booking |
| 15 | GET | `/booking` | The customer's bookings |

- **Postman:** use the folder **"11. In-app booking (signed in)"** in `StorageKeys-Customer-App-API.postman_collection.json`. "Create booking" saves `booking_id` and "Pay" saves `order_reference` for the next requests.
- **Test data:** a booking holds real units. Cancel test bookings with `DELETE /booking/{id}`. Do not sign or pay test bookings on the live site, because signing creates a real contract and invoice. Test payments only against the N-Genius sandbox.
- **After payment:** when `verify-payment` returns `paid: true`, refresh Home (`POST /customer`), Contracts (`POST /contract-list`), Invoices (`POST /invoice-list`) and Payments (`POST /payment-list`). The booking appears in all of them.
