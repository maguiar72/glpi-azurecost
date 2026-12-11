# Changelog

All notable changes to this plugin are listed here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the versions follow
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.7.2] - 2026-12-11

### Security
- Commitments: from the "Azure Cost" tab of a contract, a commitment tied to another contract can no longer be
  linked to this one or unlinked (a user who may edit one contract could change another contract's link).
- FOCUS import: a line is read up to 64 KiB and a file up to 2 GiB after decompression, so a crafted `.gz` cannot
  exhaust the memory of PHP.

## [0.7.1] - 2026-12-11

### Added
- Plugin logo (`azurecost.png`) for the GLPI plugins directory.
- `composer.json` and `.phpcs.xml`: `composer cs` checks the code against PSR-12 (the style of the GLPI core).
- GitHub workflow (`.github/workflows/tests.yml`): PSR-12 check, and install, class loading, self-test and clean
  uninstall on a clean GLPI 11.0.12 and 12.0.2 (`ci/ensaio-publico.sh`, which needs only Docker).

### Security
- Budgets: saving or deleting the budget of a subscription is refused when a subscription with the same name is hidden
  from the user by entity (budgets are keyed by name).
- The Azure client secret is declared under `Hooks::SECURED_CONFIGS`, so `glpi:security:changekey` re-encrypts it on a
  GLPI key rotation.

### Changed
- `homepage` in `setup.php` now points to the project page.
- Whitespace-only fixes reported by PSR-12 (no change in behaviour).
- `SECURITY.md`: vulnerabilities are reported privately through the GitHub Security tab (now enabled).

## [0.7.0] - 2026-12-01

### Added
- Costs by entity: each subscription or imported account can be assigned to a GLPI entity (settings, "Costs by
  entity"). A user sees the costs of the subscriptions whose entity is among their own; budgets, commitments and
  the collection log are shown only to users who see every subscription. Nothing changes until an entity is assigned.
- Settings: a "Plugin version" box shows the installed version and the latest release on GitHub. It reads
  the latest release once every 12 hours and sends nothing but the request; the check can be turned off
  in the settings.
- FOCUS import in two steps: the files are read and summarised first (rows, accounts, period, totals and
  the cost rows that would be replaced), and nothing is written until the import is confirmed. The
  console command has `--dry-run`.
- FOCUS import checks the name and the real type of each file.
- `CHANGELOG.md` and `SECURITY.md`.

### Changed
- Every query goes through the query builder of GLPI (`$DB->request()`, `insert()`, `update()`, `delete()`); the
  only SQL text left is in the installation. A check in the pipeline refuses new direct SQL.
- Requests to Azure go through the HTTP client of GLPI (the one of GLPI 12, or the Guzzle one of GLPI 11),
  so the proxy, its exclusions and the rules of the instance for private networks apply. An administrator
  can list `GlpiPlugin\Azurecost\Cost` in `GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS`.

## [0.6.1] - 2026-12-01

### Added
- Works on GLPI 11 (tested on 11.0.12) as well as GLPI 12.

### Security
- CSV export: names starting like a formula are exported as text.
- The name of a GLPI contract linked to a commitment is shown only to users who may read that contract.
- The collector does not follow redirections and sends the Azure token only to `management.azure.com`.
- The profile tab checks the right to read profiles.

### Fixed
- A tag, account or service named `null` is stored as text.

## [0.6.0] - 2026-12-01

### Added
- Import of costs of other clouds (AWS, Google Cloud and others) from FOCUS files, CSV or CSV.GZ.
- "Provider" and "Currency" filters in the panel.

## [0.5.0] - 2026-12-01

### Added
- Link between Azure resources and GLPI assets (computers, appliances, network equipment, database
  instances), with an "Azure Cost" tab on the asset.
- Mandatory tags: the panel shows which resources lack the tags listed in the settings.

## [0.4.0] and earlier

Collector with schedule, connection test, demonstration data, alerts through GLPI notifications,
budgets, prepaid commitments linked to GLPI contracts, Azure Advisor recommendations, actual and
amortized cost, accessibility fixes. See the releases on GitHub.
