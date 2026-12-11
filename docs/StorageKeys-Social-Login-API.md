# StorageKeys Customer App: Google and Apple Sign-In (backend answers)

**Audience:** mobile app developer, and whoever owns the Google Cloud and Apple Developer accounts
**Version:** 1.0, 11 December 2026
**Answers:** `SOCIAL_LOGIN_REQUIREMENTS.md`

The backend part is built and tested. Apple sign-in works as soon as Sign in with Apple is switched on for the App ID. Google sign-in works once the server has the **Web application client ID** (section 4).

---

## 1. Sign in: `POST /customer-api/customer/social-login`

No token needed. Limit: 10 requests per minute.

```json
{
  "provider": "google",
  "id_token": "<JWT from the Google or Apple SDK>",
  "first_name": "",
  "last_name": ""
}
```

- `provider` is `google` or `apple`.
- `first_name` and `last_name` may be empty strings. Forward Apple's name on the first sign-in, when the app has it.

The response is the same payload as `/customer/login` (`status`, `message`, `token`, `user`), plus two flags:

```json
{
  "user": {
    "id": 162,
    "customer_id": 162,
    "first_name": "Ahmed",
    "last_name": "Ali",
    "email": "ahmed@gmail.com",
    "contact_type": "primary",
    "customer": { "id": 162, "customer_type": "individual", "customer_name": "Ahmed Ali" }
  },
  "status": true,
  "message": "Account created successfully",
  "token": "118|…",
  "is_new_user": true,
  "is_new_account": true,
  "has_password": false
}
```

| Field | Meaning |
|---|---|
| `token` | Store it like a normal sign-in token. |
| `is_new_user` | `true` when this sign-in created the account. `is_new_account` is the same value, kept for older builds. |
| `has_password` | `false` when the account has no StorageKeys password. Offer "Set a password" (`POST /customer-api/set-password`), which is optional. |

### Errors

| HTTP | `error_code` | Meaning |
|---|---|---|
| 401 | `INVALID_SOCIAL_TOKEN` | The token is invalid, expired, made for another app, or badly signed. |
| 403 | `ACCOUNT_DISABLED` | The account was switched off by StorageKeys. |
| 422 | `SOCIAL_EMAIL_REQUIRED` | A new account needs a verified email, and the token has none. |
| 422 | – | Form error. Read the first item of `errors`. |
| 503 | `SOCIAL_LOGIN_NOT_CONFIGURED` | The server does not have this provider's client ID yet. Hide or disable the button. |

Every error has a `message` to show.

---

## 2. Answers to section 2 of the requirements

| # | Requirement | Status |
|---|---|---|
| 1 | Verify the token on the server | **Done.** The server checks the signature against the provider's public keys (JWKS, cached and refreshed when the keys rotate), plus `iss`, `aud` and `exp`. Google `aud` must be the Web client ID; Apple `aud` must be `com.storagekeys.customer.app`. Only the verified token is trusted; the request body's names are used only to fill in a new account. |
| 2 | Identify the account by the stable ID | **Done.** `provider` + `sub` are stored per contact. Later Apple sign-ins without an email, and private relay addresses (`…@privaterelay.appleid.com`), find the same account. |
| 3 | Linking rule | **Link.** If the token's email is **verified** and belongs to an existing account, that account is signed in and linked to Google/Apple. Its password keeps working. |
| 4 | New users | **Done.** The customer and primary contact are created, and the response has `is_new_user`. |
| 5 | Accounts without a password | **Done.** `has_password` is in the social-login response, in `/customer/login` (always `true`) and in `/customer-api/profile`. When it is `false`, show "Set a password" instead of "Change password". |
| 6 | Phone number | **Not needed.** Booking, contracts and payments work without a phone. The N-Genius payment page needs only name and email. The app does not need to ask for a phone after a social sign-in. Users can still add one in Edit profile. |
| 7 | Error format | **Done.** See the errors table in section 1. |
| 8 | Account deletion | **Done.** Accounts without a password delete with `confirm: true` instead of a password. Apple accounts can send an authorization code so the server revokes the Apple sign-in (section 3). |

---

## 3. Profile and account deletion

### `POST /customer-api/profile`

This endpoint now also returns these fields next to `data`:

```json
{ "data": { "...": "..." }, "status": true, "message": "Customer data",
  "has_password": false, "social_providers": ["apple"] }
```

### `POST /customer-api/delete-account`

| Field | Required | Notes |
|---|---|---|
| `reason` | yes | A `key` from `GET /delete-account-reasons` |
| `comments` | when `reason` = `other` | Up to 1000 characters |
| `password` | when `has_password` is true | The account's password |
| `confirm` | when `has_password` is false | `true` |
| `apple_authorization_code` | no | Apple accounts only (see below) |

```json
{ "status": true, "message": "Your account has been deleted successfully.", "apple_revoked": true }
```

- 422 with `errors.password` or `errors.confirm` when the required one is missing or wrong.
- The account, its tokens and its Google/Apple links are removed.

**Apple token revoke.** Apple requires that deleting an account created with Sign in with Apple also revokes the Apple authorisation. To do this:

1. Just before deleting, run Sign in with Apple again in the app.
2. Send the SDK's `authorizationCode` as `apple_authorization_code`.

The server exchanges the code with Apple and revokes the token. `apple_revoked` reports whether this worked. A failed revoke never stops the deletion.

This needs the Apple key settings on the server (section 4). Until they are set, the account is still deleted, and `apple_revoked` is `false`.

---

## 4. Setup outside the code

### Server `.env` (backend team)

| Setting | Value |
|---|---|
| `GOOGLE_SIGNIN_CLIENT_IDS` | The Google **Web application** client ID. Several IDs can be listed, separated by commas. Until it is set, Google returns 503. |
| `APPLE_SIGNIN_CLIENT_IDS` | Optional. Defaults to `com.storagekeys.customer.app`. |
| `APPLE_SIGNIN_TEAM_ID` | Apple Developer Team ID, for revoking on deletion. |
| `APPLE_SIGNIN_KEY_ID` | ID of a key with "Sign in with Apple" enabled (Apple Developer → Keys). |
| `APPLE_SIGNIN_PRIVATE_KEY_PATH` | Path to that key's `.p8` file on the server. Alternatively, put its contents in `APPLE_SIGNIN_PRIVATE_KEY`. |

After changing `.env`, run `php artisan config:clear`.

### Google Cloud Console and Apple Developer (account owner)

The setup in sections 3 and 4 of the requirements is correct as written:

- **Google:** OAuth consent screen, plus a Web client ID, an Android client ID (with the debug, release and Play signing SHA-1s) and an iOS client ID.
- **Apple:** turn on Sign in with Apple for `com.storagekeys.customer.app` and regenerate the profiles.

Send the **Web client ID** to the backend team for `GOOGLE_SIGNIN_CLIENT_IDS`.

---

## 5. Answers to section 5 of the requirements

1. **Same payload as login?** Yes: `status`, `message`, `token`, `user`, plus `is_new_user`, `is_new_account` and `has_password`.
2. **Link or reject?** Link, when the provider says the email is verified.
3. **`is_new_user` and `has_password`?** Yes, both are in the response. `has_password` is also in `/profile`.
4. **Phone required before booking or paying?** No.
5. **Who creates the credentials, and the Web client ID?** The owner of the Google Cloud and Apple Developer accounts creates them. Send the Web client ID (and, for the Apple revoke, the Team ID, Key ID and `.p8` key) to the StorageKeys backend team for the server `.env`.
