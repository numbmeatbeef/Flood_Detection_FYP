# Flood Risk Prediction and Monitoring System

Final year project prototype. The system predicts each river station's JPS water-level status
(Normal, Alert/Waspada, Warning/Amaran, Danger/Bahaya) **6 hours ahead** with machine learning,
shows it on a PHP web portal and a Power BI dashboard, and alerts subscribed residents and authority
officers by Telegram and in the portal when Warning or Danger is expected.

| Part | Technology |
|---|---|
| Database | Microsoft SQL Server (Express is fine), tables, views and stored procedures |
| Web portal | PHP 8.2/8.3 with `pdo_sqlsrv`, plain PHP (no framework), Chart.js and Leaflet bundled locally |
| Machine learning | Python: scikit-learn Random Forest (main model), Logistic Regression and XGBoost (baselines) |
| Data | Synthetic hourly rainfall and river levels, calibrated to JPS thresholds and monsoon seasons |
| Dashboard | Power BI Desktop, reading the `vw_bi_*` views |
| Alerts | Telegram Bot, or a local outbox folder for demos |

> All readings are synthetic and labelled as such (`IsSynthetic = 1`). Some station thresholds are
> estimates; see [Station thresholds](#station-thresholds) before you submit.

---

## Folder layout

```
flood-risk-system/
├── config/app.example.ini     settings shared by PHP and Python (copy to app.ini)
├── database/                  SQL scripts, run in order 01 → 04 (00 optional)
├── python/
│   ├── generate_data.py       synthetic data generator + validation
│   ├── train_model.py         trains and compares RF / LR / XGBoost
│   ├── predict.py             6-hour-ahead predictions with the active model
│   ├── import_stations.py     load official thresholds from data/stations.csv
│   ├── features.py            feature engineering shared by training and prediction
│   ├── data/stations.csv      the 10 monitoring stations
│   └── models/                trained models are saved here
├── web/
│   ├── public/                web root (point the web server here)
│   │   ├── admin/             administrator pages
│   │   ├── authority/         authority (JPS/BOMBA/council) pages
│   │   └── user/              public user pages
│   ├── src/                   PHP classes (database, auth, alerts, mailer, pipeline)
│   ├── templates/             page header and footer
│   ├── cli/                   scripts for Windows Task Scheduler
│   └── storage/               email outbox and fallback log
└── powerbi/                   Power BI guide and DAX measures
```

---

## 1. Install the software (Windows 10/11)

1. **SQL Server 2019 or 2022 Express** and **SQL Server Management Studio (SSMS)**.
2. **Microsoft ODBC Driver 18 for SQL Server** (x64). Used by both PHP and Python.
3. **PHP 8.3** (x64). Either the zip from windows.php.net, or XAMPP.
4. **Microsoft Drivers for PHP for SQL Server** (5.12 or newer). Copy the DLL that matches your PHP
   into `php\ext`, for example `php_pdo_sqlsrv_83_nts_x64.dll` (zip PHP) or `php_pdo_sqlsrv_83_ts_x64.dll` (XAMPP).
5. **Composer** (getcomposer.org).
6. **Python 3.11 or 3.12** (tick "Add python.exe to PATH").
7. **Power BI Desktop** (Microsoft Store).

In `php.ini` make sure these lines are present and not commented out:

```ini
extension=pdo_sqlsrv_83_nts_x64   ; use the exact DLL name you copied, without "php_" and ".dll"
extension=mbstring
extension=openssl                 ; needed for HTTPS calls to Telegram
```

Check with `php -m` that `pdo_sqlsrv` appears in the list.

## 2. Create the database

Open SSMS, connect to your instance (usually `localhost\SQLEXPRESS`) and run the scripts **in this order**
(File > Open > Execute):

1. `database/01_schema.sql`, creates `FloodRiskDB` and all tables. **Re-running it deletes all data.**
2. `database/02_views.sql`
   (Upgrading an existing database? Run `database/05_add_approvedat.sql` once instead of steps 1 to 4.)
3. `database/03_procedures.sql`
4. `database/04_seed.sql`, risk levels, the 10 stations and the demo accounts
   If you prefer `sqlcmd`, add `-I` (the filtered index needs QUOTED_IDENTIFIER ON), e.g.
   `sqlcmd -S localhost\SQLEXPRESS -E -I -i database\01_schema.sql`.
   Then `database/06_triggers.sql`: an audit trigger on station thresholds and a trigger that blocks
   promoting any account to Administrator. It keeps all data, so it is also safe on an existing database.
5. *(optional)* `database/00_create_login.sql`, a SQL login `flood_app` for the app. To use it, enable
   "SQL Server and Windows Authentication mode" (server Properties > Security) and restart the SQL Server service.
   Change the password in the script first.

## 3. Configure

```bat
copy config\app.example.ini config\app.ini
```

Edit `config/app.ini`:

- `[database] server`: e.g. `localhost\SQLEXPRESS`.
- `username`/`password`: the `flood_app` login, **or leave `username` empty** to use Windows authentication.
- `[python] executable`: full path to the virtual environment's `python.exe` (step 4).
- Leave `[telegram] enabled = 0` for now: alert messages are written to `web/storage/outbox` as `.txt` files.

## 4. Install the Python and PHP packages

```bat
cd python
py -3.12 -m venv .venv
.venv\Scripts\activate
pip install -r requirements.txt
cd ..\web
composer install
```

Then set, for example:

```ini
[python]
executable = "C:\Users\you\flood-risk-system\python\.venv\Scripts\python.exe"
```

## 5. Generate data, train and predict (first run)

With the virtual environment active, from the `python` folder:

```bat
python generate_data.py --days 730 --seed 42 --replace
python train_model.py
python predict.py --backfill-days 30
python predict.py
```

| Step | What it does | Time (typical laptop) |
|---|---|---|
| `generate_data.py` | 2 years × 10 stations = 175,200 hourly readings, validated and loaded | under a minute |
| `train_model.py` | trains all three models on the first year, tests on the most recent year, saves metrics, activates Random Forest | 1 to 2 minutes |
| `predict.py --backfill-days 30` | predicts every hour of the last 30 days, so predicted vs actual can be compared | seconds |
| `predict.py` | predicts the latest hour for every station | seconds |

You can do the same from the portal: **Admin > Synthetic data > Generate dataset** (tick "Then train the models").

## 6. Run the portal

The simplest way, from the project folder:

```bat
php -S localhost:8000 -t web/public
```

Open http://localhost:8000.

**XAMPP / Apache instead:** put the project in `htdocs`, then open
`http://localhost/flood-risk-system/web/public/`. The `.htaccess` files block access to everything outside
`web/public`. If links break, set `base_url = "/flood-risk-system/web/public"` in `config/app.ini`, and set
`public_url` to the full address so links in alerts work.

### Demo accounts

| Role | Email | Password |
|---|---|---|
| Administrator | admin@floodrisk.local | Admin@123 |
| Authority (JPS officer) | officer@floodrisk.local | Authority@123 |
| Public (follows SGR-TSM and SGR-TTD) | resident@floodrisk.local | Public@123 |

Change these passwords (Account page) before showing the system to anyone.

---

## What each role can do

**Public users**: register, choose stations to follow, see every station's staff gauge, current level and
6-hour prediction, receive Telegram and portal alerts, change alert settings.

**Authority users**: risk dashboard (stations ranked by predicted risk, map, hours at each level, monsoon
pattern, model reliability, embedded Power BI report), prediction history with predicted vs actual, alert
history, reports and CSV exports, and a priority alert for every station.

**Administrators**: everything above, plus users (create authority accounts, roles, deactivate, reset
passwords), stations and thresholds, synthetic data (generate, add hours, inject storms), models (train,
compare, confusion matrix, feature importance, activate, backfill), alerts and Telegram (raise, send, retry,
test), and the system log.

---

## Demonstration script (for UAT or your presentation)

1. Sign in as **admin**. Open **Flood data > Add hours**: 3 hours, inject a storm at
   *Sg. Klang at Taman Sri Muda*, keep "Then predict, raise alerts and send Telegram Bot alerts" ticked. Click **Add hours**.
2. The output shows the new readings, the prediction and the alerts. The storm is random, so check the predicted level.
   A station does not alert again at the same or a lower level within 6 data hours, so regenerate the dataset after
   rehearsing, or use another station.
3. Open the **Station board** and show the station's staff gauge and predicted level.
4. Open `web/storage/outbox` to show the logged Telegram messages.
5. Sign in as **resident**: the notification is waiting, and **My stations** shows the same prediction.
6. Add more hours (no storm) and check the **Predictions** page once the target hour arrives.

## Keeping it running every hour

The portal behaves like a live system if new hours are added on a schedule. In **Windows Task Scheduler**
create a task that runs every hour:

- Program: `C:\php\php.exe` (your PHP path)
- Arguments: `C:\path\to\flood-risk-system\web\cli\run_pipeline.php --catch-up`

Each run adds the missing hours, predicts, raises alerts and sends Telegram messages. `web/cli/dispatch_alerts.php` only
raises alerts and sends pending messages.

## Sending real Telegram alerts

Create a bot with **@BotFather**, then set `[telegram] enabled = 1` and `bot_token` in `config/app.ini`. Each user
presses **Start** on the bot and enters their numeric Chat ID on the Account page. Use **Send Test Telegram Alert**
on the Alerts page to check. Failed messages are retried up to 3 times.

## Power BI

Follow [`powerbi/POWERBI_GUIDE.md`](powerbi/POWERBI_GUIDE.md): connect to `FloodRiskDB`, import the `vw_bi_*`
views, paste the DAX from `powerbi/measures.dax`, build the five pages, then publish and put the embed URL in
`[powerbi] embed_url` to show it on the Risk dashboard.

---

## How the machine learning works

**Target.** For each station and hour, the JPS status the river will have **6 hours later**.

**Features (19).** Water level scaled to the station's own range (so one model covers rivers whose Danger level
is 1.8 m and rivers where it is 33 m), distance below Warning and Danger, current status, level 1/3/6 hours ago,
rise over 1/3/6 hours, rainfall over 1/3/6/12/24/72 hours, month (as a cycle) and a Northeast monsoon flag.

**Evaluation.** Chronological split: the models train on the older data and are tested on the most recent
365 days, which they never see, so the test contains a full monsoon season. The 6 hours before the cut are
dropped to stop leakage. Metrics: accuracy, macro precision/recall/F1, per-level scores, confusion matrix and
**Warning+ recall** (share of hours really at Warning or Danger that the model flagged), because a missed
flood costs more than a false alarm. Class weighting compensates for Danger being rare.

**Results from the build** (seed 42, 175,200 readings, test set 87,600 rows):

| Model | Accuracy | Macro F1 | Warning+ recall | Recall per level (N / A / W / D) | Train time |
|---|---|---|---|---|---|
| Random Forest | 0.964 | 0.813 | 0.850 | 0.99 / 0.80 / 0.76 / 0.66 | ~22 s |
| Logistic Regression | 0.922 | 0.722 | 0.901 | 0.94 / 0.81 / 0.69 / 0.82 | ~6 s |
| XGBoost | 0.953 | 0.784 | 0.832 | 0.97 / 0.83 / 0.69 / 0.72 | ~11 s |

Random Forest is the most accurate overall; Logistic Regression catches more Danger hours but raises more false
alarms. That trade-off is worth discussing in your results chapter. Your numbers will differ slightly with a
different seed or date. These figures show the method works on synthetic data; they do not claim real-world accuracy.

## How the synthetic data is made

- **Rain:** an hourly wet/dry Markov chain per climate region (east coast, west coast, south). Monthly totals
  follow an approximate climatology with the Northeast monsoon peak in November to January, afternoon storms on
  the west coast, and multi-day monsoon surges. Stations in a region share storms but vary locally.
- **River response:** soil moisture sets how much rain runs off; three linear reservoirs delay and smooth the
  flow, so rivers peak hours after the rain (this is what makes a 6-hour forecast possible).
- **Level:** a seasonal base level plus a curve calibrated per station so each spends a realistic share of hours
  at Alert, Warning and Danger against its own thresholds. Levels above Danger are damped (floodplain spreading).
- **Validation:** spikes, gaps and impossible rainfall are injected, then detected and repaired; the counts are
  stored with each batch (Admin > Synthetic data).

Build test: annual rain 2,400 to 3,500 mm per station; overall 90.6% Normal, 7.0% Alert, 1.8% Warning,
0.6% Danger.

## Station thresholds

The 10 stations are real JPS telemetry stations. Some threshold values were taken from levels reported from
Public InfoBanjir in news coverage; the others are **estimates** so the system runs out of the box. The
`ThresholdSource` column says which, and the Stations page warns about them.

Before your final submission, replace them with the official values from the JPS dataset
**"Aras-aras amaran di stesen aras air seluruh Malaysia"** (archive.data.gov.my):

1. Edit `python/data/stations.csv` (same columns), then run `python import_stations.py`
   (or edit each station in **Admin > Stations**). Existing readings are re-labelled automatically.
2. Regenerate the data (`generate_data.py --replace`) so the levels are calibrated to the new thresholds,
   then retrain. Station coordinates are approximate and only used for the map.

## Testing the Python part without SQL Server

Every Python script accepts `--offline`, which reads and writes CSV files in `python/data` instead of the
database:

```bat
python generate_data.py --days 730 --seed 42 --replace --offline
python train_model.py --offline
python predict.py --offline
python generate_data.py --append-hours 3 --storm SGR-TSM --offline
python predict.py --offline
```

---

## Mapping to the proposal

| Proposal requirement | Where it is |
|---|---|
| Synthetic dataset (≥ 50,000 hourly records, ~10 stations, JPS thresholds, monsoon seasonality, labelled synthetic) | `python/generate_data.py`, `dbo.Readings.IsSynthetic`, `dbo.DataBatches` |
| Data validation and cleaning | `validate()` in `generate_data.py`, batch validation summary |
| ML model predicting JPS level 6 hours ahead | `python/features.py`, `python/train_model.py`, `python/predict.py` |
| Random Forest vs Logistic Regression and XGBoost; accuracy, precision, recall, F1 | `train_model.py`, `dbo.ModelRuns`, `dbo.ModelClassMetrics`, `dbo.ModelConfusion`, Admin > Models |
| Store data and results in SQL Server | `database/01_schema.sql` |
| BI dashboard | `powerbi/`, `vw_bi_*` views, Risk dashboard page |
| Alerts by Telegram and in the portal for Warning/Danger | `dbo.sp_GenerateAlerts`, `web/src/AlertService.php`, `web/src/TelegramService.php`, Notifications page |
| Notifications logged | `dbo.Notifications`, `dbo.SystemLogs`, Admin > Alerts & Telegram Bot |
| Admin: users, stations/thresholds, data generation, retraining, logs, reports | `web/public/admin/*`, `reports.php` |
| Authority: full dashboard, priority alerts | `web/public/authority/*`, priority notifications |
| Public: register, subscribe, view, Telegram alerts | `register.php`, `user/*`, `station.php` |
| Security | password hashing (bcrypt), CSRF tokens, role checks on every page, prepared statements, login throttling, audit log |

## Troubleshooting

| Problem | Fix |
|---|---|
| "The pdo_sqlsrv PHP extension is not loaded" | Copy the matching DLL into `php\ext`, add the `extension=` line, restart the server. `php -v` tells you TS/NTS and the version. |
| "SSL Provider: The certificate chain was issued by an authority that is not trusted" | Keep `trust_server_certificate = 1` in `config/app.ini`. |
| "Login failed for user 'flood_app'" | Enable SQL Server authentication mode and restart the service, or leave `username` empty for Windows authentication. |
| pyodbc "Data source name not found" (IM002) | Install ODBC Driver 18, or set `odbc_driver` to the driver you have (e.g. "ODBC Driver 17 for SQL Server"). |
| Admin buttons say Python failed | Set `[python] executable` to the full path of the virtual environment's `python.exe`. The output panel shows the error. |
| "Readings already exist" | Full generation needs `--replace` (it deletes readings, predictions and alerts). |
| Charts show, map is grey | The map tiles need an internet connection; everything else works offline. |
| Long tasks time out under Apache | Run the Python commands from the command line instead, or raise Apache's `Timeout`. |
| A dashboard shows "Maximum execution time of 120 seconds exceeded" in `Database.php` | SQL Server is short of memory (the query waits on `RESOURCE_SEMAPHORE`). Close other large apps and reload. SQL Server's `min server memory` is set to 1024 MB so it keeps enough once warmed up; to undo, run `sqlcmd -S localhost -E -Q "EXEC sp_configure 'show advanced options',1; RECONFIGURE; EXEC sp_configure 'min server memory (MB)',0; RECONFIGURE; EXEC sp_configure 'show advanced options',0; RECONFIGURE;"`. |

## Known limitations

- No live JPS feed: Public InfoBanjir has no public API, so the system runs on synthetic data. The design keeps
  ingestion separate (`dbo.Readings` + `predict.py`), so a real feed could replace the generator later.
- Results show that the method works on realistic synthetic data; they are not a claim of real-world accuracy.
- Telegram alerts need a bot token and internet access; SMS is out of scope.
- Single server, intended for demonstration rather than production load.
