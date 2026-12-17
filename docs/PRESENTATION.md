# Competition presentation

## Slide 1 — Problem

Every NICU produces infection-relevant data every day: blood cultures, CRP results, device days, nursing notes,
incident reports and handovers. In many units these live in different places. The infection prevention team therefore
spends its time collecting information instead of analysing it. Signals are missed, denominators are unknown, and
corrective actions are hard to prove.

## Slide 2 — Current gaps

- Fragmented records across laboratory, nursing and management systems.
- Manual surveillance in spreadsheets; no audit trail.
- Positive cultures treated as infections without review.
- Rates calculated without patient-days or device-days.
- No link from a signal to an investigation and a completed action.

## Slide 3 — The NeoShield solution

One platform that connects:

admission → laboratory → nursing and device records → configurable surveillance rules → alert → human review →
investigation → corrective action → report.

The platform never diagnoses. It organises evidence and makes review traceable.

## Slide 4 — Architecture

```
Angular SPA  →  PHP REST API  →  SQLite (MySQL-ready schema)
                       ↓
                 Python FastAPI AI service
```

- PHP is the single writer of clinical data.
- The AI service never touches the database, so it can fail without stopping surveillance.
- Every endpoint declares its permission; every query is prepared.

## Slide 5 — Innovation

1. **Configurable rules, not hardcoded logic.** Thresholds live in the database and can be changed by the IPC officer.
2. **Explainable anomaly detection.** Isolation Forest over weekly indicators, with the contributing features, the
   deviation from the recent mean and explicit limitations.
3. **Honest evaluation.** Precision 0.562, recall 0.818, F1 0.667 on held-out synthetic weeks, clearly labelled as
   synthetic.
4. **Traceable summaries.** Report and investigation summaries list their source rows and data gaps.
5. **Clinical separation throughout.** Signal ≠ alert ≠ verified event ≠ diagnosis, in the schema, the API and the UI.

## Slide 6 — Dashboards

- Overview: admissions under surveillance, signals, alerts awaiting review, verified events, open investigations,
  corrective actions, activity feed.
- Surveillance: rates with patient-day and device-day denominators, period comparison, review completion, rule
  configuration.
- AI analytics: model status, score distribution, flagged weeks, contributors, data quality.
- Investigations: findings, team, actions, deadlines, closure rules.
- Reports: nine report types with methodology, completeness and PDF/CSV export.

## Slide 7 — Demonstration script (8 minutes)

1. **Minute 0–1: sign in as IPC officer.** Show the overview, the alert count and the synthetic-data notice.
2. **Minute 1–2: patients.** Open an admission; show the timeline mixing laboratory, observation and surveillance
   records.
3. **Minute 2–3: laboratory.** Enter a positive blood culture for an active admission, verify it as laboratory staff.
4. **Minute 3–4: surveillance.** Run the rules. Explain that the engine creates the signal once and that a duplicate
   run creates nothing.
5. **Minute 4–5: alert review.** Open the new alert, read the evidence basis, dismiss a different alert with a reason,
   then open an investigation for the new one.
6. **Minute 6–7: investigation.** Add findings, create a corrective action, try to close early (blocked), complete the
   action, close, and show the alert becomes resolved.
7. **Minute 7–8: AI and reports.** Run anomaly detection, open a flagged week and read the explanation. Generate the
   weekly PDF report and show the methodology and limitations.

## Slide 8 — Expected impact (indicators to measure, not claimed)

- Time from signal to review.
- Percentage of alerts reviewed within the unit SLA.
- Completeness of surveillance records.
- Investigation completion and corrective action closure.
- Agreement between anomaly alerts and later confirmed clusters.

These are proposed indicators. This prototype has no evaluation of clinical impact.

## Slide 9 — Feasibility and scalability

- Runs on commodity infrastructure; PHP and MySQL are widely supported in hospital IT.
- Modular services: the AI service can be scaled, retrained or removed independently.
- Multi-facility schema from the start.
- Synthetic-data demonstration means no patient information leaves the hospital during evaluation.

## Slide 10 — Limitations and next steps

- Synthetic data only; clinical definitions need IPC approval.
- No clinical validation of the model.
- Single-site deployment model; HL7/FHIR integration is the next technical step.
- Planned: prospective evaluation, clinician assignment, email escalation, MySQL production deployment.

## Closing line

NeoShield does not replace the infection prevention team. It gives the team complete, explainable and auditable
evidence, so reviews happen faster and safer beginnings become measurable.
