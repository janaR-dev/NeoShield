# Future development roadmap

## Phase 1 — Clinical readiness (next)

1. **Case definitions with the IPC committee.** Replace generic thresholds with approved neonatal case definitions,
   including device-associated events with explicit device-day denominators.
2. **Clinician assignment.** Limit doctors and nurses to assigned admissions, with an explicit handover of assignment.
3. **Data quality workflow.** Assign owners to missing-data signals and measure time to completeness.
4. **Duplicate and merge handling.** Detect duplicated laboratory records from CSV imports and support a documented
   correction workflow.
5. **Structured antimicrobial susceptibility.** Replace the JSON column with a normalised susceptibility table.

## Phase 2 — Production platform

1. **MySQL or PostgreSQL** with managed backups, read replicas and a migration tool.
2. **TLS, reverse proxy and secret management.** Rotate the internal service token; sign internal requests.
3. **httpOnly session cookies with CSRF protection**, MFA for administrators, password policy and account expiry.
4. **Email and SMS notification provider** with per-role escalation rules.
5. **Hospital integration (HL7 v2 / FHIR).** Import admissions, laboratory results and microbiology feeds instead of
   manual entry.
6. **Offline-first data entry** for wards with unreliable networks.
7. **Audit export and retention policy** aligned with national health data rules.

## Phase 3 — Analytics and AI

1. **Prospective evaluation.** Run parallel surveillance for three to six months and compare alerts with confirmed
   events to measure precision among reviewed alerts.
2. **Better features.** Include device-days, unit occupancy, seasonality and specimen collection intensity.
3. **Models.** Compare Isolation Forest with seasonal decomposition and a supervised model once enough verified events
   exist. Keep the rule engine as the safety baseline.
4. **Cluster detection.** Spatial-temporal cluster analysis per unit and per organism.
5. **Calibration and drift monitoring.** Track score distributions, alert volume and review outcomes over time.
6. **Cohort queries for approved research** on de-identified data, with export controls.

## Phase 4 — Product and scale

1. Multi-tenant facility provisioning with per-facility configuration and branding.
2. Mobile layout for nursing documentation and handover.
3. Localisation (English, Swahili) and offline print forms.
4. Role-specific onboarding tours and in-app help.
5. Automated end-to-end tests (Playwright) and load tests for the reporting endpoints.
6. Performance work: materialised weekly aggregates, pagination tuning, background job queue for rule runs.

## Explicitly out of scope

- Autonomous diagnosis, treatment recommendation or medication ordering.
- Individual patient risk prediction presented as clinical advice.
- Staff performance scoring or punitive reporting from surveillance data.
