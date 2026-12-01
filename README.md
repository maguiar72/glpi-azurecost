# Azure Cost — GLPI plugin

Dashboard of Microsoft Azure spending inside GLPI, built on Azure Cost Management data:

- cost per day and per month, by service, subscription and resource group;
- month-over-month variation, trends and year-over-year comparison;
- top resources and cost by tag;
- link between Azure resources and GLPI assets, and a check of mandatory tags per resource;
- monthly budgets per subscription, with projection;
- prepaid commitments (for example Azure Prepayment credits): balance, burn rate and estimated exhaustion date;
- Azure Advisor cost recommendations and actual × amortized cost;
- costs of other clouds (AWS, Google Cloud, …) imported from FOCUS files, with provider and currency filters;
- coverage of the data collection, and CSV export.

Status: **0.7.0 — panel, collector with schedule, contract link and alerts.** Data is read from Azure by an automatic action of GLPI; it can
also come from an import or from the demonstration data set (see the console commands).

## Screenshots

The seven views of the panel, with the demonstration data set (all names and amounts are fictitious).

### Overview

![Overview view of the panel](docs/screenshots/1-overview.png)

### Breakdown

![Breakdown view of the panel](docs/screenshots/2-breakdown.png)

### Variation and trend

![Variation and trend view of the panel](docs/screenshots/3-variation.png)

### Resources and tags

![Resources and tags view of the panel](docs/screenshots/4-resources.png)

### Budget and commitments

![Budget and commitments view of the panel](docs/screenshots/5-budget.png)

### Savings

![Savings view of the panel](docs/screenshots/6-savings.png)

### Collection

![Collection view of the panel](docs/screenshots/7-collection.png)

## Requirements

GLPI 11.0 or 12.0 (tested on 11.0.12 and 12.0.2), PHP 8.2+. The import of a legacy database needs the PHP `sqlite3` extension
(present in the official GLPI image).

## Install

Copy the folder to `marketplace/azurecost` (or `plugins/azurecost`), then install and activate it in
*Setup > Plugins* or with `php bin/console plugin:install azurecost -u <user>` and `plugin:activate azurecost`.

The installation creates:

- two rights: **Cost panel** (read = see the panel, update = edit budgets and commitments) and
  **Plugin settings**;
- two profiles, named in the default language of the instance: **Azure Cost - Viewer** (read-only panel)
  and **Azure Cost - Administrator** (panel, budgets, commitments and settings). Profiles that can update
  the GLPI configuration receive both rights. Rights are adjusted on the *Azure Cost* tab of any profile.

## Collecting from Azure

1. In Microsoft Entra ID, register an application and create a client secret.
2. Give the application the **Reader** and **Cost Management Reader** roles on each subscription (or
   **Billing Reader** on the billing account).
3. In the plugin settings, fill in the tenant, the application (client) ID and the client secret. The secret
   is stored encrypted with the GLPI key and is never shown again; alternatively, provide it in the
   `AZURECOST_CLIENT_SECRET` environment variable (for example from a container secret), which takes precedence.
4. Click **Test connection and list subscriptions**. It uses the values typed in the form (even before saving),
   authenticates, lists the subscriptions and tells, for each one, whether the application can read costs.
   Tick the subscriptions to collect; with none ticked, every enabled subscription is collected, new ones included.
5. GLPI must reach `login.microsoftonline.com` and `management.azure.com`. Requests go through the HTTP client of
   GLPI: the proxy and its exclusions apply, redirections are not followed and, on GLPI 12, private networks
   are refused unless an administrator lists `GlpiPlugin\Azurecost\Cost` in
   `GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS` (`config/local_define.php`).

The automatic action **Collect** (external mode, every 5 minutes) does the work. A collection is a queue of
short steps; each execution works for a limited time (setting *Seconds of work per execution*) and the next
one resumes, so a slow or throttled cost API never holds the GLPI scheduler.

**Schedule.** A collection starts at each ticked hour of each ticked day of the week, in the chosen time zone
(the GLPI one by default). The collection can be **paused** (nothing runs until it is active again; a
collection in progress resumes where it stopped), **requested** at any time (*Collect now* or *Collect the
whole history* in the settings, *Update data* in the panel) and **canceled** while in progress. The settings
screen shows the current state and the next scheduled collection.

**Demonstration data.** Before the connection exists, the panel can be evaluated with fictitious data:
*Load demonstration data* in the settings (or the console command). A banner flags it in the panel, and the
first real collection discards it automatically. The first collection reads the configured months of history; the
daily ones re-read the last days, because Azure keeps adjusting recent costs. A subscription that fails does
not stop the others, and the *Collection* tab shows what happened to each one.

## Other clouds (FOCUS import)

The settings screen (or the console) imports cost and usage files in the
[FOCUS](https://focus.finops.org) format, CSV or CSV.GZ, as exported by AWS, Google Cloud and others.
Parquet is not read.

- Columns used: `ProviderName` (or `ServiceProviderName`), `ChargePeriodStart`, `BilledCost`,
  `BillingCurrency` and `ServiceName` (required); `EffectiveCost` (shown as amortized cost),
  `SubAccountId`/`SubAccountName` (or `BillingAccountId`/`BillingAccountName`), `ResourceId` and `Tags`
  (JSON object, or a list of `key`/`value`).
- **Each import replaces, per account, the months it contains**, so it can be repeated. A month split into
  several files must be imported with all of them at once. Any invalid row refuses the whole import.
- **Azure rows are refused**: Azure is collected from its API and would be counted twice.
- **Two steps**: the files are read and summarised first (rows, accounts, period, billed totals and the cost
  rows that would be replaced), and nothing is written until you confirm. The name and the real type of
  each file are checked.
- Large exports: use the console command (`--dry-run` shows the summary only); the upload is limited by the
  PHP settings of the server.
- Amounts are never converted. With more than one currency, the panel shows one at a time (filter
  *Currency*). Budgets and their alerts use the default currency. Commitments, Advisor, the collector and
  the collection coverage are Azure only. Subscriptions and accounts are told apart by name.

## GLPI contracts and alerts

- **Contracts**: a commitment can be linked to a GLPI contract. The contract gets an *Azure Cost* tab with the
  balance, burn rate and estimated exhaustion date; from that tab a commitment can be created with the name,
  dates and amount suggested by the contract, linked or unlinked.
- **Alerts**: after each collection the plugin checks budgets (exceeded or at risk), commitments (depleted
  or likely to run out before the end of the term) and collection problems. Each situation becomes one
  alert, shown on the *Collection* tab and sent through **GLPI notifications** (*Setup > Notifications*,
  "Azure Cost alert", e-mail template with `##azurecost.*##` tags). It is notified once, and again every
  *N* days while it persists (setting); it is closed when the situation ends. Default recipients: the GLPI
  administrator and the plugin administrator profile. Notifications must be enabled in GLPI.

## Costs by entity

In the settings, *Costs by entity* assigns each subscription (and each imported account) to a GLPI entity,
with or without its child entities. A user sees the costs of the subscriptions whose entity is among the entities
of their session, by the same rule as any GLPI item, in every view: panel, tabs, CSV export and notifications.

- Nothing changes until someone assigns an entity: a subscription without an assignment belongs to the root
  entity, recursively, which everyone sees.
- Budgets, prepaid commitments and the collection log are global: they are shown, and can be edited, only by
  users who see every subscription. The monthly target of a subscription follows its visibility.
- A resource linked to a GLPI asset is not listed in the tab of that asset for users who may not see its
  subscription.
- Automatic actions and the console have no user and see everything.

## Assets and mandatory tags

- **Assets**: computers, appliances, network equipment and database instances get an *Azure Cost* tab,
  where resources are linked or unlinked and their cost of the last 12 months is shown. In the panel, the
  top resources list shows the linked asset, or a one-click suggestion when exactly one asset has the same
  name as the resource. Linking requires the right to update the panel and the asset. A resource has one
  asset; an asset can have many resources. The tab shows costs to anyone with the panel right: costs are
  not separated by GLPI entity.
- **Mandatory tags**: with tag keys listed in the settings, *Resources and tags* shows how many resources
  (and how much cost) have all of them, and which keys each listed resource lacks. Keys are not case
  sensitive, an empty value counts as missing, and tags of the resource group are not inherited. The tags
  are read from the resources that exist now (the *Reader* role is enough).

## Plugin version

The top of the settings page shows the installed version and the latest release on GitHub. It asks GitHub
once every 12 hours and sends nothing but the request. This is the only outgoing call that an administrator
did not set up; turn it off with *Check for new versions on GitHub*, for example on servers without Internet
access. See also [CHANGELOG.md](CHANGELOG.md) and [SECURITY.md](SECURITY.md).

## Settings

*Setup > Plugins > Azure Cost* (or the gear in the panel). Nothing about a specific organisation is
hard-coded: panel title, organisation and tenant shown in the header, footer note, optional "back"
button, menu section, currency (empty = the currency with the largest total), sizes of every list and
chart, months used for trends and for the commitment burn rate, and the automatic refresh interval.
Amounts, dates and numbers follow the language of the logged-in user.

## Console commands

| Command | Purpose |
|---|---|
| `plugins:azurecost:demo [--months=14] [--currency=USD] [--force]` | Loads fictitious data to evaluate the panel (a banner flags it) |
| `plugins:azurecost:collect [--full] [--budget=120] [--until-done]` | Runs the collector by hand, or resumes the collection in progress |
| `plugins:azurecost:alerts` | Evaluates the alerts now and sends the notifications |
| `plugins:azurecost:import <consumo.db> [--with-settings]` | Imports the SQLite database of the stand-alone `azure-consumo` collector; replaces the collected data, keeps budgets and commitments unless forced |
| `plugins:azurecost:import-focus <files…>` | Imports FOCUS cost files of other clouds (see above) |
| `plugins:azurecost:selftest` | Checks the installation and exercises every query and screen inside a rolled-back transaction |

## Translations

Source strings are English; `locales/pt_BR.po` is complete. `python3 tools/i18n.py` extracts the
strings, updates every `.po` and compiles the `.mo` files (no gettext tools required).

## License

[MIT](LICENSE): free for anyone to use, copy, modify and distribute, including commercially. GLPI itself is
licensed under the GPL.
