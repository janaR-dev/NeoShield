-- NeoShield 002: prevention and quality records.
--
-- Adds the data the IPC programme needs to prevent infection, not only to
-- detect it: hand hygiene audits, care-bundle checklists, line necessity
-- reviews, ventilator observations, resistant-organism flags, exposure
-- events, environmental cleaning audits, antimicrobial use and a root cause
-- record for investigations.
--
-- All rows created by the demo seed are synthetic.

CREATE TABLE IF NOT EXISTS schema_migrations (
  version TEXT PRIMARY KEY,
  applied_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS hand_hygiene_audits (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  nicu_id INTEGER NOT NULL REFERENCES nicu_units(id),
  audit_date TEXT NOT NULL,
  shift TEXT NOT NULL DEFAULT 'day' CHECK (shift IN ('day','evening','night')),
  staff_role TEXT NOT NULL DEFAULT 'nurse',
  moments_observed INTEGER NOT NULL DEFAULT 0,
  moments_compliant INTEGER NOT NULL DEFAULT 0,
  auditor_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
  notes TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS bundle_checks (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  nicu_id INTEGER NOT NULL REFERENCES nicu_units(id),
  admission_id INTEGER REFERENCES admissions(id) ON DELETE SET NULL,
  bundle_type TEXT NOT NULL CHECK (bundle_type IN ('central_line_insertion','central_line_maintenance','ventilator')),
  checked_on TEXT NOT NULL,
  checklist_json TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(checklist_json)),
  items_total INTEGER NOT NULL DEFAULT 0,
  items_passed INTEGER NOT NULL DEFAULT 0,
  passed INTEGER NOT NULL DEFAULT 1,
  checked_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
  notes TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS cleaning_audits (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  nicu_id INTEGER NOT NULL REFERENCES nicu_units(id),
  area TEXT NOT NULL,
  audit_date TEXT NOT NULL,
  items_checked INTEGER NOT NULL DEFAULT 0,
  items_passed INTEGER NOT NULL DEFAULT 0,
  issues TEXT,
  auditor_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS exposure_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  nicu_id INTEGER NOT NULL REFERENCES nicu_units(id),
  admission_id INTEGER REFERENCES admissions(id) ON DELETE SET NULL,
  pathogen TEXT NOT NULL,
  exposure_type TEXT NOT NULL DEFAULT 'patient' CHECK (exposure_type IN ('patient','staff','visitor')),
  exposed_on TEXT NOT NULL,
  isolation_started INTEGER NOT NULL DEFAULT 0,
  isolation_type TEXT,
  notes TEXT,
  reported_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS antimicrobial_use (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  admission_id INTEGER NOT NULL REFERENCES admissions(id) ON DELETE CASCADE,
  drug_name TEXT NOT NULL,
  started_on TEXT NOT NULL,
  ended_on TEXT,
  indication TEXT,
  created_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

ALTER TABLE device_records ADD COLUMN necessity_reviewed_at TEXT;
ALTER TABLE clinical_observations ADD COLUMN fio2 REAL;
ALTER TABLE clinical_observations ADD COLUMN map_cmh2 REAL;
ALTER TABLE culture_isolates ADD COLUMN is_mdro INTEGER NOT NULL DEFAULT 0;
ALTER TABLE investigations ADD COLUMN root_cause_json TEXT;

CREATE INDEX IF NOT EXISTS idx_hh_unit_date ON hand_hygiene_audits (nicu_id, audit_date);
CREATE INDEX IF NOT EXISTS idx_bundle_unit_date ON bundle_checks (nicu_id, checked_on);
CREATE INDEX IF NOT EXISTS idx_bundle_admission ON bundle_checks (admission_id, bundle_type);
CREATE INDEX IF NOT EXISTS idx_cleaning_unit_date ON cleaning_audits (nicu_id, audit_date);
CREATE INDEX IF NOT EXISTS idx_exposure_unit ON exposure_events (nicu_id, exposed_on);
CREATE INDEX IF NOT EXISTS idx_antimicrobial_admission ON antimicrobial_use (admission_id, started_on);
CREATE INDEX IF NOT EXISTS idx_isolates_mdro ON culture_isolates (is_mdro);
