# Testing documentation

## What was run, and when

All results below were produced on 10 December 2026 on the demonstration machine.

| Check | Command | Result |
| --- | --- | --- |
| Database build and seed | `php database/seed.php` | Passed. 3 facilities, 5 units, 12 users, 120 admissions, 352 laboratory tests, 193 events, 193 alerts, 12 investigations, 26 actions, 73 signals from the first rule run |
| API integration suite | `php tests/api_test.php` | **44 passed, 0 failed** |
| Angular production build | `cd frontend && npm run build` | Passed (initial bundle 299.71 kB raw, 84.37 kB estimated transfer) |
| AI training and evaluation | `cd ai && ./.venv/Scripts/python.exe train.py` | Passed. Precision 0.562, recall 0.818, F1 0.667 on 78 held-out weeks (model `isolation-forest-202612101131`) |
| AI wider evaluation | `cd ai && ./.venv/Scripts/python.exe evaluate.py` | Passed. Rolling-origin mean F1 0.489 and mean AUC 0.741 over the 3 folds with labelled weeks; contamination sweep written to `ai/models/evaluation_report.json` |
| AI unit tests | `cd ai && ./.venv/Scripts/python.exe test_ai.py` | **21 passed, 0 failed** |
| AI live service smoke test | `cd ai && ./.venv/Scripts/python.exe smoke_service.py` | **9 passed, 0 failed** |
| AI retrain endpoint | `POST /admin/train` | Model retrained and reloaded in place; health then reported the new version |
| AI service health | `GET http://127.0.0.1:8001/health` | `status: ok`, `model_loaded: true`, version `isolation-forest-202612101131` |
| Manual browser check | Chromium via preview | Login page and dashboard rendered with live API data; no console errors |

## API test coverage (`tests/api_test.php`)

**Health and authentication (6 checks)** — health endpoint, anonymous request rejected, unknown account rejected, IPC
login, all demo roles can sign in.

**Role-based access control (5 checks)** — nurse cannot read users, nurse cannot create an admission, researcher cannot
read patient records, researcher activity feed has no patient identifiers, IPC cannot read user administration.

**Input validation (6 checks)** — gestational age, birth weight and sex ranges, laboratory record needs an existing
admission, CSV header validation, temperature range.

**Core workflow (13 checks)** — doctor creates an admission, laboratory record created and verified, engine runs,
second run creates no duplicate signals, alert queue loads, the positive culture produces an alert for that admission,
alert detail includes the evidence basis, dismissal without a reason is rejected, investigation opened, corrective
action created, investigation cannot close with an open action, action completed, investigation closes, alert resolved.

**Analytics, AI and reports (8 checks)** — dashboard KPIs, surveillance denominators, AI analytics endpoint, anomaly
run stores predictions, CSV export, PDF header, report history, report summary sources.

**Session handling (3 checks)** — profile returned, logout succeeds, revoked token rejected.

**Not covered by the automated suite:** the AI service being down during a test (verified manually by stopping the
service; the API returned the documented fallback, and the run succeeded), database connection failure, and Angular
component or end-to-end browser tests. There is no automated browser test because no browser test runner is installed.

## Manual browser checks

Signed in as IPC officer at <http://127.0.0.1:4200>:

- Login page shows both panels, demo account buttons fill the form.
- Dashboard shows 7 KPI cards, 4 chart cards and the activity feed with real API values.
- The "Run surveillance rules" action returns a signal count and refreshes the page.
- Sidebar only shows pages allowed for the role.
- No console errors; all API calls return 200.

The following pages were compiled and served, but were not clicked through page by page in this session: patients,
patient detail, laboratory, documentation, surveillance, alerts, alert detail, investigations, investigation detail,
AI analytics, reports, admin, account. Their API endpoints are covered by the test suite; their layout is unverified
visually beyond the build.

## AI evaluation detail

Dataset: 312 synthetic weeks (six years), 21 injected outbreak weeks, 5 weeks with a missing denominator.
Split: first 234 weeks train, last 78 weeks test. Model: Isolation Forest, 250 trees, sample 256, contamination 0.07.

| Metric | Value |
| --- | --- |
| Precision | 0.562 |
| Recall | 0.818 |
| F1 | 0.667 |
| Flagged / labelled weeks in test | 16 / 11 |
| Mean score flagged / clear | 0.664 / 0.245 |

Interpretation is limited to agreement with synthetic labels. No clinical validation was performed.

### Rolling-origin backtest and threshold sweep

`ai/evaluate.py` trains on six expanding windows and scores the next block each time. Three of the six test blocks
contain no labelled outbreak week, so only the other three can be scored:

| Fold | Test block | Labelled / flagged | F1 | AUC |
| --- | --- | --- | --- | --- |
| 3 | 2024-12-12 – 2025-06-05 | 1 / 1 | 0.0 | 0.32 |
| 5 | 2025-12-11 – 2026-06-04 | 3 / 3 | 0.667 | 0.971 |
| 6 | 2026-06-11 – 2026-12-03 | 8 / 12 | 0.8 | 0.931 |

Mean F1 0.489, mean AUC 0.741. Fold 3 holds a single labelled week, so one miss scores 0.0; the spread shows how
unstable a small synthetic sample is.

Contamination sweep on the 75/25 split: 0.05 gives precision 0.643 / recall 0.818 / F1 0.720; 0.07 (default) 0.562 /
0.818 / 0.667; 0.10 0.429 / 0.818 / 0.562; 0.14 0.407 / 1.0 / 0.579. The default stays at 0.07.

### Defects found by the new AI tests

| Defect | Effect | Fix |
| --- | --- | --- |
| `pipeline.detect()` with an empty series | Raised `KeyError: 'week_start'` instead of returning an empty list | Early return added, covered by a test |
| Missing rate fill in `_series_to_frame()` | Mask and values had different lengths, so a week with a blank rate raised `ValueError` | The same mask now selects both sides; the rate is still never invented when the denominator is missing |
| `/model/status` text | Said the model used scikit-learn | Now names the NumPy implementation in `ai/iforest.py` |
| Dataset generator default | `train.py --generate` regenerated 156 weeks while the docs describe 312 | Default is 312 in both scripts |

## Known gaps and risks

| Gap | Effect | Mitigation |
| --- | --- | --- |
| Synthetic data only | No real clinical distribution or edge cases | Stated in the UI and documentation; rules are configurable |
| Small evaluation sample | Metrics have wide uncertainty | Reported honestly; no performance claim |
| No browser test runner | UI regressions are caught only by build and manual checks | Build and manual smoke test; add Playwright next |
| No automated database-failure test | Error path reviewed in code only | Generic 500 handler and log file |
| One shared internal token | Weak service-to-service authentication | Replace with mTLS or signed requests before deployment |
| Tokens in localStorage | XSS would expose a session | Short lifetime, revocable; use httpOnly cookies with CSRF protection in production |
| Facility-level scoping | Doctors are not limited to assigned patients | Per-clinician assignment is on the roadmap |
| PDF writer is minimal | Text-only layout, no logo or page numbers | Use a PDF library when layout matters |
| Account lockout is time-based | No notification to the user | Admin can unlock by resetting the password |
