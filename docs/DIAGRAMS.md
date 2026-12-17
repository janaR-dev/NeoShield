# Diagrams

All diagrams use Mermaid and render on GitHub or in any Mermaid viewer.

## Use-case diagram

```mermaid
flowchart LR
  Admin([System administrator])
  Manager([Hospital administrator])
  IPC([IPC officer])
  Doctor([Neonatologist])
  Nurse([Nurse])
  Lab([Laboratory personnel])
  Researcher([Researcher])

  Login((Sign in))
  ManageUsers((Manage users and roles))
  ManageUnits((Register facilities and NICUs))
  ReviewData((Review patient and laboratory data))
  Document((Document observations and nursing care))
  EnterLab((Enter and verify laboratory results))
  RunRules((Run surveillance rules))
  ConfigureRules((Configure rule thresholds))
  ReviewAlert((Review and verify alerts))
  Investigate((Open and manage investigations))
  Actions((Track corrective actions))
  Analyse((Analyse aggregated indicators))
  AISignals((Review AI anomaly signals))
  Reports((Generate reports))
  Audit((Read audit log))

  Admin --> ManageUsers
  Admin --> ManageUnits
  Admin --> ConfigureRules
  Admin --> Audit
  Manager --> ManageUnits
  Manager --> ReviewData
  Manager --> Investigate
  Manager --> Reports
  IPC --> RunRules
  IPC --> ConfigureRules
  IPC --> ReviewAlert
  IPC --> Investigate
  IPC --> Actions
  IPC --> AISignals
  IPC --> Reports
  Doctor --> ReviewData
  Doctor --> Document
  Doctor --> ReviewAlert
  Doctor --> Investigate
  Nurse --> Document
  Nurse --> ReviewData
  Lab --> EnterLab
  Lab --> ReviewData
  Researcher --> Analyse
  Researcher --> Reports
  Login --> ReviewData
```

## Activity: alert review to investigation closure

```mermaid
flowchart TD
  A[Rule run or AI detection] --> B[Surveillance signal created]
  B --> C[Alert queued for review]
  C --> D{Reviewer examines records}
  D -->|Dismiss| E[Reason recorded, event dismissed]
  D -->|Verify| F[Event verified]
  D -->|Investigate| G[Investigation opened]
  G --> H[Team assigned and findings documented]
  H --> I[Corrective actions created]
  I --> J{All actions complete or cancelled?}
  J -->|No| I
  J -->|Yes| K[Findings and closure notes recorded]
  K --> L[Investigation closed, alert resolved]
  E --> M[Audit log entry]
  F --> M
  L --> M
```

## Activity: laboratory record to surveillance signal

```mermaid
flowchart TD
  A[Laboratory result entered] --> B[Resulted status]
  B --> C{Laboratory verification}
  C -->|Verified| D[Eligible for surveillance rules]
  C -->|Rejected| E[Record rejected, reason kept]
  D --> F[Rule engine evaluates configurable thresholds]
  F --> G{Match}
  G -->|No| H[No signal]
  G -->|Yes| I[Signal and alert created once per window]
  I --> J[IPC reviewer notified]
```

## Sequence: human review and investigation

```mermaid
sequenceDiagram
  actor IPC as IPC officer
  participant UI as Angular app
  participant API as PHP API
  participant DB as SQLite
  IPC->>UI: Open alert queue
  UI->>API: GET /alerts?status=pending
  API->>DB: SELECT alerts, patients, units
  DB-->>API: rows
  API-->>UI: alert list
  IPC->>UI: Open alert and read evidence
  UI->>API: GET /alerts/125
  API-->>UI: alert, event, basis, notes
  IPC->>UI: Choose "open investigation" and write a note
  UI->>API: POST /alerts/125/review
  API->>DB: BEGIN
  API->>DB: UPDATE surveillance_events SET status='verified'
  API->>DB: INSERT investigations, assignments, alert_note
  API->>DB: UPDATE alerts SET status='investigation'
  API->>DB: INSERT audit_logs
  API->>DB: COMMIT
  API-->>UI: investigation_id
  UI-->>IPC: Investigation screen
```

## Sequence: AI anomaly detection with fallback

```mermaid
sequenceDiagram
  actor IPC as IPC officer
  participant UI as Angular app
  participant API as PHP API
  participant DB as SQLite
  participant AI as Python AI service
  IPC->>UI: Run anomaly detection
  UI->>API: POST /ai/run {metric}
  API->>DB: Aggregate 26 weekly features
  API->>AI: POST /anomaly/detect (5 s timeout)
  alt AI service available
    AI-->>API: scored weeks + explanations
  else AI service down or slow
    API->>API: Rolling mean/std fallback screen
  end
  API->>DB: INSERT model_predictions
  API->>DB: INSERT alerts for recent high-priority weeks
  API-->>UI: model, predictions, alerts created
```

## Sequence: report generation

```mermaid
sequenceDiagram
  actor Manager as NICU manager
  participant UI as Angular app
  participant API as PHP API
  participant DB as SQLite
  Manager->>UI: Choose report, period, unit
  UI->>API: GET /reports/weekly_surveillance?format=pdf
  API->>DB: Aggregate numerators, denominators, completeness
  API->>DB: INSERT report_records
  API-->>UI: PDF file with methodology and limitations
  UI-->>Manager: Download
```
