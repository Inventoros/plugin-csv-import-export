# CSV Import/Export guide

How files are read, how rows are matched, and what each record type accepts.

## Contents

- [Files](#files)
- [The import flow](#the-import-flow)
- [Record types](#record-types)
- [Mapping templates](#mapping-templates)
- [Exports](#exports)
- [Scheduled exports](#scheduled-exports)
- [Background work and recovery](#background-work-and-recovery)

## Files

- CSV or XLSX, up to 20 MB and 100,000 data rows. The first row names the columns.
- An optional Excel separator directive (for example, sep=;) may appear on a line before the CSV header.
- Tab-separated files can be uploaded directly with the .tsv extension.
- The format is detected from the file's content, not its name.
- CSV: comma, semicolon, tab or pipe separated (detected from the header line), UTF-8 with or without a byte-order mark, or Windows-1252.
- XLSX: the first worksheet is read, values only. A formula cell imports the value Excel saved with it; formulas are never calculated.
- Blank rows are skipped. Line numbers in error reports count the header as line 1.

## The import flow

1. **Upload** (Import a file on the CSV Import/Export page). Columns are matched to fields automatically from their headers (field names and common aliases such as "Vendor name", "Postal code", "Qty"), or from a template you pick.
2. **Map columns.** Choose a column for each field, or leave it on "Not imported". Example values from the file are shown next to each field. Choose the import options and, optionally, save the mapping as a template.
3. **Check file** (dry run). Every row is parsed, matched and permission-checked. Nothing is written. You see how many rows would be created, updated or left unchanged, and the rows with errors.
4. **Import.** Rows with errors are skipped. Every other row is checked again against the current data and applied in its own transaction.

Rules that apply to every record type:

- Blank cells never erase a stored value. Only cells with a value are written.
- Use a period for decimals. Thousands may be grouped with commas or spaces, as in 1,234.50 or 1 234.50. A decimal comma will trigger a row error.
- A row that matches a record already earlier in the same file is refused, so a file cannot change a record twice.
- Text cells lose leading `=`, `+`, `-`, `@`, tab and carriage-return characters, so a formula is never stored. Phone-style values such as `+1 555 0100` keep their sign.
- Yes/no columns accept `yes/no`, `true/false`, `1/0`, `y/n`, `active/inactive`, `on/off`.
- Option **When a row matches an existing record**: create and update (default), create only (existing records are left as they are), or update only (rows with no match are refused).

## Record types

| Records | Matched by | Fields | Needs |
|---------|-----------|--------|-------|
| Suppliers | code, else name | code, name, contact_name, email, phone, address, city, state, zip_code, country, website, payment_terms, currency, notes, is_active | Create Suppliers to create, Edit Suppliers to update |
| Customers | code, else email | code, name, company_name, contact_name, email, phone, billing_* and shipping_* address fields, tax_id, payment_terms, credit_limit, currency, notes, is_active | Create Customers to create, Edit Customers to update |
| Locations and bins | code | code, name, warehouse_code, description, aisle, shelf, bin, capacity, is_active | Manage Locations, and access to the warehouse |
| Stock levels | SKU or barcode (product or variant) and location code | sku, location_code, quantity, reason, notes | Manage Stock, and access to the location's warehouse |
| Supplier price lists | product SKU and supplier code (or name) | sku, supplier_code, supplier_name, supplier_sku, cost_price, lead_time_days, minimum_order_quantity, is_primary, cost_currency (where supported) | Edit Products |

A code held by a deleted supplier or customer is reported rather than reused; restore the record or use another code. When several records share a name or email, add a code column to tell them apart.

### Stock levels

Stock is never written directly. Each changed row becomes a stock adjustment made by the core adjustment service, exactly like the Stock Adjustments form:

- **Counted quantities** (default): the file holds what you counted at each location. The difference from what is on hand there becomes a "recount" adjustment. A row that already matches changes nothing, so importing the same count twice is harmless.
- **Changes to add or remove**: the file holds signed changes (`5`, `+5`, `-2`), booked as "manual" adjustments. A change that would take a location below zero is refused.

Details:

- A blank location means the product's total, as in the core form. Users limited to some warehouses must give a location in one of them.
- A product that keeps stock per variant is counted by variant SKU, without a location (variant stock has no locations).
- Batch- and serial-tracked products are refused: count them with a stock audit so their batches and serials stay right.
- When your organization requires approval for stock adjustments, the rows are held as approval requests ("Held for approval") and stock changes once an approver approves them.
- The difference is measured when the row is imported, under the same row lock the core uses, so a sale between the dry run and the import is never overwritten.
- The adjustment reason is the row's `reason` or "CSV import #N"; its notes name the file and line.

### Supplier price lists

On versions of Inventoros that store currencies on supplier links, the optional `cost_currency` column accepts a three-letter code such as CAD. Exports include the stored currency. Leaving the cell blank preserves the existing currency. Changing only the currency keeps the numeric cost and records a price change, without converting the amount.

Each row creates or updates the link between a product and a supplier. The product's other supplier links are kept. A row with `is_primary` set to yes makes that supplier the product's primary supplier (there is always exactly one). Every changed cost is recorded in the product's supplier price history.

## Mapping templates

If several headers differ only in punctuation or case, an exact match wins. If several columns still match, select the column manually before you check the file.

A template stores which column header feeds which field, plus the import options. It applies to any file with the same headers, in any column order. Save one from the mapping step ("Save this mapping as a template") or create and edit them on **Mapping templates**. Templates belong to the organization and need the Manage import mapping templates permission.

## Exports

Choose the records and CSV or XLSX. The file is written in the background and downloaded from the run page. Exports contain only what the person exporting may see: their organization's records, and for locations and stock levels only the warehouses they have access to. A user limited to some warehouses can download only the location and stock exports they made themselves.

Export columns match the import fields, so an export can be edited and imported again. Stock level exports add `product_name` and `warehouse_code` for reference (ignored on import).

Cells starting with `=`, `+`, `-`, `@`, a tab or a carriage return are prefixed with an apostrophe so spreadsheets show them as text. Plain numbers such as `-12.50` are left alone.

## Scheduled exports

**Scheduled exports** runs an export daily or weekly at a time in the organization's timezone:

- **Email**: up to 10 recipients. The mail goes out through the organization's email settings (Settings > Email), or the server's mail configuration when none is set. Files up to 10 MB are attached; larger ones are linked to the run history.
- **File storage**: any filesystem disk configured on the server except `public` (for example S3 or SFTP disks). The path may use `{entity}`, `{date}`, `{time}`, `{format}`, `{schedule}` and `{run}`, and must be relative without `..`. Default: `inventoros-exports/{entity}-{date}.{format}`.

A schedule exports as the person who created or last changed it, with their permissions and warehouse access checked again on every run. If they lose access, the run is skipped and the schedule says why. **Run now** queues the export immediately.

The scheduler command `csv-import-export:run-schedules` runs every five minutes and claims each due schedule with a single conditional update, so overlapping scheduler runs or several servers never send the same export twice.

## Background work and recovery

- Checking, importing and exporting run on the queue, one job per run, unique per run, with a lock so two workers never handle the same run.
- Each imported row commits in the same transaction as the run's progress. If a worker stops, the retried job carries on after the last committed row.
- A run whose owner loses permission, or whose file is unreadable, fails at once with a plain message. Other failures are retried twice, then the run is marked failed; details go to the server log only.
- `csv-import-export:prune` deletes files and row errors of runs older than 30 days (daily at 03:40; `--days` to change). Run history and counts are kept.
