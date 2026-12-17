-- NeoShield initial schema (SQLite dialect).
-- Portable SQL: VARCHAR/INTEGER/TEXT types, explicit foreign keys and indexes.
-- All records seeded by database/seed.php are SYNTHETIC.

PRAGMA foreign_keys = ON;

CREATE TABLE roles (
  code TEXT PRIMARY KEY,
  name TEXT NOT NULL,
  description TEXT
);

CREATE TABLE permissions (
  code TEXT PRIMARY KEY,
  name TEXT NOT NULL
);

CREATE TABLE role_permissions (
  role_code TEXT NOT NULL REFERENCES roles(code) ON DELETE CASCADE,
  permission_code TEXT NOT NULL REFERENCES permissions(code) ON DELETE CASCADE,
  PRIMARY KEY (role_code, permission_code)
);

CREATE TABLE facilities (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code TEXT NOT NULL UNIQUE,
  name TEXT NOT NULL,
  city TEXT,
  country TEXT,
  is_synthetic INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE nicu_units (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  facility_id INTEGER NOT NULL REFERENCES facilities(id) ON DELETE CASCADE,
  code TEXT NOT NULL,
  name TEXT NOT NULL,
  beds INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  UNIQUE (facility_id, code)
);

CREATE TABLE users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  full_name TEXT NOT NULL,
  email TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL,
  role_code TEXT NOT NULL REFERENCES roles(code),
  facility_id INTEGER REFERENCES facilities(id) ON DELETE SET NULL,
  nicu_id INTEGER REFERENCES nicu_units(id) ON DELETE SET NULL,
  is_active INTEGER NOT NULL DEFAULT 1,
  failed_attempts INTEGER NOT NULL DEFAULT 0,
  locked_until TEXT,
  last_login_at TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE auth_tokens (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  token_hash TEXT NOT NULL UNIQUE,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  expires_at TEXT NOT NULL,
  revoked_at TEXT
);

CREATE TABLE password_resets (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  token_hash TEXT NOT NULL UNIQUE,
  expires_at TEXT NOT NULL,
  used_at TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE staff_profiles (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
  job_title TEXT,
  registration_no TEXT,
  nicu_id INTEGER REFERENCES nicu_units(id) ON DELETE SET NULL
);

CREATE TABLE patients (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  patient_code TEXT NOT NULL UNIQUE,
  facility_id INTEGER NOT NULL REFERENCES facilities(id),
  nicu_id INTEGER NOT NULL REFERENCES nicu_units(id),
  sex TEXT NOT NULL CHECK (sex IN ('male','female','unknown')),
  gestational_age_weeks REAL NOT NULL,
  birth_weight_g INTEGER NOT NULL,
  birth_date TEXT NOT NULL,
  is_synthetic INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE admissions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  admission_code TEXT NOT NULL UNIQUE,
  patient_id INTEGER NOT NULL REFERENCES patients(id) ON DELETE CASCADE,
  nicu_id INTEGER NOT NULL REFERENCES nicu_units(id),
  admitted_at TEXT NOT NULL,
  discharged_at TEXT,
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','discharged','transferred')),
  reason TEXT,
  is_synthetic INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE organisms (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL UNIQUE,
  gram_stain TEXT
);

CREATE TABLE laboratory_tests (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  admission_id INTEGER NOT NULL REFERENCES admissions(id) ON DELETE CASCADE,
  specimen_type TEXT NOT NULL,
  test_type TEXT NOT NULL,
  collected_at TEXT NOT NULL,
  resulted_at TEXT,
  status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','resulted','verified','rejected')),
  entered_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
  verified_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
  notes TEXT,
  is_synthetic INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE laboratory_results (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  test_id INTEGER NOT NULL REFERENCES laboratory_tests(id) ON DELETE CASCADE,
  analyte TEXT NOT NULL,
  value TEXT,
  unit TEXT,
  flag TEXT
);

CREATE TABLE culture_isolates (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  test_id INTEGER NOT NULL REFERENCES laboratory_tests(id) ON DELETE CASCADE,
  organism_id INTEGER REFERENCES organisms(id) ON DELETE SET NULL,
  is_positive INTEGER NOT NULL DEFAULT 0,
  susceptibility_json TEXT CHECK (susceptibility_json IS NULL OR json_valid(susceptibility_json)),
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE clinical_observations (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  admission_id INTEGER NOT NULL REFERENCES admissions(id) ON DELETE CASCADE,
  recorded_at TEXT NOT NULL,
  temperature_c REAL,
  heart_rate INTEGER,
  resp_rate INTEGER,
  weight_g INTEGER,
  oxygen_support TEXT,
  notes TEXT,
  recorded_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
  is_synthetic INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE device_records (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  admission_id INTEGER NOT NULL REFERENCES admissions(id) ON DELETE CASCADE,
  device_type TEXT NOT NULL CHECK (device_type IN ('central_line','peripheral_line','ventilator','urinary_catheter')),
  started_at TEXT NOT NULL,
  ended_at TEXT,
  notes TEXT
);

CREATE TABLE nursing_records (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  admission_id INTEGER NOT NULL REFERENCES admissions(id) ON DELETE CASCADE,
  shift TEXT NOT NULL,
  care_notes TEXT,
  device_present INTEGER NOT NULL DEFAULT 0,
  device_type TEXT,
  document_status TEXT NOT NULL DEFAULT 'complete' CHECK (document_status IN ('complete','pending_review','incomplete')),
  recorded_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
  recorded_at TEXT NOT NULL
);

CREATE TABLE handover_records (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  nicu_id INTEGER NOT NULL REFERENCES nicu_units(id),
  admission_id INTEGER REFERENCES admissions(id) ON DELETE SET NULL,
  from_staff INTEGER REFERENCES users(id) ON DELETE SET NULL,
  to_staff INTEGER REFERENCES users(id) ON DELETE SET NULL,
  shift_date TEXT NOT NULL,
  summary TEXT,
  tasks_pending TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE incident_reports (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  nicu_id INTEGER NOT NULL REFERENCES nicu_units(id),
  admission_id INTEGER REFERENCES admissions(id) ON DELETE SET NULL,
  category TEXT NOT NULL,
  description TEXT NOT NULL,
  severity TEXT NOT NULL DEFAULT 'moderate',
  reported_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
  reported_at TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open','linked','closed'))
);

CREATE TABLE surveillance_rules (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code TEXT NOT NULL UNIQUE,
  name TEXT NOT NULL,
  category TEXT NOT NULL,
  rule_type TEXT NOT NULL CHECK (rule_type IN ('event','aggregate')),
  description TEXT,
  config_json TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(config_json)),
  severity TEXT NOT NULL DEFAULT 'medium',
  is_active INTEGER NOT NULL DEFAULT 1,
  version INTEGER NOT NULL DEFAULT 1,
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE surveillance_indicators (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code TEXT NOT NULL UNIQUE,
  name TEXT NOT NULL,
  category TEXT NOT NULL,
  numerator_definition TEXT NOT NULL,
  denominator_definition TEXT,
  unit_label TEXT,
  is_synthetic INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE surveillance_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  admission_id INTEGER REFERENCES admissions(id) ON DELETE CASCADE,
  rule_code TEXT NOT NULL REFERENCES surveillance_rules(code),
  event_type TEXT NOT NULL,
  detected_at TEXT NOT NULL,
  window_key TEXT NOT NULL,
  basis_json TEXT NOT NULL DEFAULT '{}',
  status TEXT NOT NULL DEFAULT 'signal' CHECK (status IN ('signal','verified','dismissed')),
  verified_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
  verified_at TEXT,
  notes TEXT,
  is_synthetic INTEGER NOT NULL DEFAULT 1,
  UNIQUE (rule_code, admission_id, window_key)
);

CREATE TABLE alerts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  alert_code TEXT NOT NULL UNIQUE,
  category TEXT NOT NULL,
  source TEXT NOT NULL,
  severity TEXT NOT NULL DEFAULT 'medium',
  priority INTEGER NOT NULL DEFAULT 3,
  nicu_id INTEGER NOT NULL REFERENCES nicu_units(id),
  admission_id INTEGER REFERENCES admissions(id) ON DELETE SET NULL,
  event_id INTEGER REFERENCES surveillance_events(id) ON DELETE SET NULL,
  explanation TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'new' CHECK (status IN ('new','assigned','under_review','verified','dismissed','investigation','resolved')),
  assigned_to INTEGER REFERENCES users(id) ON DELETE SET NULL,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now')),
  sla_due_at TEXT
);

CREATE TABLE alert_notes (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  alert_id INTEGER NOT NULL REFERENCES alerts(id) ON DELETE CASCADE,
  author_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
  note TEXT NOT NULL,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE investigations (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  investigation_code TEXT NOT NULL UNIQUE,
  alert_id INTEGER REFERENCES alerts(id) ON DELETE SET NULL,
  title TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open','in_progress','pending_review','closed')),
  lead_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
  opened_at TEXT NOT NULL,
  closed_at TEXT,
  findings TEXT,
  closure_notes TEXT
);

CREATE TABLE investigation_assignments (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  investigation_id INTEGER NOT NULL REFERENCES investigations(id) ON DELETE CASCADE,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  team_role TEXT,
  assigned_at TEXT NOT NULL DEFAULT (datetime('now')),
  UNIQUE (investigation_id, user_id)
);

CREATE TABLE corrective_actions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  investigation_id INTEGER NOT NULL REFERENCES investigations(id) ON DELETE CASCADE,
  description TEXT NOT NULL,
  owner_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
  due_date TEXT,
  status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','in_progress','completed','overdue','cancelled')),
  progress INTEGER NOT NULL DEFAULT 0 CHECK (progress BETWEEN 0 AND 100),
  completed_at TEXT,
  notes TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE notifications (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  title TEXT NOT NULL,
  body TEXT NOT NULL,
  link TEXT,
  is_read INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE audit_logs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
  action TEXT NOT NULL,
  entity TEXT,
  entity_id TEXT,
  ip TEXT,
  details TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE login_history (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
  email TEXT NOT NULL,
  success INTEGER NOT NULL DEFAULT 0,
  ip TEXT,
  user_agent TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE model_versions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  version TEXT NOT NULL UNIQUE,
  algorithm TEXT NOT NULL,
  trained_at TEXT NOT NULL,
  metrics_json TEXT NOT NULL DEFAULT '{}',
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived')),
  notes TEXT
);

CREATE TABLE model_predictions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  model_version_id INTEGER REFERENCES model_versions(id) ON DELETE SET NULL,
  nicu_id INTEGER REFERENCES nicu_units(id) ON DELETE SET NULL,
  metric TEXT NOT NULL,
  period_start TEXT,
  period_end TEXT,
  score REAL,
  priority TEXT,
  is_anomaly INTEGER NOT NULL DEFAULT 0,
  explanation TEXT,
  payload_json TEXT NOT NULL DEFAULT '{}',
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE report_records (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  report_type TEXT NOT NULL,
  period_start TEXT NOT NULL,
  period_end TEXT NOT NULL,
  facility_id INTEGER REFERENCES facilities(id) ON DELETE SET NULL,
  nicu_id INTEGER REFERENCES nicu_units(id) ON DELETE SET NULL,
  generated_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
  generated_at TEXT NOT NULL DEFAULT (datetime('now')),
  payload_json TEXT NOT NULL DEFAULT '{}',
  file_name TEXT
);

CREATE TABLE settings (
  key TEXT PRIMARY KEY,
  value TEXT NOT NULL,
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX idx_admissions_patient ON admissions(patient_id);
CREATE INDEX idx_admissions_nicu ON admissions(nicu_id);
CREATE INDEX idx_tests_admission ON laboratory_tests(admission_id);
CREATE INDEX idx_tests_collected ON laboratory_tests(collected_at);
CREATE INDEX idx_results_test ON laboratory_results(test_id);
CREATE INDEX idx_isolates_test ON culture_isolates(test_id);
CREATE INDEX idx_obs_admission ON clinical_observations(admission_id);
CREATE INDEX idx_devices_admission ON device_records(admission_id);
CREATE INDEX idx_events_status ON surveillance_events(status);
CREATE INDEX idx_events_detected ON surveillance_events(detected_at);
CREATE INDEX idx_alerts_status ON alerts(status);
CREATE INDEX idx_alerts_unit ON alerts(nicu_id);
CREATE INDEX idx_notifications_user ON notifications(user_id, is_read);
CREATE INDEX idx_audit_user ON audit_logs(user_id);
CREATE INDEX idx_predictions_unit ON model_predictions(nicu_id, created_at);
