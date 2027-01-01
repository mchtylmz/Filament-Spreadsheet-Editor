<?php

namespace Mivento\FilamentSpreadsheetEditor\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Mivento\FilamentSpreadsheetEditor\Builders\SpreadsheetColumn;
use Mivento\FilamentSpreadsheetEditor\Builders\SpreadsheetEditor;
use Mivento\FilamentSpreadsheetEditor\Support\CsvImportStore;
use Mivento\FilamentSpreadsheetEditor\Support\CsvReader;
use Mivento\FilamentSpreadsheetEditor\Support\FilamentTenantContext;
use RuntimeException;

class PreviewSpreadsheetCsvImport
{
    public function __construct(
        protected CsvImportStore $store,
        protected CsvReader $reader,
    ) {
        //
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        SpreadsheetEditor $editor,
        Request $request,
        ?Authenticatable $user,
        string $editorToken,
    ): array {
        abort_unless(config('filament-spreadsheet-editor.csv_import_enabled', false), 404);
        abort_unless($editor->isAuthorized($user), 403);

        $validator = Validator::make($request->all(), [
            'file' => ['required', 'file', 'mimes:csv,txt,tsv', 'max:20480'],
            'delimiter' => ['sometimes', 'in:auto,comma,semicolon,tab'],
        ]);

        if ($validator->fails()) {
            return [
                'has_errors' => true,
                'errors' => $validator->errors()->toArray(),
            ];
        }

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $delimiter = match ($request->input('delimiter')) {
            'comma' => ',',
            'semicolon' => ';',
            'tab' => "\t",
            default => $this->reader->detectDelimiter($file),
        };
        $token = $this->store->store($file, [
            'delimiter' => $delimiter,
            'editor_token' => $editorToken,
            'user_type' => $user instanceof Model ? $user::class : null,
            'user_id' => $user?->getAuthIdentifier() !== null ? (string) $user->getAuthIdentifier() : null,
            'tenant' => FilamentTenantContext::serialize(),
            'original_name' => $file->getClientOriginalName(),
        ]);

        try {
            $headers = $this->reader->headers($token);
            $preview = [];
            $totalRows = 0;

            foreach ($this->reader->rows($token) as $row) {
                $totalRows++;

                if (count($preview) < 20) {
                    $preview[] = [
                        'line' => $row['line'],
                        ...$row['values'],
                    ];
                }
            }

            if ($totalRows === 0) {
                throw new RuntimeException('Add at least one data row below the CSV headers.');
            }
        } catch (RuntimeException $exception) {
            $this->store->delete($token);

            return [
                'has_errors' => true,
                'errors' => ['file' => [$exception->getMessage()]],
            ];
        }

        $model = $editor->getModel();
        abort_if($model === null, 422, 'Spreadsheet editor model is not configured.');
        $primaryKey = (new $model)->getKeyName();
        $columns = collect($editor->getColumns());
        $targets = $columns
            ->filter(fn (SpreadsheetColumn $column): bool => $column->isEditable()
                || $column->getName() === $editor->getImportUniqueColumn())
            ->map(fn (SpreadsheetColumn $column): array => [
                'field' => $column->getName(),
                'label' => $column->getLabel(),
                'editable' => $column->isEditable(),
            ])
            ->prepend([
                'field' => $primaryKey,
                'label' => $primaryKey,
                'editable' => false,
            ])
            ->unique('field')
            ->values()
            ->all();

        return [
            'has_errors' => false,
            'import_token' => $token,
            'delimiter' => $delimiter,
            'headers' => $headers,
            'preview' => $preview,
            'total_rows' => $totalRows,
            'columns' => $targets,
            'suggested_mapping' => $this->suggestedMapping($headers, $targets),
            'primary_key' => $primaryKey,
            'unique_column' => $editor->getImportUniqueColumn(),
        ];
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array{field: string, label: string, editable: bool}>  $targets
     * @return array<string, string>
     */
    protected function suggestedMapping(array $headers, array $targets): array
    {
        $mapping = [];
        $aliases = [];
        $fields = array_column($targets, 'field');

        foreach ($targets as $target) {
            foreach ([$target['field'], $target['label']] as $alias) {
                $aliases[$this->normalizeHeader($alias)][$target['field']] = true;
            }
        }

        // Reserve exact field names before considering unambiguous labels.
        $used = array_fill_keys(array_intersect($headers, $fields), true);

        foreach ($headers as $header) {
            if (in_array($header, $fields, true)) {
                $mapping[$header] = $header;

                continue;
            }

            $matches = $aliases[$this->normalizeHeader($header)] ?? [];
            $field = array_key_first($matches);

            if (count($matches) === 1 && is_string($field) && ! isset($used[$field])) {
                $mapping[$header] = $field;
                $used[$field] = true;
            }
        }

        return $mapping;
    }

    protected function normalizeHeader(string $value): string
    {
        return str($value)->lower()->replaceMatches('/[\s._-]+/u', '')->toString();
    }
}
