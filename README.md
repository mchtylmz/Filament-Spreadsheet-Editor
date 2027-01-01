# Filament Spreadsheet Editor

Current release: [v0.3.0](https://github.com/mchtylmz/Filament-Spreadsheet-Editor/releases/tag/v0.3.0). See the [changelog](CHANGELOG.md) for compatibility changes and upgrade instructions.

Edit Eloquent records in a Filament 5 panel. Search products, change prices or stock, review pending edits, and save them together. For larger updates, download a CSV template, map the columns, and validate the file before writing to the database.

## Screenshots

The Blade component running with sample product data in a local Testbench application.

![Spreadsheet editor with search, prices, stock and availability](demo/screenshots/product-spreadsheet-overview.png)

| CSV mapping and validation | Dark mode |
| --- | --- |
| ![CSV validation result](demo/screenshots/product-spreadsheet-csv-import.png) | ![Spreadsheet in dark mode](demo/screenshots/product-spreadsheet-dark.png) |

## Features

- Filament v5 plugin registration with a fluent public API.
- Excel-like Tabulator grid adapter with editable cells, row selection, clipboard copy/paste, dirty-cell styling, undo/redo, save all, discard all, and beforeunload protection.
- Type-aware columns: text, number, integer, boolean, and date.
- Server-side pagination, sorting, searching, and column filters.
- Server-side validation using Laravel-compatible rules defined on `SpreadsheetColumn`.
- Batch updates with optimistic locking, transactions, per-cell results, and conflict recovery.
- CSV export with visible-column export by default and all-configured-column export when requested.
- CSV and TSV import with downloadable templates, automatic delimiter detection, suggested field mappings, a 20-row preview, and validation without saving for synchronous imports.
- Update existing records by primary key or a configured unique column. Queue files above the synchronous row limit.
- Audit logging for cell edits with redaction support for sensitive fields.
- Tenant-aware query hook for Filament tenancy.
- Adapter contract for future grid implementations such as AG Grid.
- Pest, PHPStan, Pint, Vite, and GitHub Actions CI included.

## Requirements

- PHP 8.3+
- Laravel 12.78+ or 13.50+ within those major versions
- Filament 5.12.7+ and Livewire 4.4.14+ within their respective major versions
- Node.js 20.19.x or 22.12+ for contributors building assets (CI uses Node.js 24)

CI tests both Laravel branches on PHP 8.3, 8.4, and 8.5. Each job runs Composer and npm audits, PHP and JavaScript tests, Pint, PHPStan, and a reproducible asset build. The package ships compiled assets, so panel users can install it without Node.js.

## Installation

```bash
composer require mchtylmz/filament-spreadsheet-editor
```

Publish the configuration:

```bash
php artisan vendor:publish --tag=filament-spreadsheet-editor-config
```

Install the registered JavaScript and CSS through Filament's asset pipeline:

```bash
php artisan filament:assets
```

Publish audit migrations only when audit logging is enabled:

```bash
php artisan vendor:publish --tag=filament-spreadsheet-editor-migrations
php artisan migrate
```

More detail: [docs/installation.md](docs/installation.md)

## Filament v5 PanelProvider Registration

```php
use Filament\Panel;
use Mivento\FilamentSpreadsheetEditor\SpreadsheetEditorPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        ->plugin(
            SpreadsheetEditorPlugin::make()
                ->defaultAdapter('tabulator')
                ->enableAuditLog()
                ->enableCsvImport()
                ->enableCsvExport()
        );
}
```

CSV and audit features are disabled by default and can be enabled through the plugin or the published configuration.

## Basic Usage

Create a Filament page:

```bash
php artisan make:filament-page ProductSpreadsheet
```

Render the package component:

```blade
{{-- resources/views/filament/pages/product-spreadsheet.blade.php --}}
<x-filament-panels::page>
    <x-filament-spreadsheet-editor::spreadsheet-editor :editor="$this->editor()" />
</x-filament-panels::page>
```

Register a named editor in `AppServiceProvider::boot()` so row loading, saving, and CSV actions can resolve it on every request:

```php
namespace App\Providers;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\ServiceProvider;
use Mivento\FilamentSpreadsheetEditor\SpreadsheetColumn;
use Mivento\FilamentSpreadsheetEditor\SpreadsheetEditor;
use Mivento\FilamentSpreadsheetEditor\Support\SpreadsheetEditorRegistry;

class AppServiceProvider extends ServiceProvider
{
    public function boot(SpreadsheetEditorRegistry $editors): void
    {
        $editors->define('products', fn () => SpreadsheetEditor::make()
            ->model(Product::class)
            ->columns([
                SpreadsheetColumn::make('sku')->label('SKU')->text()->required()->unique()->searchable(),
                SpreadsheetColumn::make('name')->text()->required()->max(120)->searchable()->editable(),
                SpreadsheetColumn::make('price')->numeric()->min(0)->editable(),
                SpreadsheetColumn::make('stock')->integer()->min(0)->editable(),
                SpreadsheetColumn::make('active')->boolean()->editable(),
                SpreadsheetColumn::make('available_on')->date()->editable(),
                SpreadsheetColumn::make('internal_cost')->numeric()->readOnly(),
            ])
            ->importUniqueColumn('sku')
            ->query(fn (Builder $query): Builder => $query->where('active', true))
            ->authorize(fn ($user): bool => $user?->can('manage products') === true));
    }
}
```

Resolve that named editor from the Filament page:

```php
namespace App\Filament\Pages;

use BackedEnum;
use Filament\Pages\Page;
use Mivento\FilamentSpreadsheetEditor\SpreadsheetEditor;
use Mivento\FilamentSpreadsheetEditor\Support\SpreadsheetEditorRegistry;

class ProductSpreadsheet extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected string $view = 'filament.pages.product-spreadsheet';

    public function editor(): SpreadsheetEditor
    {
        return app(SpreadsheetEditorRegistry::class)->editor('products');
    }
}
```

Configure the `manage products` permission in your application, or replace the authorization callback with your existing policy check. Column names must match your model's attributes. Unregistered editor instances are intended for local/demo data and do not persist changes to Eloquent.

## Tenant-Scoped Editors

For tenant-owned models, add these calls to the registered editor definition. The example assumes the model has a relationship to the Filament tenant:

```php
->tenantQuery(fn ($query, $tenant) => $query->whereBelongsTo($tenant))
->requiresTenant()
```

## Authorization

Every real editor should define an authorization callback:

```php
->authorize(fn ($user): bool => $user?->can('manage products') === true)
```

The callback is checked before row loading, saving, CSV export, and CSV import. Unauthenticated users are blocked by the package middleware group, which is populated from the registered Filament panel by default.

## Validation

Column validation is declared in PHP and enforced server-side during save and CSV import:

```php
SpreadsheetColumn::make('price')
    ->numeric()
    ->min(0)
    ->editable();

SpreadsheetColumn::make('sku')
    ->required()
    ->unique();
```

`unique()` is resolved against the configured Eloquent model table when possible. Server responses include per-cell statuses such as `success`, `validation_error`, `conflict`, and `forbidden`.

More detail: [docs/columns.md](docs/columns.md)

## CSV Import and Export

Enable CSV features:

```php
SpreadsheetEditorPlugin::make()
    ->enableCsvImport()
    ->enableCsvExport();
```

Choose **Import CSV** to download a template with the match key and editable columns. Drop a UTF-8 file into the panel or choose one from disk. The editor detects commas, semicolons, and tabs. Check the suggested mappings and choose **Do not import** for unwanted columns.

Use **Validate without saving** to check every row up to the synchronous limit (1,000 by default). **Apply import** checks again before updating existing records. Larger files require a queue worker. Missing records are reported as errors.

Exports include visible columns by default. Search, filters, and sort apply to both visible and all-column exports.

CSV values beginning with `=`, `+`, `-`, or `@` are escaped to reduce spreadsheet formula injection risk.

More detail: [docs/import-export.md](docs/import-export.md)

## Audit Logging

Enable audit logging:

```php
SpreadsheetEditorPlugin::make()->enableAuditLog();
```

Publish and run the audit migration:

```bash
php artisan vendor:publish --tag=filament-spreadsheet-editor-migrations
php artisan migrate
```

Add the relationship trait to audited models:

```php
use Mivento\FilamentSpreadsheetEditor\Concerns\HasSpreadsheetCellAudits;

class Product extends Model
{
    use HasSpreadsheetCellAudits;
}
```

Sensitive fields are redacted by default:

```php
'sensitive_fields' => ['password', 'api_token', 'secret_key'],
'audit' => [
    'redact_sensitive_fields' => true,
    'redacted_value' => '[redacted]',
],
```

More detail: [docs/audit-log.md](docs/audit-log.md)

## Configuration

Key options in `config/filament-spreadsheet-editor.php`:

```php
'grid' => [
    'adapter' => 'tabulator',
],
'csv_import_enabled' => false,
'csv_export_enabled' => false,
'audit_enabled' => false,
'max_sync_import_rows' => 1000,
'import_disk' => 'local',
'import_ttl_minutes' => 60,
'routes' => [
    'prefix' => 'filament-spreadsheet-editor',
    'middleware' => ['filament-spreadsheet-editor'],
    'use_panel_middleware' => true,
],
```

More detail: [docs/configuration.md](docs/configuration.md)

## Troubleshooting

**The grid renders but does not load backend rows.**
Use a named editor from `SpreadsheetEditorRegistry`. Raw editor instances run in local/mock mode and do not expose backend URLs.

**POST requests fail with 419.**
Keep the default `filament-spreadsheet-editor` middleware group or include `web` in your custom middleware. The bundled JavaScript reads the CSRF token from standard Laravel page metadata.

**The console reports `Invalid column definition option` for `type`, `searchable`, or `validationRules`.**
Update to a package revision containing the fix for [#1](https://github.com/mchtylmz/Filament-Spreadsheet-Editor/issues/1), run `php artisan filament:assets`, and refresh the browser cache. The Tabulator adapter keeps spreadsheet metadata separate from Tabulator's column options.

**CSV import updates no rows.**
Map one key and at least one editable field. For SKU matching, configure `->importUniqueColumn('sku')` and include the SKU column in the editor. Check that the records are visible to the current tenant and editor query.

**Audit rows are empty or not created.**
Enable audit logging, publish and run migrations, and ensure the batch actually commits.

**Tenant records leak across panels.**
Add `tenantQuery()` to every editor whose model belongs to a tenant. For fail-closed tenant-owned editors, add `->requiresTenant()` so requests without a Filament tenant context are rejected.

## Upgrading from v0.2.0

1. Upgrade PHP to 8.3 or newer and check the [requirements](#requirements). Filament requires OpenSpout, and the patched 4.33.3 release requires PHP 8.3 or newer.
2. Update the package constraint and its dependencies in your application.

   ```bash
   composer require mchtylmz/filament-spreadsheet-editor:^0.3 -W
   composer audit
   php artisan filament:assets
   ```

3. Refresh cached assets. If you published custom views, compare them with the updated Blade component. No new database migrations are required.

CSV files now need a nonempty data row and the same number of fields in every nonblank row as in the header. See [import and export](docs/import-export.md) for the request format and limits.

## Roadmap

- AG Grid adapter implementation.
- Column grouping and frozen columns.
- Bulk fill and formula-like helper actions.
- Saved grid views per user.
- Optional queued export jobs for very large datasets.

## FAQ

**Does this replace Filament tables?**
No. It complements Filament tables when users need spreadsheet-style inline editing and batch save workflows.

**Can I use it with any Eloquent model?**
Yes, as long as the editor is configured server-side and only safe columns are exposed.

**Are columns editable by default?**
No. Columns are read-only until you call `editable()`.

**Can users write hidden or unconfigured fields?**
No. Save and import endpoints only accept configured editable columns.

**Does it support tenancy?**
Yes. Add `tenantQuery()` so all reads and writes are scoped to the active Filament tenant.

**Is AG Grid supported today?**
Not yet. The adapter contract exists so AG Grid can be added without changing the public editor API.

## Documentation

- [Installation](docs/installation.md)
- [Configuration](docs/configuration.md)
- [Columns](docs/columns.md)
- [Import and Export](docs/import-export.md)
- [Audit Log](docs/audit-log.md)
- [Security](docs/security.md)

## Development

```bash
composer install
npm ci
composer ci
```

Individual commands:

```bash
composer test
composer analyse
composer format
composer build
npm test
```
