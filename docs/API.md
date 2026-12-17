# API reference

Base URL: `http://127.0.0.1:8080/api`

- Requests and responses are JSON (reports also return CSV or PDF).
- Authenticate with `Authorization: Bearer <token>` from `POST /auth/login`.
- Every endpoint except login, password reset and health requires a valid token and the permission listed below.
- Errors: `{ "error": "message" }` with HTTP 400, 401, 403, 404, 409, 422 or 500.

## Authentication

| Method | Path | Permission | Notes |
| --- | --- | --- | --- |
| POST | `/auth/login` | — | `{email, password}` → `{token, user, permissions}` |
| POST | `/auth/logout` | any | Revokes the current token |
| GET | `/auth/me` | any | Current profile and permissions |
| GET | `/auth/login-history` | any | Last 25 sign-in attempts |
| POST | `/auth/change-password` | any | `{current_password, new_password}` |
| POST | `/auth/forgot-password` | — | Creates a one-time token; the demo returns `demo_reset_token` because no mail server exists |
| POST | `/auth/reset-password` | — | `{token, new_password}` |
| GET | `/health` | — | Service and AI health |

## Dashboard

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/dashboard/overview?from&to&nicu_id` | `dashboard.read` |
| GET | `/dashboard/activity?from&to&nicu_id` | `dashboard.read` |

## Patients

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/patients?search&status&nicu_id&page&per_page` | `patients.read` |
| GET | `/patients/{id}` | `patients.read` |
| GET | `/patients/{id}/timeline` | `patients.read` |
| POST | `/patients` | `patients.write` |
| PUT | `/patients/{id}` | `patients.write` |

`POST /patients` body: `{nicu_id, sex, gestational_age_weeks, birth_weight_g, admitted_at?, birth_date?, reason?}`.

## Laboratory

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/labs?search&status&page&per_page` | `labs.read` |
| GET | `/labs/{id}` | `labs.read` |
| POST | `/labs` | `labs.write` |
| POST | `/labs/import` | `labs.write` (body `{csv}`) |
| POST | `/labs/{id}/status` | `labs.verify` |

CSV header: `admission_code,specimen_type,test_type,collected_at,analyte,value,unit,organism,positive`.

## Clinical documentation

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/observations?admission_id` | `observations.read` |
| POST | `/observations` | `observations.write` |
| GET | `/nursing` | `observations.read` |
| POST | `/nursing` | `observations.write` |
| GET | `/incidents` | `observations.read` |
| POST | `/incidents` | `observations.write` |
| GET | `/handovers` | `observations.read` |
| POST | `/handovers` | `observations.write` |

## Surveillance

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/surveillance/overview?from&to` | `surveillance.read` |
| GET | `/surveillance/events?status&page&per_page` | `surveillance.read` |
| GET | `/surveillance/rules` | `surveillance.read` |
| PUT | `/surveillance/rules/{id}` | `surveillance.configure` |
| POST | `/surveillance/run` | `surveillance.run` |
| POST | `/surveillance/events/{id}/review` | `alerts.review` |

`POST /surveillance/run` returns `{rules_evaluated, signals_created, duplicates_skipped, alerts}`.

## Alerts

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/alerts?status&category&priority&search&from&to&page&per_page` | `alerts.read` |
| GET | `/alerts/{id}` | `alerts.read` |
| GET | `/alerts/categories` | `alerts.read` |
| POST | `/alerts/{id}/assign` | `alerts.review` |
| POST | `/alerts/{id}/review` | `alerts.review` |
| POST | `/alerts/{id}/notes` | `alerts.read` |

`POST /alerts/{id}/review` body: `{decision: "verify" | "dismiss" | "open_investigation", note, title?, lead_id?}`.
A dismissal without a note is rejected with 422.

## Investigations

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/investigations?status` | `investigations.read` |
| GET | `/investigations/{id}` | `investigations.read` |
| POST | `/investigations` | `investigations.write` |
| PUT | `/investigations/{id}` | `investigations.write` |
| POST | `/investigations/{id}/assign` | `investigations.write` |
| POST | `/investigations/{id}/actions` | `investigations.write` |
| PUT | `/investigations/{id}/actions/{actionId}` | `investigations.write` |

Closing an investigation requires findings and closure notes, and no open corrective actions (409 otherwise).

## AI

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/ai/analytics` | `ai.read` |
| GET | `/ai/model-status` | `ai.read` |
| POST | `/ai/run` | `ai.run` |
| POST | `/ai/investigations/{id}/summarize` | `ai.read` |

`POST /ai/run` body `{metric}` where metric is `positive_culture_rate_per_1000`, `alerts` or
`surveillance_events`. The API builds the weekly series from the database, calls the AI service, stores predictions and
creates at most one alert per flagged week in the last 28 days.

## Reports

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/reports/catalog` | `reports.read` |
| GET | `/reports/history` | `reports.read` |
| GET | `/reports/{type}/summary` | `reports.read` |
| GET | `/reports/{type}?from&to&nicu_id&format=json\|csv\|pdf` | `reports.generate` |

Types: `daily_surveillance`, `weekly_surveillance`, `monthly_nicu`, `infection_trends`, `laboratory_summary`,
`investigation_report`, `alert_performance`, `corrective_action_report`, `data_quality`.

Each report contains `period`, `data_source`, `completeness`, `methodology`, `sections` and `limitations`.

## Administration

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/admin/users` | `users.manage` |
| POST | `/admin/users` | `users.manage` |
| PUT | `/admin/users/{id}` | `users.manage` |
| GET | `/admin/facilities` | `facilities.manage` |
| POST | `/admin/facilities` | `facilities.manage` |
| POST | `/admin/units` | `facilities.manage` |
| GET | `/admin/settings` | `settings.manage` |
| PUT | `/admin/settings` | `settings.manage` |
| GET | `/admin/platform` | `settings.manage` |
| GET | `/admin/audit-logs` | `audit.read` |

## Notifications and lookups

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/notifications` | any signed-in user |
| POST | `/notifications/{id}/read` | any |
| POST | `/notifications/read-all` | any |
| GET | `/meta/units` | any |
| GET | `/meta/admissions?search` | any (active admissions) |

## Wall display (Arduino + LCD)

`GET /api/device/summary` returns aggregate counts for a wall display. It needs a read-only device key, not a user login.

Header: `X-Device-Key: <key>`. Create a key with `php database/device_token.php create "Ward LCD" 1`. The key is shown one time.

```json
{
  "p1_alerts": 14,
  "alerts_awaiting": 62,
  "overdue_actions": 1,
  "as_of": "2026-12-11T12:40:00+00:00",
  "scope": "facility_1"
}
```

- `p1_alerts`: priority 1 alerts with status `new`, `assigned` or `under_review`.
- `overdue_actions`: corrective actions with status `pending`, `in_progress` or `overdue` and a due date before today.
- `scope`: the facility of the key, or `all_facilities`.

The response has no patient identifiers and no alert text. Revoke a key with `php database/device_token.php revoke <id>`. The sketch is in `devices/arduino-lcd/`.

## Role → permission map

| Permission | admin | hospital_admin | ipc | doctor | nurse | lab | researcher |
| --- | --- | --- | --- | --- | --- | --- | --- |
| dashboard.read | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| patients.read | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | |
| patients.write | ✓ | | | ✓ | | | |
| labs.read | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | |
| labs.write / labs.verify | ✓ | | | | | ✓ | |
| observations.read | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | |
| observations.write | ✓ | | | ✓ | ✓ | | |
| surveillance.read | ✓ | ✓ | ✓ | ✓ | ✓ | | |
| surveillance.run / configure | ✓ | | ✓ | | | | |
| alerts.read | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | |
| alerts.review | ✓ | ✓ | ✓ | | | | |
| investigations.read | ✓ | ✓ | ✓ | ✓ | | | |
| investigations.write | ✓ | ✓ | ✓ | ✓ | | | |
| reports.read | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| reports.generate | ✓ | ✓ | ✓ | | | | ✓ |
| ai.read | ✓ | ✓ | ✓ | ✓ | | | ✓ |
| ai.run | ✓ | | ✓ | | | | |
| users.manage | ✓ | | | | | | |
| facilities.manage | ✓ | ✓ | | | | | |
| settings.manage | ✓ | | | | | | |
| audit.read | ✓ | | | | | | |
