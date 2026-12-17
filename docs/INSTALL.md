# Installation guide

## Requirements

| Component | Version used | Notes |
| --- | --- | --- |
| PHP | 8.0.30 | Extensions: `pdo_sqlite`, `curl`, `json`, `mbstring`, `openssl` |
| Node.js / npm | 24.16 / 11.13 | Angular 20 needs Node 20.19+, 22.12+ or 24 |
| Python | 3.15.2 | FastAPI, uvicorn, pandas, numpy, matplotlib |
| Browser | Chromium, Edge, Firefox | Tested in Chromium |

No MySQL server is required for the demonstration. SQLite is used through PDO.

## 1. Database

```bash
php database/seed.php
```

This creates `database/neoshield.sqlite3` from `database/migrations/001_schema.sql` and fills it with synthetic data:
3 facilities, 5 NICUs, 12 users, 120 admissions, about 350 laboratory tests, observations, device and nursing
records, 8 surveillance rules, historical alerts, 12 investigations and the first rule-engine run.

The script is destructive by default. Pass `--keep` to seed into an existing file.

## 2. PHP API

```bash
php -S 127.0.0.1:8080 -t backend/public backend/public/index.php
```

Check <http://127.0.0.1:8080/api/health>.

## 3. Python AI service

Create the environment once:

```bash
cd ai
python -m venv .venv
./.venv/Scripts/python.exe -m pip install -r requirements.txt
./.venv/Scripts/python.exe train.py --generate --weeks 312
```

Start the service in its own window:

```bash
cmd //c 'scripts\start-ai.bat'
```

The quotes matter in Git Bash, because Git Bash changes an unquoted `/` to a Windows path.

The script opens a new window named "NeoShield AI service" and runs uvicorn there. The service keeps running when the
terminal you typed the command in closes. Close the AI window to stop the service. If port 8001 is already in use,
the script says so and starts nothing.

In File Explorer you can also double-click `scripts\start-ai.bat`.

Check <http://127.0.0.1:8001/health>. The model is trained automatically on first start if no artefact exists.

On Linux or macOS use `python3` and `./.venv/bin/python`, and start the service in its own terminal window:

```bash
cd ai
./.venv/bin/python -m uvicorn app:app --host 127.0.0.1 --port 8001
```

## 4. Angular frontend

```bash
cd frontend
npm install
npm start
```

Open <http://127.0.0.1:4200>. Demo password for every account: `NeoShield#2026`.

## Configuration

The backend reads environment variables (defaults in brackets):

| Variable | Default | Purpose |
| --- | --- | --- |
| `NEOSHIELD_DB` | `database/neoshield.sqlite3` | Database file path |
| `NEOSHIELD_AI_URL` | `http://127.0.0.1:8001` | AI service base URL; set to empty to disable |
| `NEOSHIELD_AI_TOKEN` | `neoshield-internal-dev-token` | Shared internal token |
| `NEOSHIELD_TOKEN_TTL` | `12` | Session lifetime in hours |
| `NEOSHIELD_ENV` | `development` | Environment label |
| `NEOSHIELD_CORS_ORIGIN` | `*` | Allowed browser origin. Set the exact frontend origin outside development |

The AI service reads `NEOSHIELD_AI_TOKEN`, `NEOSHIELD_AI_HOST` and `NEOSHIELD_AI_PORT`.

The frontend API base URL is in `frontend/src/app/core/api.config.ts`.

## Reset the demonstration data

```bash
php database/seed.php
```

Every user, patient, result and action is regenerated with the same seed, so the demonstration is repeatable. The
seeded timestamps are relative to the day you run it.

## Troubleshooting

| Symptom | Cause and fix |
| --- | --- |
| `503 The database is not installed` | Run `php database/seed.php` |
| Login returns 401 for a demo account | The database was reseeded; tokens from the previous run are invalid. Sign in again |
| Dashboard shows "The API is not reachable" | The PHP server is not running on port 8080 |
| AI page shows "Fallback statistics in use" | The Python service is down. Start it with `scripts/start-ai.bat` (Windows) and check <http://127.0.0.1:8001/health> |
| `ImportError: DLL load failed ... _argkmin` | scikit-learn is blocked by the machine policy; the NumPy model does not need it |
| Angular port in use | `npm start -- --port 4300` |
| PDF download opens an empty file | Check that the request used `format=pdf`; the response starts with `%PDF-1.4` |
