# Provider / Employee Mobile App Authentication

How a mobile app authenticates an **employee (provider)** with email + password and
makes authenticated, per-provider–scoped requests against the Amelia backend.

> **No code change is required.** This flow already exists and is enabled by default.
> It deliberately does **not** use the external `/api/v1/*` API-key surface — that key
> represents the site admin and is unscoped (it would grant cross-provider/admin access).
> The provider Cabinet flow below is scoped to the authenticated provider by construction.

## Why not the API-key API?

The `/api/v1/*` routes (`src/Infrastructure/API/ApiRoutes/**`) are guarded by
`Api::callMainFunction` (`src/Infrastructure/API/Api.php`), which checks the static
`Amelia` API key. A valid key only causes the per-request CSRF nonce to be skipped
(`Controller.php` — `$validApiCall`); it does **not** scope the caller to a user. A
provider authenticated this way would see every provider's data. Wrong model for a
mobile app, and it would mean shipping a shared admin secret inside the app.

The **Cabinet** flow below issues a per-provider JWT instead.

## 1. Log in
```http
POST {site}/wp-admin/admin-ajax.php?action=wpamelia_api&call=/mobile/v1/authenticate
Content-Type: application/json

{
  "email": "employee@example.com",
  "password": "••••••••"
}
```

The server forces `cabinetType: provider`. Do not send `source`, `recaptcha`, or
the Amelia admin API key. CSRF nonce is not required (`LoginMobileCommand`
extends `LoginCabinetCommand`, which is nonce-exempt).

This URL is **not** a secret. Anyone can POST to it. It exists so the native app
does not have to complete a Google reCAPTCHA widget. Email + password still
authenticate the employee. The web Employee Panel continues to use
`/users/authenticate` and still requires reCAPTCHA when that setting is on.

### Success response

```json
{
  "message": "Successfully",
  "data": {
    "user":  { "...": "full provider object", "type": "provider" },
    "is_wp_user": false,
    "token": "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9..."
  }
}
```

- `data.token` is a JWT signed with the **provider cabinet's `headerJwtSecret`**
  (`UserApplicationService::getAuthenticatedUserResponse`). Store it securely on device
  (Keychain / Keystore).
- Token lifetime = `providerCabinet.tokenValidTime` (Amelia → Settings → Roles). Re-run
  the login call to obtain a fresh token; there is no separate refresh endpoint for the
  header flow.

### Failure

`data.invalid_credentials: true` → wrong email/password, or the account is not allowed
into the provider cabinet (see §3).

## 2. Make authenticated requests

Send the token as a Bearer header on every subsequent `/mobile/v1/*` call
(`MobileV1.php`). The mobile context (`mobile-provider`) is forced by `MobileV1Controller` —
do **not** send `?source=` (the web Employee Panel still sends `cabinet-provider`; the mobile
controllers unset client `source` and call `forceMobileContext()`). List endpoints
also strip client `providerId` / `providers` so the token owner cannot be overridden.

```http
GET {site}/wp-admin/admin-ajax.php?action=wpamelia_api&call=/mobile/v1/appointments
Authorization: Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9...
```

- The header is read in `Command::setToken` and gated by the `enabledHttpAuthorization`
  role setting, which **defaults to `true`** (`ActivationSettingsHook.php`). Confirm it
  is on at Amelia → Settings → Roles if requests come back unauthorized.
- The backend resolves the token (`UserApplicationService::getAuthenticatedUser`,
  validated against the same `headerJwtSecret`) and scopes the request to that provider
  via `authorization($token, 'provider')`. The employee only sees their own
  appointments / schedule.
- **Auth failures are NOT HTTP 401.** An expired/invalid token yields `RESULT_ERROR` with
  `data.reauthorize = true`, which `Controller::__invoke` maps to HTTP **409/500**. A
  missing Bearer on `/mobile/v1/*` (except `/mobile/v1/authenticate`) is the same 409
  `{reauthorize: true}` body from `MobileV1Controller`. Key re-login off that flag, not
  the status code.

## 2a. Mobile data endpoints (use these, not `/api/v1/*`)

The `/api/v1/*` routes require the admin API key and won't accept the JWT. Use the
`/mobile/v1/*` routes. All take `Authorization: Bearer <token>`; mobile-provider
context is forced by the route.

| Operation                | Method & path                                | Body         | Scoping |
| ------------------------ | -------------------------------------------- | ------------ | ------- |
| List appointments        | `GET /mobile/v1/appointments`                | —            | server forces the token provider; client `providerId` / `providers` are stripped; each appointment has `appointmentTags` (`[{ id, name, color, entityType }]`; empty when the `appointmentTags` feature is off) |
| Appointment detail       | `GET /mobile/v1/appointments/{id}`           | —            | provider-checked |
| Update appt. status       | `POST /mobile/v1/appointments/status/{id}`   | `{ status }` | provider-checked; returns new status in `data.status` |
| Edit appointment         | `POST /mobile/v1/appointments/{id}`          | the appointment as the web panel sends it: `{ bookings, removedBookings, bookingStart, timeZone?, serviceId, providerId, locationId, notifyParticipants, … }` | same handler as the web update; provider-checked (own appointments, `allowWriteAppointments`); a booking without `status` gets the service default |
| List events              | `GET /mobile/v1/events`                      | —            | provider-scoped |
| Event detail             | `GET /mobile/v1/events/{id}`                 | —            | provider-scoped |
| Filter entities          | `GET /mobile/v1/entities`                    | —            | mobile-provider; `types` e.g. `categories,employees,locations,packages` |
| Filter customers         | `GET /mobile/v1/customers`                   | —            | provider-scoped; `page`, `limit`, `search`, `skipCount` |
| Customer note            | `POST /mobile/v1/customers/{id}/note`        | `{ note }`   | same command as the web route; admin/manager, or employee with `allowWriteCustomers` (and, without `allowReadAllCustomers`, only their own customers); `""` clears it; the app shows it when `/mobile/v1/settings` has `permissions.editCustomerNote` |

### Pagination (for infinite scroll / load-on-scroll)

Both list endpoints paginate server-side, but with **different** param names, page-size
sources, and total fields:

| | `GET /mobile/v1/appointments` | `GET /mobile/v1/events` |
| --- | --- | --- |
| Page param | `page` (1-based) | `page` (1-based) |
| Page size | server-fixed (`general.itemsPerPage`); **client sends no limit** | `limit` — **client sends it** |
| Items in response | `data.appointments` — object **grouped by date** (`{ "YYYY-MM-DD": { date, appointments[] } }`) | `data.events` — **flat array** |
| Total for stop-detection | `data.total` (≡ `data.filteredCount`) | `data.count` |
| Unfiltered total | `data.totalCount` | `data.countTotal` |
| Free-text search | `search` (matches customer name/email/phone + service name) | `search` (matches event name) |

Notes:
- **You must send `page`** to engage the `LIMIT`. With no `page`, the query returns
  *everything* (no limit) and `total` stays `0` — so always paginate.
- `data.total` is a real non-null count on every success path when `page` is sent
  (`GetAppointmentsCommandHandler` line 409 gate + line 467 assignment). The only response
  without it is the auth-error path (`data.reauthorize`), which a scroll loop must treat as
  re-auth, not "load more". Safe stop signal: **accumulated items ≥ `total`**.
- ⚠️ `total` is marked `// TODO: Redesign - remove total` in `GetAppointmentsCommandHandler`.
  `data.filteredCount` carries the **identical value** (line 471) and has no removal TODO,
  so the mobile client reads `data.total ?? data.filteredCount` (see `lib/api.ts`). If that
  refactor lands, the app keeps working off `filteredCount`. There is no PHPUnit test pinning
  this shape (it's built deep in the handler); the mobile **live contract test** is where the
  field's presence + numeric-ness should be asserted.
- `getLimit()` computes offset as `(page - 1) * itemsPerPage` (`AbstractRepository::getLimit`).
- The web Employee Cabinet uses classic numbered pagination, not scroll; the mobile app
  reconstructs the same totals into an infinite-scroll accumulator.

**Not available over the provider JWT** (the handlers authorize via the WordPress session /
capabilities, with no token path): **delete appointment, update event status, delete event**.
Exposing them safely would require adding token-based provider-ownership checks to those
handlers (an IDOR risk if done naively) — out of scope for this auth model. Manage those
from the web dashboard, or treat as a separate, deliberate plugin change.

## 2b. Version negotiation (`/mobile/info`)

Different sites run different plugin builds, so the app negotiates compatibility
**before** it relies on the `/mobile/v1/*` contract. The plugin exposes one tiny,
**unversioned, unauthenticated** handshake:

```http
GET {site}/wp-admin/admin-ajax.php?action=wpamelia_api&call=/mobile/info
→ 200 { "message": "success",
        "data": { "pluginVersion": "9.10", "mobileApi": { "min": 1, "max": 3 },
                  "licenseOk": true, "features": { "pushNotifications": true } } }
```

- `mobileApi.{min,max}` = inclusive range of mobile-API **contract** versions this
  build serves (an integer, independent of the plugin semver). Source of truth:
  `GetMobileInfoController::MOBILE_API_MIN / MOBILE_API_MAX`.
- `pluginVersion` = `AMELIA_VERSION`, informational only.
- It is intentionally outside `/mobile/v1/` and requires no token — it is the thing
  used to *detect* breaking changes, so it must never change shape or require auth.
  `GetMobileInfoController` extends the base `Controller` (not `MobileV1Controller`)
  and returns its payload directly, bypassing the command pipeline.

The app declares the single contract version it was built for and compares:

| Condition | Verdict | User action |
| --------- | ------- | ----------- |
| `appVersion > mobileApi.max` | plugin too old | **update the plugin** |
| `appVersion < mobileApi.min` | contract dropped (breaking change) | **update the app** |
| in range | compatible | — |
| route 404s (`{"message":"Not found."}`, no `data`) | predates `/mobile/info` | **update the plugin** |
| WP returns literal `0` / non-JSON | Amelia absent/inactive or wrong URL | connection error (not an update) |
| network failure | unknown | **fail open** — never blocks |

These response shapes are verified live (handshake `200` JSON unauthenticated;
unknown route `404 {"message":"Not found."}` with no `data` via `AmeliaErrorHandler`;
no-Bearer `/mobile/v1/*` → `409 {reauthorize:true}`).

> **Release invariant:** `/mobile/info` MUST ship in the same release as the
> `/mobile/v1/*` routes — otherwise the release that introduces mobile support
> fails its own compatibility check.

> **Bump protocol:** raise `MOBILE_API_MAX` for a new additive contract version;
> raise `MOBILE_API_MIN` only when deliberately dropping support for an old app
> contract (this forces those app builds to update).

Contract versions: v2 adds `POST /mobile/v1/authenticate`; v3 adds booking and event
booking status updates, appointment creation and editing (options, slots, customers,
appointments) and the calendar routes. The app keeps declaring the oldest contract it needs (2) for
the table above and enables a newer contract's features when `mobileApi.max` reaches
it, so a newer app still works against an older plugin.

## 2c. Push notifications (`/mobile/v1/*`)

Bearer JWT only — no `source` param is required (mobile context is forced
server-side by `MobileV1Controller`).

| Operation | Method & path | Body | Notes |
| --- | --- | --- | --- |
| Register device | `POST /mobile/v1/devices` | `{ "token", "platform", "appVersion"? }` | Upserts Expo token for the authenticated provider |
| Unregister device | `DELETE /mobile/v1/devices` | `{ "token" }` | Idempotent; only deletes tokens owned by the caller |
| Get preferences | `GET /mobile/v1/notification-preferences` | — | `data.preferences` object; defaults when unset |
| Update preferences | `PUT /mobile/v1/notification-preferences` | flat keys or `{ "preferences": { ... } }` | Per-user; shared across all devices |

Preference keys (appointment pushes only): `new_bookings`, `status_changes`, `changes`, `reminders`.

Appointment push `data` payload (Expo):

| Field | Type | Example | Purpose |
| --- | --- | --- | --- |
| `type` | string | `"appointment"` | Entity kind |
| `appointmentId` | int | `42` | Target appointment |
| `start` | string | `"2026-07-10 09:00:00"` | Raw `bookingStart` (site timezone) |
| `url` | string | `"/appointments/42"` | expo-router deep link path |

The mobile app navigates to `data.url` on notification tap (falls back to
`/appointments/{appointmentId}` when `url` is absent).

Detect support via `/mobile/info` → `data.features.pushNotifications === true` (same
Pro+ `mobileApp` licence gate as `data.licenseOk`) and `data.mobileApi.max >= 2`.

## 3. Employee-only enforcement

The login rejects anyone whose Amelia type is not `provider` (admins are also allowed
through, as on web):

```php
// UserApplicationService::getAuthenticatedUserResponse
if ($user->getType() !== $cabinetType && $user->getType() !== AbstractUser::USER_ROLE_ADMIN) {
    // -> invalid_credentials
}
```

So with `cabinetType: "provider"`, a customer can never authenticate. Managers
(WP-account based) are handled through the WordPress-session path, not the email/password
path — a pure email/password mobile login returns either a `provider` or an `admin`.

## 4. Determining the role

Read **`data.user.type`** from the login response. It is one of four string values
(`AbstractUser` constants):

| `data.user.type` | Meaning            | WordPress role        |
| ---------------- | ------------------ | --------------------- |
| `admin`          | Site administrator | `administrator`       |
| `manager`        | Amelia manager     | `wpamelia-manager`    |
| `provider`       | Employee           | `wpamelia-provider`   |
| `customer`       | Customer           | `wpamelia-customer`   |

The mapping from WordPress role → Amelia role is in
`UserRoles::getUserAmeliaRole` (`src/Infrastructure/WP/UserRoles/UserRoles.php`),
resolved in priority order: `administrator` → `manager` → `provider` → `customer`
(a `super_admin` also resolves to `admin`).

For the mobile employee app you will normally only ever see `provider` (regular
employee) or `admin` (an admin using the employee panel). Branch the UI on
`data.user.type` if admins should see additional capabilities.

## Source references

| Concern                       | Location |
| ----------------------------- | -------- |
| Login route (staff app)       | `src/Infrastructure/Routes/Mobile/MobileV1.php` → `POST /mobile/v1/authenticate` |
| Nonce exemption               | `src/Application/Commands/Command.php` → `validateNonce` (`LoginCabinetCommand` / `LoginMobileCommand`) |
| Token issued (in body)        | `src/Application/Services/User/UserApplicationService.php` → `getAuthenticatedUserResponse` |
| Bearer header read            | `src/Application/Commands/Command.php` → `setToken` (`enabledHttpAuthorization`) |
| Token validated + scoped      | `src/Application/Services/User/UserApplicationService.php` → `getAuthenticatedUser` / `authorization` |
| Employee-only check           | `getAuthenticatedUserResponse` (`type !== cabinetType`) |
| Role constants / WP mapping   | `src/Domain/Entity/User/AbstractUser.php`, `src/Infrastructure/WP/UserRoles/UserRoles.php` |
| Mobile data routes            | `src/Infrastructure/Routes/Mobile/MobileV1.php` (`/mobile/v1/appointments`, `/mobile/v1/events`, …) |
| Mobile context (forced)       | `src/Application/Controller/Mobile/MobileV1Controller.php` → `forceMobileContext()` |
| `reauthorize` (not 401)       | `src/Application/Controller/Controller.php` → `__invoke` (maps RESULT_ERROR to 409/500) |
| Version handshake             | `src/Application/Controller/Mobile/GetMobileInfoController.php`, route in `src/Infrastructure/Routes/Mobile/MobileV1.php` |
| Mobile payment settings       | `GET /mobile/v1/settings` → `GetMobileSettingsMobileController` / `GetMobileSettingsCommandHandler` |
| Routing 404 shape             | `src/Infrastructure/Common/AmeliaErrorHandler.php` (`{message}` only, no `data`) |
| Reference client              | `amelia-mobile-app` repo → `lib/api.ts` + `context/AuthContext.tsx` (+ `__tests__/api.test.ts`) |

## Regression guard

- **Plugin:** `tests/phpunit/Application/Commands/LoginNonceExemptionTest.php` locks the
  nonce exemption that lets the mobile app log in without a nonce/API key. Runs in CI via
  the existing `PHPUnit` job in `.github/workflows/ci.yml`.
- **Plugin:** `tests/phpunit/Application/Controller/Mobile/LoginMobileControllerTest.php`
  pins provider-forced, unauthenticated staff-app login (no Bearer, no client cabinetType).
- **Plugin:** `tests/phpunit/Application/Controller/Mobile/GetMobileInfoControllerTest.php`
  pins the `/mobile/info` handshake payload (success + integer `mobileApi.min/max`) the app
  compares against.
- **Mobile app:** `__tests__/api.test.ts` (`npm test`) locks the security-critical client
  invariants: never sends the admin `Amelia` key, never sends a client `providerId`, and
  re-logs-in on the `reauthorize` body flag. `/mobile/v1/*` does not require a client
  `source` param (`MobileV1Controller` forces mobile-provider).
