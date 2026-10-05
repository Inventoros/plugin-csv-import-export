# Security policy

## Reporting a vulnerability

Please do not open a public issue. Email **security@inventoros.com** with a description, the affected version and steps to reproduce. We acknowledge reports within three working days and will keep you informed until a fix is released.

## Supported versions

Security fixes are released for the latest minor version of the plugin.

## How the plugin protects your data

- Every page, action and download checks the plugin permission and the core permissions of the records involved on the server, and scopes every query to the user's organization. Another organization's runs, templates and schedules answer 404.
- Uploaded files, working copies and exports are stored on the private `local` disk, never in public storage, and are downloaded only through permission-checked routes. Exports of locations and stock levels follow warehouse access.
- Uploads are identified by their content, not their file name, and are limited to 20 MB and 100,000 rows. XLSX formulas are never calculated.
- Spreadsheet formula injection: export cells starting with `=`, `+`, `-`, `@`, a tab or a carriage return are prefixed so spreadsheets treat them as text; imports strip those characters from text fields.
- Stock changes go through the core adjustment and approval services inside database transactions with row locks; the plugin never writes stock directly.
- Queued jobs carry only ids and re-check the owner's permissions before doing anything.
- Scheduled exports can write only to configured filesystem disks other than `public`, to relative paths without `..`.
