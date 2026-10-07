# CSV Import/Export for Inventoros

Move your inventory records in and out with CSV.

Move more of your business records through CSV. Import and export suppliers, customers, locations, stock levels and price lists in bulk, extending the data workflows available in core Inventoros.

Save column mappings as templates for repeat jobs. Run a dry-run validation before importing, and schedule exports when you need a regular copy of your records.

An Inventoros Official plugin. Free and open source (AGPL-3.0-or-later).

![The CSV Import/Export hub with its run history](docs/screenshots/history.png)

## Contents

- [Features](#features)
- [Screenshots](#screenshots)
- [Install](#install)
- [Configuration](#configuration)
- [Permissions](#permissions)
- [Compatibility](#compatibility)
- [FAQ](#faq)
- [Develop and test](#develop-and-test)
- [License](#license)

## Features

- **Suppliers and customers**: bulk create and update, matched by code (or by name for suppliers, email for customers).
- **Locations and bins**: aisle, shelf, bin and capacity, placed in warehouses by warehouse code.
- **Stock levels per location**: counted quantities (or signed changes) become audited stock adjustments through the core adjustment service. Approval rules and warehouse access apply to every row.
- **Supplier price lists**: product to supplier links with supplier SKU, cost, lead time, minimum order quantity and primary supplier. Cost changes land in the supplier price history.
- **Reusable column-mapping templates**: saved per organization, applied by header name in any column order.
- **Dry-run validation**: every row is checked before anything is written, with a row-level error report you can download.
- **Large files run in the background**: CSV and XLSX up to 20 MB and 100,000 rows, with live progress and a run history.
- **Scheduled exports**: daily or weekly, emailed through your organization's mail settings or written to a storage disk.
- **CSV and XLSX** both ways. Exports neutralise spreadsheet formulas, and imports never store one.

Products, orders and users are imported and exported by core Inventoros (**Import / Export** in the sidebar); this plugin covers the records core does not.

## Screenshots

| Map columns | Check results |
|-------------|---------------|
| ![Mapping file columns to fields](docs/screenshots/mapping.png) | ![Dry-run results with a row error](docs/screenshots/stock-dry-run.png) |

| Import results | Scheduled exports |
|----------------|-------------------|
| ![Stock level import results](docs/screenshots/stock-results.png) | ![Scheduled exports](docs/screenshots/schedules.png) |

More in [docs/screenshots](docs/screenshots).

## Install

From a release: download `csv-import-export-X.Y.Z.zip` from the [releases](https://github.com/Inventoros/plugin-csv-import-export/releases), upload it in **Plugins**, then activate it. Or install it from **Plugins > Marketplace**.

From source:

```bash
cd ui && npm ci && npm run build && cd ..
cp -r . /path/to/inventoros/plugins/csv-import-export   # the folder name is the slug
php artisan plugin:activate csv-import-export            # from the Inventoros root
```

Activation creates the plugin's tables (`plg_csv_import_export_*`). Deactivation keeps them. Deleting the plugin drops them, deletes its files and removes its permissions; the records it imported stay in Inventoros.

Imports, exports and scheduled exports run on the queue, and schedules run from the Inventoros scheduler (cron on cPanel, the scheduler container in Docker). With `QUEUE_CONNECTION=sync` everything runs immediately in the request.

## Configuration

There are no settings to fill in. See [docs/guide.md](docs/guide.md) for the file formats, matching rules, stock level modes, templates and scheduled exports.

The plugin's pages are at `/p/csv-import-export` (mapping templates at `/p/csv-import-export/templates`, scheduled exports at `/p/csv-import-export/schedules`), and its sidebar item is **CSV Import/Export**.

- **Scheduled exports by email** use the organization's email settings (**Settings > Email**), or the server's mail configuration when none is set. Files over 10 MB are not attached; the email links to the run history instead.
- **Scheduled exports to storage** can use any disk in `config/filesystems.php` except `public` (S3, SFTP and so on, configured by the server administrator).
- Files (uploads, working copies, exports) are kept on the private `local` disk under `plg-csv-import-export/` and deleted after 30 days by `csv-import-export:prune`, which runs daily at 03:40. Run history is kept.

## Permissions

| Permission | Lets a user | Fallback on cores without plugin permissions |
|------------|-------------|----------------------------------------------|
| Import CSV and XLSX files (`csv-import-export.import`) | Upload, check and import files | Import Data |
| Export CSV and XLSX files (`csv-import-export.export`) | Export and download files | Export Data |
| Manage import mapping templates (`csv-import-export.manage_templates`) | Save, edit and delete templates | Import Data |
| Schedule exports (`csv-import-export.schedule_exports`) | Create and run scheduled exports | Export Data |

Admins hold all four. The plugin permission alone is never enough: each record type also needs its core permissions (for example Create Suppliers to create one, Edit Suppliers to change one, View Suppliers to export them, Manage Stock to import stock levels, Manage Locations for locations, Edit Products for price lists). Users limited to some warehouses only import into and export from those warehouses.

## Compatibility

- On cores with organization memberships (Inventoros#257) members who joined from another organization are included; older cores use the home organization only.
- Inventoros 2.0.0 or newer, PHP 8.4 or newer. Tested on SQLite, MySQL 8 and PostgreSQL 16.
- Uses the plugin SDK extensions from Inventoros core PR #250 (`register_permission()`, the shared form, table and dialog components, plugin translations). On a core without them the plugin still installs: its permissions fall back to Import Data and Export Data, and its pages use native form controls styled with the design tokens.
- Uses these core services, never direct writes: `ApprovalService::submitStockAdjustment()` (stock adjustments and approvals), `WarehouseAccessService`, `ProductService::syncSuppliers()`, `OrganizationMailer`.
- Translated into the 14 languages Inventoros ships, including the sidebar item on cores that translate plugin menu items (`label_key`).
- Routes follow the plugin route namespace: names `plg.csv-import-export.*`, pages and actions under `/p/csv-import-export/`. Version 1.0.0 used `/csv-import-export/...`, which newer cores reserve for the application; update any bookmarks after upgrading.

## FAQ

**Does a stock level import overwrite my stock?** No. It books the difference as a stock adjustment, the same way the Stock Adjustments form does, so every change is in the adjustment ledger with you as its author. If your organization requires approval for adjustments, the rows wait in Approvals and stock changes once they are approved.

**What happens if I import the same file twice?** For counted stock levels nothing changes the second time (the difference is zero). Suppliers, customers, locations and price links are matched and updated, not duplicated.

**What if the worker stops halfway through an import?** Each row is imported in its own transaction together with the run's progress, so a retried import carries on from the next row and never applies a row twice.

**Do blank cells erase data?** No. Only cells with a value are written. Leave a column unmapped to ignore it entirely.

**Why are some exported cells prefixed with an apostrophe?** A cell starting with `=`, `+`, `-` or `@` could run as a formula when the file is opened in a spreadsheet. The apostrophe makes it plain text. Importing the file again restores the value.

**Can I import batch or serial tracked products?** Not with stock levels: count those with a stock audit so their batches and serials stay right.

## Develop and test

The tests run inside a real Inventoros:

```bash
git clone https://github.com/Inventoros/Inventoros.git && cd Inventoros
composer install && cp .env.example .env && php artisan key:generate
git clone https://github.com/Inventoros/plugin-csv-import-export.git plugins/csv-import-export
(cd plugins/csv-import-export/ui && npm ci && npm run build)
vendor/bin/phpunit -c plugins/csv-import-export/phpunit.xml
```

CI runs the suite on SQLite, PostgreSQL and MySQL, runs the core's plugin-system tests with the plugin installed, then installs, activates, deactivates and deletes the release ZIP through the core installer. See [CONTRIBUTING.md](CONTRIBUTING.md) and [docs/CONVENTIONS.md](docs/CONVENTIONS.md).

## License

AGPL-3.0-or-later. See [LICENSE](LICENSE).
