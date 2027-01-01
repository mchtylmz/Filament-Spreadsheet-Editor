# CSV Import and Export

CSV features are included for operational data management workflows.

## Enable Features

```php
SpreadsheetEditorPlugin::make()
    ->enableCsvImport()
    ->enableCsvExport();
```

Or configure:

```php
'csv_import_enabled' => true,
'csv_export_enabled' => true,
```

## Export

Export endpoint:

```text
GET /filament-spreadsheet-editor/editors/{token}/csv/export
```

Exports are authorized, tenant-aware, and based on the registered editor. The request cannot select arbitrary model classes.

By default, the frontend sends visible columns. Passing `all_columns=1` exports every configured column. Search, filters, and sort are respected.

Values beginning with `=`, `+`, `-`, or `@` are escaped before being written to CSV.

## Import

Imports update existing records only. Enable import on a named editor, authorize the operation, and mark the fields users can change with `editable()`. The match key may be read-only.

1. Select **Import CSV**. Choose the model primary key or a unique field configured with `->importUniqueColumn('sku')` and defined as a column in the editor.
2. Select **Download template** for a UTF-8 header row containing the match key and editable fields. The template contains no records. Auto-detection defaults to commas for downloads.
3. Fill in the file and upload it by clicking or dropping it onto the panel. Use UTF-8 CSV or TSV up to 20 MB with unique, nonempty headers. Each nonblank record must have the same number of fields as the header.
4. Check the first 20 rows and map the key and at least one editable field. Exact field names take precedence. The editor also matches unambiguous labels, ignoring case, whitespace, dots, hyphens, and underscores. Select **Do not import** to skip a column entirely. A blank cell in a mapped column is still a submitted value.
5. Select **Validate without saving** to check every row within the synchronous limit. Correct errors and upload the file again if needed. Save or discard any pending grid edits before choosing **Apply import**.

For example, a semicolon-delimited file can update stock and prices for two existing SKUs.

```csv
sku;stock;price
FUR-1084;21;152.50
LGT-1091;52;79.50
```

### API

Send a multipart `file` to the preview endpoint. The optional `delimiter` value accepts `auto` (default), `comma`, `semicolon`, or `tab`. Detection uses the header and ignores delimiters inside quotes. Set the delimiter explicitly for ambiguous headers. The server retains it for validation, application, and queued work.

```text
POST /filament-spreadsheet-editor/editors/{token}/csv/import/preview
POST /filament-spreadsheet-editor/editors/{token}/csv/import/apply
```

Preview returns the actual delimiter character, headers, suggested mapping, eligible columns, first 20 rows, total row count, primary key, configured unique field, and an import token. The token is bound to the registered editor, authenticated user when available, and current Filament tenant. It expires according to `import_ttl_minutes`.

Send JSON to the apply endpoint for validation.

```json
{
  "import_token": "token-from-preview",
  "mapping": {
    "sku": "sku",
    "stock": "stock",
    "price": "price"
  },
  "match_by": "unique",
  "validate_only": true,
  "queue": false
}
```

Use `primary` for a model primary key or `unique` for the configured unique column. A successful validation returns `validated: true`, `validated_rows`, `applied: false`, and `updated_rows: 0`. It leaves the token available. To apply, send the same payload with the JSON boolean `validate_only` set to `false` or omitted. Apply validates again and consumes the token on success. Validation errors include the row number and field. A missing match or invalid value prevents the batch from being saved.

## Queued Imports

Files over `max_sync_import_rows` (default 1,000) require `"queue": true` and a configured queue worker with access to the import disk. Standalone validation above that limit returns an error and never queues a write. A queued response confirms submission. The worker restores the user and tenant, checks authorization, and validates all rows before saving. If it cannot restore a required tenant, the job fails.
