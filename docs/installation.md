# Installation

Filament Spreadsheet Editor is distributed as a Laravel package for Filament v5 panels.

## Requirements

- PHP 8.3+
- Laravel 12.78+ or 13.50+ within those major versions
- Filament 5.12.7+ and Livewire 4.4.14+ within their respective major versions
- Node.js 20.19.x or 22.12+ for contributors building assets (CI uses Node.js 24)

Version 0.3 drops PHP 8.2 to support the patched OpenSpout dependency required by Filament. Existing projects should follow the [upgrade guide](../README.md#upgrading-from-v020). Both supported Laravel branches run Composer and npm audits in CI.

## Install the Package

```bash
composer require mchtylmz/filament-spreadsheet-editor
```

## Publish Configuration

```bash
php artisan vendor:publish --tag=filament-spreadsheet-editor-config
```

## Register the Filament Plugin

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

## Publish Assets

```bash
php artisan filament:assets
```

Run this again after package upgrades. If your application separately serves the published `public/vendor/filament-spreadsheet-editor` copies, refresh those with `php artisan vendor:publish --tag=filament-spreadsheet-editor-assets --force` as well.

When developing the package itself:

```bash
npm ci
npm run build
```

## Optional Audit Migration

Audit logging requires a package table:

```bash
php artisan vendor:publish --tag=filament-spreadsheet-editor-migrations
php artisan migrate
```

## Verify Installation

Create a Filament page and render:

```blade
<x-filament-spreadsheet-editor::spreadsheet-editor :editor="$this->editor()" />
```

Register a named editor with `SpreadsheetEditorRegistry::define()` during application boot, then return `app(SpreadsheetEditorRegistry::class)->editor('products')` from the page's `editor()` method. See the complete [Basic Usage example](../README.md#basic-usage). Unregistered `SpreadsheetEditor::make()` instances use local/demo data and do not expose backend load/save endpoints.
