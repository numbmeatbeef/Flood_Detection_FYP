# Power BI dashboard guide

The database exposes ready-made views (`vw_bi_*`) so the report needs no SQL. Build the report in
**Power BI Desktop** (free, Windows) and save it as `powerbi/FloodRiskDashboard.pbix`.

## 1. Connect to SQL Server

1. Generate the data, train the models and run a 30-day backfill first (see the main README), so every page has something to show.
2. Power BI Desktop: **Home > Get data > SQL Server**.
3. Server: the same value as `server` in `config/app.ini` (for example `localhost\SQLEXPRESS`). Database: `FloodRiskDB`. Data connectivity mode: **Import**.
4. Credentials: **Windows** if you use Windows authentication, otherwise **Database** with the `flood_app` login.
   If you see a certificate error, tick "Encrypt connections" off in the connection dialog, or install a trusted certificate.
5. In the navigator tick these views and click **Load**:

| View | One row per | Used for |
|---|---|---|
| `vw_bi_Stations` | station | map, slicers, thresholds |
| `vw_bi_RiskLevels` | status level | legend, colours, Malay names |
| `vw_bi_DailyStation` | station per day | almost every chart (fast) |
| `vw_bi_Readings` | station per hour | optional drill-down (about 175,000 rows) |
| `vw_bi_Predictions` | prediction | predicted vs actual |
| `vw_bi_ModelRuns` | trained model | model comparison |
| `vw_bi_ModelClassMetrics` | model per level | precision/recall per level |
| `vw_bi_ModelConfusion` | model per actual/predicted pair | confusion matrix |
| `vw_bi_FeatureImportance` | model per feature | feature importance |
| `vw_bi_Alerts` | alert | alert and email statistics |

## 2. Date table and measures

Open `measures.dax` in this folder. Create the **Date** table first (Modeling > New table), mark it as the date
table, set **Month** to sort by **Month Number**, then add each measure (Modeling > New measure).
Put the measures in a display folder or an empty "Measures" table to keep the field list tidy.

## 3. Relationships (Model view)

All one-to-many, single direction, from the first table to the second:

| From (one) | To (many) |
|---|---|
| `vw_bi_Stations[StationID]` | `vw_bi_DailyStation[StationID]`, `vw_bi_Readings[StationID]`, `vw_bi_Predictions[StationID]`, `vw_bi_Alerts[StationID]` |
| `Date[Date]` | `vw_bi_DailyStation[ReadingDate]`, `vw_bi_Readings[ReadingDate]`, `vw_bi_Predictions[TargetDate]`, `vw_bi_Alerts[AlertDate]` |
| `vw_bi_ModelRuns[ModelRunID]` | `vw_bi_ModelClassMetrics[ModelRunID]`, `vw_bi_ModelConfusion[ModelRunID]`, `vw_bi_FeatureImportance[ModelRunID]`, `vw_bi_Predictions[ModelRunID]` |
| `vw_bi_RiskLevels[RiskLevelID]` | `vw_bi_Readings[RiskLevel]`, `vw_bi_Alerts[RiskLevel]` |

Delete any relationship Power BI created automatically that is not in this table.

## 4. Report pages

Use the same status colours as the portal everywhere: Normal `#2E7D4F`, Alert `#E3B505`, Warning `#E06C00`,
Danger `#C62828`. Add a text box on every page: "Synthetic data calibrated to JPS thresholds".

**Page 1, Overview**
- Slicers: Date (between), `vw_bi_Stations[State]`.
- Cards: `Hours Warning or Danger`, `Days at Danger`, `Alerts`, `Active Model High-Risk Recall`.
- Map (or Azure Map) with `Latitude`/`Longitude` from `vw_bi_Stations`, size `Hours Warning or Danger`, bubble colour by `Status Colour` (Format > Bubbles > fx > Field value).
- Table: StationName, River, `Worst Status` (background colour from `Status Colour`), `Peak Level vs Danger` as a percentage, `Total Rain (mm)`, `Alerts`.

**Page 2, Rainfall and river levels**
- Line chart: `Date[Date]` on the axis, `Peak Level vs Danger` as the value, StationName as the legend (filter to 3 to 5 stations). Add a constant line at 1 labelled "Danger".
- Column chart: `Total Rain (mm)` by `Date[Date]`.
- Stacked column: `Hours Alert`, `Hours Warning`, `Hours Danger` by `Date[Year Month]`.

**Page 3, Monsoon seasons**
- Clustered column: `Average Monthly Rain per Station (mm)` by `Date[Month]` with `vw_bi_Stations[Region]` as legend.
- Matrix heat map: rows StationName, columns `Date[Month]`, value `Hours Warning or Danger`, background colour scale white to `#C62828`.
- Donut: `Hours Warning or Danger` by `Date[Season]`.

**Page 4, Model performance**
- Slicer: `vw_bi_ModelRuns[SessionTag]` (single select, latest session).
- Clustered bar: `Accuracy`, `F1Macro`, `HighRiskRecall`, `HighRiskPrecision` by `Algorithm` (drag the columns from `vw_bi_ModelRuns`, set summarisation to Maximum).
- Table: `vw_bi_ModelClassMetrics` LevelName, Algorithm, PrecisionScore, RecallScore, F1Score, Support.
- Confusion matrix: matrix visual, slicer on `vw_bi_ModelConfusion[Algorithm]`, rows `ActualName`, columns `PredictedName`, values `Confusion Count`, background colour scale on `Confusion Row %`. Sort rows and columns by `ActualLevel`/`PredictedLevel`.
- Bar chart: `Feature Importance` by `FeatureName`, sorted descending, filtered to one algorithm.
- Cards for the live track record: `Prediction Accuracy`, `Live High-Risk Recall`, `Missed Warning or Danger`, `False Alarms`.

**Page 5, Alerts and notifications**
- Column chart: `Alerts` by `Date[Date]` with `vw_bi_Alerts[LevelName]` as legend.
- Bar chart: `Alerts` by StationName.
- Cards: `People Notified`, `Emails Delivered`, `Email Delivery Rate`.

## 5. Refresh

Desktop: **Home > Refresh** after the portal adds new hours. In the Power BI service, scheduled refresh of a
local SQL Server needs the **on-premises data gateway (personal mode)** installed on the same PC.

## 6. Show the report inside the portal

1. **Publish** to the Power BI service (sign in with your university Microsoft account).
2. In the service open the report, then **File > Embed report**:
   - **Website or portal** gives a secure link; viewers sign in with an account that has access. Best choice if your tenant allows it.
   - **Publish to web (public)** works without sign-in but your university may have disabled it. Only use it because the data is synthetic.
3. Copy the `src` URL of the iframe code and paste it into `config/app.ini`:

```ini
[powerbi]
embed_url = "https://app.powerbi.com/reportEmbed?reportId=...&autoAuth=true&ctid=..."
```

The Risk dashboard page in the portal then shows the report above its own charts. If embedding is not possible,
keep the .pbix file and screenshots for your report; the portal dashboard still works on its own.
