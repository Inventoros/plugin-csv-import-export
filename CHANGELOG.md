# Changelog

All notable changes to this plugin are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the plugin uses [semantic versioning](https://semver.org/).

## [Unreleased]

### Added

- Upload tab-separated .tsv files directly from the file picker.

- CSV imports recognise Excel separator directives for comma, tab, pipe and semicolon files.

- The supplier cost currency field has a label in all 14 interface languages.

- Supplier price lists include the cost currency on compatible versions of Inventoros. The optional column works in CSV and XLSX imports and exports.

### Fixed

- An amount such as 0,500 is a row error. It was read as 500.

- Supplier price imports follow the product form limits for lead time (3,650 days) and minimum order quantity (1,000,000 units).

- A scheduled export reports a failed delivery when a storage disk returns false without throwing an exception.

- A file cannot update an existing customer or supplier twice by alternating between its code and its email address or name.

- Dry runs catch non-finite amounts and values that exceed the customer credit limit or supplier cost column after rounding.

- Invalid grouping such as 4,25 now produces a row error instead of importing 425.

- CSV imports detect the separator on the first nonblank line.

- Dry runs flag whole numbers outside the supported database range before an import can fail or truncate them.

- Daily and weekly exports return to the selected local time after the spring clock change.

- A UTF-8 byte-order mark before a quoted first header no longer splits that column at embedded separators.

- Templates prefer an exact header match and leave duplicate or ambiguous columns for manual mapping.

- Import mappings no longer silently round fractional column positions or accept scientific notation.

- Saved mappings now distinguish non-Latin column names when the next file has its columns in a different order.

### Changed

- The price list test gives its existing supplier link a cost currency, as current Inventoros versions do.

## [1.0.2] - 2026-10-07

### Fixed

- Imports and exports started by a user who belongs to the organization through a membership rather than as their home organization no longer fail with "no longer a member"; the run works in its own organization with the role the user holds there. Users who are not members are still refused.

## [1.0.1] - 2026-10-05

### Changed

- Route names are now `plg.csv-import-export.*` and every page, action and download sits under `/p/csv-import-export/` (the hub moves from `/csv-import-export` to `/p/csv-import-export`). Newer cores reserve unprefixed URIs for the application and refuse plugins that use them; update bookmarks after upgrading.
- The sidebar item is translated in all 14 languages on cores that translate plugin menu items.

### Fixed

- CI installs the core's dependencies before placing the plugin in `plugins/`, so composer no longer warns about the plugin's classes.

## [1.0.0] - 2026-10-05

### Added

- Import and export of suppliers, customers, locations and bins, stock levels per location, and supplier price lists (product to supplier links), in CSV and XLSX.
- Column mapping with automatic suggestions from the file's headers and example values, plus reusable mapping templates saved per organization.
- Dry-run validation of every row before anything is written, with counts of what would be created, updated or left unchanged and a downloadable row-level error report.
- Stock levels imported as audited stock adjustments through the core ApprovalService: counted quantities (recount) or signed changes, held for approval when the organization requires it, with warehouse access checked on every row.
- Price lists synced through the core ProductService, keeping the supplier price history and the primary-supplier rule.
- Background processing with live progress and a run history. Each row commits with the run's cursor, so a retried import resumes without applying a row twice.
- Scheduled exports, daily or weekly in the organization's timezone, emailed through the organization's mail settings or written to a filesystem disk.
- Formula-injection safety: exports neutralise risky cells in CSV and XLSX, imports never store a formula, XLSX formulas are never calculated.
- Four permissions (import, export, manage templates, schedule exports) with Import Data and Export Data fallbacks for older cores; core record permissions still apply per entity.
- `csv-import-export:run-schedules` (every five minutes) and `csv-import-export:prune` (daily) commands.
- Translations in the 14 languages Inventoros ships.
- Clean uninstall: drops only the `plg_csv_import_export_*` tables, deletes the plugin's files and removes its permissions. Imported records stay.
