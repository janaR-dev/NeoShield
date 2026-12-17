# Database

The schema is defined in `database/migrations/001_schema.sql`. It is normalised, uses foreign keys, checks and
indexes, and supports several facilities and NICUs.

## ER diagram

```mermaid
erDiagram
  ROLES ||--o{ USERS : assigns
  ROLES ||--o{ ROLE_PERMISSIONS : grants
  PERMISSIONS ||--o{ ROLE_PERMISSIONS : included
  FACILITIES ||--o{ NICU_UNITS : contains
  FACILITIES ||--o{ USERS : employs
  NICU_UNITS ||--o{ USERS : based_in
  USERS ||--|| STAFF_PROFILES : has
  USERS ||--o{ AUTH_TOKENS : owns
  USERS ||--o{ PASSWORD_RESETS : requests
  NICU_UNITS ||--o{ PATIENTS : admits
  PATIENTS ||--o{ ADMISSIONS : has
  NICU_UNITS ||--o{ ADMISSIONS : receives
  ADMISSIONS ||--o{ LABORATORY_TESTS : has
  LABORATORY_TESTS ||--o{ LABORATORY_RESULTS : has
  LABORATORY_TESTS ||--o{ CULTURE_ISOLATES : has
  ORGANISMS ||--o{ CULTURE_ISOLATES : identified_as
  ADMISSIONS ||--o{ CLINICAL_OBSERVATIONS : records
  ADMISSIONS ||--o{ DEVICE_RECORDS : uses
  ADMISSIONS ||--o{ NURSING_RECORDS : documents
  NICU_UNITS ||--o{ HANDOVER_RECORDS : logs
  NICU_UNITS ||--o{ INCIDENT_REPORTS : receives
  ADMISSIONS ||--o{ INCIDENT_REPORTS : involves
  SURVEILLANCE_RULES ||--o{ SURVEILLANCE_EVENTS : triggers
  ADMISSIONS ||--o{ SURVEILLANCE_EVENTS : monitored_by
  SURVEILLANCE_EVENTS ||--o| ALERTS : escalates_to
  NICU_UNITS ||--o{ ALERTS : raised_in
  ALERTS ||--o{ ALERT_NOTES : has
  ALERTS ||--o| INVESTIGATIONS : opens
  INVESTIGATIONS ||--o{ INVESTIGATION_ASSIGNMENTS : team
  INVESTIGATIONS ||--o{ CORRECTIVE_ACTIONS : requires
  USERS ||--o{ CORRECTIVE_ACTIONS : owns
  USERS ||--o{ NOTIFICATIONS : receives
  USERS ||--o{ AUDIT_LOGS : performs
  USERS ||--o{ LOGIN_HISTORY : signs_in
  MODEL_VERSIONS ||--o{ MODEL_PREDICTIONS : produces
  NICU_UNITS ||--o{ MODEL_PREDICTIONS : scored_for
  USERS ||--o{ REPORT_RECORDS : generates
```

## Table groups

| Group | Tables |
| --- | --- |
| Access | `roles`, `permissions`, `role_permissions`, `users`, `auth_tokens`, `password_resets`, `staff_profiles` |
| Organisation | `facilities`, `nicu_units` |
| Clinical | `patients`, `admissions`, `laboratory_tests`, `laboratory_results`, `culture_isolates`, `organisms`, `clinical_observations`, `device_records`, `nursing_records`, `handover_records`, `incident_reports` |
| Surveillance | `surveillance_rules`, `surveillance_indicators`, `surveillance_events`, `alerts`, `alert_notes` |
| Follow-up | `investigations`, `investigation_assignments`, `corrective_actions` |
| Platform | `notifications`, `audit_logs`, `login_history`, `settings` |
| AI and reporting | `model_versions`, `model_predictions`, `report_records` |

## Key constraints

- `patients.patient_code`, `admissions.admission_code`, `alerts.alert_code`, `investigations.investigation_code` are
  unique.
- `surveillance_events` is unique on `(rule_code, admission_id, window_key)`; this makes engine runs idempotent.
- Enum-like columns use `CHECK` constraints: sex, admission status, laboratory status, alert status, investigation
  status, corrective action status, device type.
- JSON columns (`config_json`, `basis_json`, `payload_json`, `susceptibility_json`, `metrics_json`) carry
  `json_valid()` checks.
- Deleting a patient cascades to admissions and their records; deleting a user sets historical references to `NULL`
  instead of deleting clinical history.

## Deletion policy

| Entity | Policy |
| --- | --- |
| Patient / admission | Cascade delete of dependent clinical records (used only for synthetic resets) |
| Laboratory test | Cascade to its results and isolates |
| Alert | Keeps its surveillance event; deleting an alert is not exposed by the API |
| Investigation | Not deletable; closing is the terminal state |
| User | Deactivated, never deleted, so audit references stay valid |
| Audit log | Append-only |

## Indexes

Indexes cover every foreign-key join used by the dashboards and lists: admissions by patient and unit, tests by
admission and collected date, observations and devices by admission, events by status and date, alerts by status and
unit, notifications by user and read state, audit by user, predictions by unit and date.

## Derived indicators

| Indicator | Numerator | Denominator |
| --- | --- | --- |
| Positive culture rate | Distinct admissions with at least one positive isolate in the period | Patient-days (admission → discharge or period end) |
| Central line utilisation | Central-line days | Patient-days |
| Review completion | Signals verified or dismissed | All signals in the period |
| Alert review time | Reviewed alerts | Hours from creation to last status change |
| Action closure | Completed actions | All actions created in the period |

A rate is `null` when the denominator is absent. The UI shows `n/a` and explains that a missing denominator is a data
quality finding, not a zero.

## MySQL port

The schema is portable. To run on MySQL 8:

1. Replace `INTEGER PRIMARY KEY AUTOINCREMENT` with `BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY`.
2. Replace `TEXT` timestamps with `DATETIME` and `DEFAULT (datetime('now'))` with `DEFAULT CURRENT_TIMESTAMP`.
3. Replace `TEXT` JSON columns with `JSON`; drop `json_valid()` checks (MySQL enforces the type).
4. Replace `datetime('now', '-7 days')` expressions with `DATE_SUB(NOW(), INTERVAL 7 DAY)` in the engine and analytics
   queries (they are the only SQLite-specific date expressions).
5. Change the DSN in `backend/src/Core/Config.php` to a `mysql:` DSN and provide credentials.

No other change is needed: every query uses PDO prepared statements.
