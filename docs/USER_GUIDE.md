# User guide

NeoShield shows different navigation, dashboards and actions for each role. Every demonstration record is synthetic.

## Sign in

1. Open <http://127.0.0.1:4200>.
2. Choose a demo account button or type an email and the password `NeoShield#2026`.
3. After five wrong passwords the account locks for 15 minutes.

## IPC officer

**Start here:** Overview → Alerts.

1. On the overview, read the KPIs and the activity feed. "Alerts awaiting review" is the workload for the unit.
2. Press **Run surveillance rules** to evaluate the configured rules. New signals appear once; duplicates are
   skipped.
3. Open **Alerts** and filter to "Awaiting review". Press a row to open the alert.
4. Read "Why this alert exists" and the evidence basis. Compare it with the laboratory and clinical record.
5. Choose a decision:
   - **Verify** – the signal is a real surveillance event.
   - **Dismiss** – a written reason is required.
   - **Verify and open an investigation** – select the lead.
6. In an investigation, document findings, assign the team, create corrective actions with owners and due dates,
   then complete or cancel them before closing.
7. Use **Generate summary** to draft a review text. The summary lists its sources and gaps and never adds clinical
   findings.
8. Open **Surveillance → Rules** to change thresholds or disable a rule. Every change is audited.

## Neonatologist / doctor

- **Patients** lists admissions. Open a record to see laboratory results, observations, devices, the surveillance
  timeline and linked alerts.
- **New admission** registers a synthetic admission with gestational age, birth weight and reason.
- **Documentation → Observations** records temperature, heart rate, respiratory rate and oxygen support.
- **Alerts** can be read; only verified events and investigations are editable according to role.

## Nurse

- **Documentation** records observations, nursing care (with optional device), incident reports and shift handover.
- **Patients** shows admitted infants with pending documentation.
- Incident reports older than 72 hours become a surveillance signal for the IPC officer.

## Laboratory personnel

- **Laboratory → New record** enters specimen type, test, results and, when growth is present, the organism.
- A new record starts as `resulted`; **Verify** confirms it and makes it eligible for surveillance rules.
- **CSV import** accepts `admission_code,specimen_type,test_type,collected_at,analyte,value,unit,organism,positive`.
  Rows with an unknown admission code are skipped and reported.
- A positive culture stays a laboratory finding. Only IPC review turns it into a verified event.

## Hospital administrator / NICU manager

- The overview shows unit activity, review completion and corrective action progress.
- **Investigations** can be reviewed and closed with documented findings.
- **Reports** produces PDF or CSV reports per period and unit, each with denominators, completeness and
  methodology.
- **Administration → Facilities** registers facilities and NICU units; units need a code and bed count.

## System administrator

- **Administration → Users** creates accounts, changes roles, resets passwords and deactivates accounts. Deactivation
  ends all sessions immediately.
- **Administration → Settings** changes alert SLAs, the review window and notification options.
- **Administration → Platform** shows counts, roles and recent sign-in attempts.
- **Administration → Audit log** lists 200 recent actions with user, entity, details and IP.

## Researcher

- Sees aggregated dashboards, trends, AI results and reports only.
- Patient lists, alerts and any record with a patient identifier are refused by the API.
- The activity feed removes patient codes for this role.

## Prevention

**Start here:** Surveillance → Prevention.

- **Hand hygiene.** Record a direct observation audit: unit, date, shift, staff role, moments observed and moments compliant. The page shows compliance as a percentage.
- **Care bundles.** Record a checklist for a central line or a ventilator. Each item is pass or fail. A failed item or a missing check becomes a signal.
- **Lines and ventilation.** Read every active line and ventilator. Press **Review need** to record the daily line review. Record inspired oxygen (FiO2) and mean airway pressure with the observations on the Documentation page.
- **Environment.** Record cleaning audits with items checked and items passed.
- **Exposures.** Record a pathogen exposure and start isolation. An exposure with no isolation step becomes a signal.
- **Antimicrobials.** Record each course with drug, start date, end date and indication. The page shows antimicrobial days per 1000 patient-days.
- **Indicators.** The page shows line infection rate per 1000 line-days, split by birth weight band, plus hand hygiene, bundle, cleaning and antimicrobial indicators per unit.

A prevention signal is not an infection. Every signal goes to the alert queue for human review.

## Reports

1. Open **Reports**, choose a type, period and unit.
2. Press **Generate report** to read it on screen.
3. Press **Export CSV** or **Export PDF**. Each export is stored in the report history.
4. Press **AI summary** for a short text that cites the report and its completeness. Check the numbers before sharing.

## AI analytics

- **Run anomaly detection** scores the last 26 weeks of aggregated indicators.
- Each row shows a score, priority and flag. Press a row to read the explanation, contributing indicators, what to
  examine and the limitations.
- "Model service offline" means the PHP fallback is in use. The numbers are then a rolling statistical screen, not the
  trained model.
- The model was trained on synthetic data; it has no clinical validation.

## Reading the numbers

- A rate is shown only when its denominator exists. `n/a` means the denominator is missing, not zero.
- "Verified events" are confirmed after review. Positive cultures and signals are not infections.
- The AI score is a statistical deviation, not a probability of infection.
