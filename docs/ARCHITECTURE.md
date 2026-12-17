# Architecture

## 1. Problem statement

NICU infection surveillance depends on several disconnected records:

- neonatal admissions and clinical observations;
- laboratory and microbiology results;
- nursing care and device records;
- incident reports and shift handovers;
- investigations and corrective actions.

When these records live apart, the infection prevention and control (IPC) team cannot easily see unusual patterns,
review them consistently, or prove that actions were taken. Paper or spreadsheet surveillance is slow and hard to
audit, and denominators such as patient-days are often missing.

## 2. Proposed solution

NeoShield centralises those records in one platform and applies a configurable rule engine. The engine produces:

1. **surveillance signals** (a rule matched);
2. **alerts** (signals routed to a reviewer);
3. **human review** (verify, dismiss with reason, or open an investigation);
4. **investigations and corrective actions** with owners, due dates and progress;
5. **reports** with period, source, denominators, completeness and methodology.

A separate Python service adds anomaly detection on aggregated weekly indicators, explains each flagged week, and
summarises investigations. Its output is always a signal for human review.

## 3. System architecture

```
Angular 20 SPA (port 4200)
        |
        | REST/JSON + Bearer token
        v
PHP 8 API (port 8080)  ──────────────  SQLite database file (PDO)
        |                                  database/neoshield.sqlite3
        |
        | internal HTTP + X-Internal-Token
        v
Python FastAPI AI service (port 8001)
   Isolation Forest, trend analysis, summaries
   artefact: ai/models/isolation_forest.pkl + model_metadata.json
```

Why this split:

- The PHP API is the only component that writes clinical data. The AI service is stateless and never touches the
  database, so it can be restarted, retrained or taken offline without breaking the workflow.
- The Angular app talks only to the PHP API. No browser request reaches the Python service.
- If the AI service is down or times out (5 s), the API falls back to a rolling mean/standard deviation screen and
  records the fallback in the prediction payload.

## 4. Backend structure

```
backend/
  public/index.php          Front controller, CORS, security headers, route table
  src/Core/
    Config.php              Environment configuration
    Database.php            PDO singleton, query helpers, transactions
    Http.php                JSON input/output, bearer parsing
    Router.php              Path pattern router with {params}
    Auth.php                Hashing, tokens, lockout, RBAC lookup
    Scope.php               Facility/unit scoping for every query
    AuditLogger.php         Audit trail writes
  src/Controllers/          One controller per module
  src/Services/
    SurveillanceEngine.php  Rule evaluation and idempotent signal creation
    AnalyticsService.php    SQL aggregation, rates with denominators
    DeviceDays.php          Device-day denominators
    AiClient.php            Internal HTTP client with graceful failure
    ReportService.php       Report builders
    ReportFormatter.php     CSV and minimal PDF writer
```

Design notes:

- **Service-based MVC without a framework.** Routes are declared in one place with an explicit permission per
  endpoint. This keeps the security model readable in a single file.
- **Prepared statements everywhere.** No string interpolation of user input into SQL.
- **Idempotent signals.** `surveillance_events` has a unique key on `(rule_code, admission_id, window_key)`. Running the
  engine twice does not duplicate old signals.
- **Explicit denominators.** Patient-days and device-days are computed from admission and device timestamps. A rate is
  returned as `null` when the denominator is missing or zero, and the UI shows `n/a`.

## 5. Frontend structure

```
frontend/src/app/
  core/       API client, auth service, interceptor, guards, models, formatting helpers
  shared/     KPI card, line/bar/donut SVG charts, toast component
  pages/      Login, shell, dashboard, patients, laboratory, documentation,
              surveillance, alerts, investigations, AI analytics, reports, admin, account
```

- Standalone Angular components with lazy loading per route.
- Permission-guarded routes and a sidebar filtered by the user's permissions.
- Charts are hand-built SVG components: no chart library, responsive through `viewBox`.
- Tokens live in `localStorage`; a 401 from the API signs the user out. This is a demo trade-off; see ROADMAP.

## 6. Security model

| Control | Implementation |
| --- | --- |
| Password storage | `password_hash()` (bcrypt), never reversible |
| Sessions | 64-character random bearer token, stored as SHA-256 hash, 12 h expiry, revocable |
| Brute force | 5 failed attempts lock the account for 15 minutes |
| RBAC | Role → permission table; every route declares its permission |
| Data scope | Facility scope applied in SQL; researchers never receive patient identifiers |
| Audit | Login history plus `audit_logs` for creates, updates, reviews and reports |
| Input checks | Type, range and existence validation; prepared statements |
| Headers | `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Cache-Control: no-store` |
| CORS | Configurable origin; loopback development only |
| Errors | Detailed errors go to the server log; clients receive a generic message |
| File upload | CSV is parsed as text; no files are written to disk |

CSRF is not applicable because the API is token-based and does not use cookies. XSS is mitigated by Angular's
template escaping: patient notes are rendered as text, never as HTML.

## 7. Major technical decisions

| Decision | Reason |
| --- | --- |
| SQLite for the demo database | No MySQL server was installed; SQLite keeps the demo reproducible. PDO keeps the port simple. |
| Rule definitions in the database | IPC officers can change thresholds and disable rules without a deployment. |
| Signals, alerts, investigations separate | The clinical distinction is visible in the schema and in the UI wording. |
| Python service without database access | Keeps the ML code independent and testable; the PHP API remains the source of truth. |
| NumPy Isolation Forest | The machine policy blocked a scikit-learn extension. The algorithm is the published one, not an approximation. |
| Template summariser, not a generative model | Summary text must be traceable to stored rows. A generative model could invent findings. |
| SVG charts | No dependency, small bundle, full control of accessibility labels and colours. |

## 8. Alignment with clinical responsibility

- The UI never says "infected" for a laboratory finding. Wording is "positive culture", "signal", "needs review".
- Verification requires an authorised role, and dismissal requires a written reason.
- An investigation cannot close while corrective actions are open.
- Every AI alert shows contributors, limitations and what to examine.
- The AI page states that the model was trained on synthetic data with no clinical validation.
