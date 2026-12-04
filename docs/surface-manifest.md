# Google driver surface — GA4 correctness and GSC search types

## GA4 correctness increment (2026-10-30)

GA4 now publishes query contract v1: costs unsupported, daily matrix isolation,
same-grain session-weighted rates, explicitly non-unique reported user sums, virtual
source/medium and currency guards. Requires the corresponding tenant contract
executor. Source ingestion selects supported key-event names from property metadata,
checks metric/dimension compatibility, retains quality metadata and propagates failed
matrix requests. Cache grain and default conversions identity remain stable.
See the tenant's `docs/ga4-correctness-rollout.md` for deployment/history requirements.
Google Ads and Business Profile behavior is unchanged by this increment.

## GSC search types

| GSC surface | Status |
|---|---|
| Hierarchy | Site / channeled account → page; query, country and device associations where supported |
| Web, Image, Video, News tab | Daily clicks, impressions, CTR and position; independent query/country/page/device reconciliation and separate appearance pass |
| Discover, Google News | Daily page/country clicks, impressions and CTR; no query, device or position is fabricated |
| Search type | Stored as `search_type` dimension; part of dimensions hash and config identity |
| Settings | `search_types` defaults to `['web']`; an explicit list can enable additional types (`image`, `video`, `news`, `discover`, `googleNews`) |
| Aggregation | Existing requests default to Web via driver profile defaults; explicit `dimensions.search_type` filters select other types |
| Historical ingestion | Existing seven-day processing windows; sequential daily/type calls; empty search-type baseline short-circuits reconciliation fan-out |
| Synthetic mode | Search-result types only, isolated per type; disabled mode retrieves full cube plus appearance, without adding a second totals dataset |
| Failures and cancellation | Checked between days/types/passes/retries; failed windows propagate to scheduler rather than reporting complete success |

`news` means the Google Search News tab; `googleNews` means the Google News site/app. These are separate source datasets.

## Tenant rollout

Release the Google driver and deploy it with the tenant upgrade routine `1.18.2 → 1.18.3`. The routine labels existing untyped GSC configurations as Web, recomputes their canonical signatures, and updates both metric dimension hashes and channeled metric dimension-set links. It preserves already typed and other-channel records. Signature collisions are reconciled with the established recalculation policy: retain the oldest config ID, overlapping observations from newer configs, unique historical dates, and channel links. Duplicate observations are never summed. Unexpected write errors still roll back the transaction.

Stop sync workers for the database migration and take the normal pre-upgrade backup. The routine also locks metric tables against concurrent writers; that PostgreSQL lock is not exercised by the SQLite regression suite. Downgrade requires restoring the backup because dropping type identities after additional ingestion would merge distinct datasets.

New scheduled windows fetch all enabled types. To populate **older dates** for the newly supported types, replay the configured GSC history range. The existing `app:nuclear-resync --channel=google_search_console` command can reschedule that channel without deleting its cached metrics: **do not pass `--wipe-metrics`**. It replaces that channel's pending jobs, so run it during rollout with workers stopped, then resume workers. No tenant or source requests are run by the automated regression tests.

No source data is reconstructed beyond Google's retention/availability limits. Discover/Google News are ingested at date/page/country granularity without synthetic reconciliation or appearance expansion in this release. URL-derived fields and new UI selectors are outside this update.


## GA4 expansion (working tree, 2026-10-30)

`Analytics/GoogleAnalyticsCatalog` v2 projects property metadata and compiles frozen
reports. Nine dimensions including date, ten metrics, bounded windows/rows and
property/timezone/currency/authorization context are mandatory. Custom sums, counts
and averages are distinct definitions. Metadata availability is not cached coverage.

| Surface | Implementation |
|---|---|
| Engagement | Optional engagement_matrix: sessions, engaged sessions, engagement seconds, session-weighted engagement rate |
| Ecommerce | Optional ecommerce_matrix: purchases, transactions, net/gross purchase revenue, refunds |
| Products | Optional product_matrix: item views, cart additions, purchases, net/gross item revenue and item refunds; transaction measures excluded |
| Custom definitions | Registered property dimensions and metrics in explicit bounded source reports, frozen metadata, no arbitrary automatic subset fan-out |
| Window users | Single source window response, separate cache, daily rollup forbidden |
| Cohorts | Dedicated firstSessionDate/cohortSpec with cohort measures and bounded follow-up |
| Funnels | Dedicated SDK alpha endpoint; explicit enable_funnel_reports=false default and source validation gate |
| Warehouse | Separate connector required; no reconstruction from independent aggregated reports |

New daily scopes preserve raw API dimensions and recipe_revision=1. Legacy five
recipes/default grains remain unchanged. The generic query contract opts into bounded
calendar/trailing weighted reducers; dimensions from unrelated grains are rejected.
Source-response execution rejects partial/oversized rows and changed timezone/currency.
The tenant background queue enforces budgets; ordinary widgets never call Google.

Update tenant and Facade together with published driver/SDK dependencies. Enable the
additional_recipes selections and backfill only new scopes as needed. Existing bad
historical metric identities still require an audited reconciliation or selective
wipe/resync; these new definitions cannot repair them. Offline tests do not substitute
for source parity, production quota or PostgreSQL volume acceptance.

## Google Ads PMax & Breakdowns Expansion (2026-12-03)

Google Ads now supports 7 isolated breakdown passes tagged with `report_pass` in their
dimension set, ensuring distinct `dimension_sets.hash` and `metric_configs.config_signature`
identities and zero double counting against base totals:

| Breakdown pass | Config toggle (default) | GAQL resource | Metrics / notes |
|---|---|---|---|
| `pmax_network` | `pmax_network_metrics` (`true`) | `campaign` + `segments.ad_network_type` | Base metrics + `device` + `campaignType` |
| `pmax_placement` | `pmax_placement_metrics` (`true`) | `performance_max_placement_view` | `impressions` only (`ADS-06`, `ADS-09`) |
| `hourly` | `hourly_metrics` (`false`, opt-in) | `campaign` + `segments.hour` (`0..23`) | Base metrics, integer hour `0..23` |
| `conversion_action` | `conversion_action_metrics` (`true`) | `campaign` + `segments.conversion_action_*` | `conversions`, `conversion_value` only (`ADS-05`) |
| `geographic` | `geographic_metrics` (`false`, opt-in) | `geographic_view` + `geo_target_constant` | Country guaranteed; `state`/`city` opt-in via `geographic_include_region` / `geographic_include_city` (`ADS-10`) |
| `pmax_search_insight` | `pmax_search_insight` (`false`, opt-in) | `campaign_search_term_insight` | `clicks`, `impressions`, `conversions`, `conversion_value` (no `spend`, `ADS-07`); queried per PMax `campaign_id` and day-by-day without `segments.date` in `SELECT` per v26 rules |
| `pmax_asset` | `pmax_asset` (`false`, opt-in) | `asset_group_asset` | Entity sync once per account (`asset_group:{id}`); daily metrics via `getAssetGroupAssetMetrics()`. Persisted/groupable dimensions: `dimensions.asset_field_type`, `channeledAdGroup` (exposed as `adGroup` in HTTP/MCP `groupBy`); `performance_label` removed in v26 |

Additional base metrics: `phone_calls`, `phone_impressions` (additive `SUM`), and
`search_impression_share`, `search_budget_lost_impression_share`, `search_rank_lost_impression_share`
(non-additive `provider_grain_only`, `ADS-08`).

Rollout order: `anibalealvarezs/google-api` → `anibalealvarezs/google-hub-driver` → `apis-hub` → `apis-hub-facade`.
Historical backfill for new Google Ads passes does not require `--wipe-metrics`, but must be
validated live on Google Ads API v26 before scaling opt-in high-cardinality passes.
