<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mivento\FilamentSpreadsheetEditor\Jobs\ProcessSpreadsheetCsvImport;
use Mivento\FilamentSpreadsheetEditor\SpreadsheetColumn;
use Mivento\FilamentSpreadsheetEditor\SpreadsheetEditor;
use Mivento\FilamentSpreadsheetEditor\Support\SpreadsheetEditorRegistry;
use Mivento\FilamentSpreadsheetEditor\Tests\Fixtures\Product;
use Mivento\FilamentSpreadsheetEditor\Tests\Fixtures\User;

function registeredCsvImportEditor(bool $authorized = true): string
{
    $editor = SpreadsheetEditor::make()
        ->model(Product::class)
        ->columns([
            SpreadsheetColumn::make('sku')->unique(),
            SpreadsheetColumn::make('name')->required()->editable(),
            SpreadsheetColumn::make('price')->number()->min(0)->editable(),
            SpreadsheetColumn::make('stock')->integer()->min(0)->editable(),
        ])
        ->importUniqueColumn('sku')
        ->authorize(fn (?User $user): bool => $authorized && $user !== null);

    return app(SpreadsheetEditorRegistry::class)
        ->define('csv-import-products-'.($authorized ? 'allowed' : 'denied'), fn (): SpreadsheetEditor => $editor);
}

function previewCsvImport(object $test, string $token, string $contents, ?User $user = null): array
{
    return $test
        ->actingAs($user ?? new User)
        ->post(route('filament-spreadsheet-editor.csv.import.preview', ['token' => $token]), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', $contents),
        ])
        ->assertOk()
        ->assertJsonPath('has_errors', false)
        ->json();
}

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('filament-spreadsheet-editor.csv_import_enabled', true);
    config()->set('filament-spreadsheet-editor.import_disk', 'local');
    config()->set('filament-spreadsheet-editor.max_sync_import_rows', 100);

    Product::query()->create([
        'sku' => 'SKU-001',
        'name' => 'Old Chair',
        'price' => 10,
        'stock' => 4,
    ]);
});

it('requires editor authorization before previewing imports', function (): void {
    $token = registeredCsvImportEditor(authorized: false);

    $this
        ->actingAs(new User)
        ->post(route('filament-spreadsheet-editor.csv.import.preview', ['token' => $token]), [
            'file' => UploadedFile::fake()->createWithContent(
                'products.csv',
                "sku,name\nSKU-001,Updated\n",
            ),
        ])
        ->assertForbidden();
});

it('previews twenty rows and applies updates by configured unique column', function (): void {
    $token = registeredCsvImportEditor();
    $preview = previewCsvImport(
        $this,
        $token,
        "sku,name,price,stock\nSKU-001,Updated Chair,12.50,5\n",
    );

    expect($preview['headers'])->toBe(['sku', 'name', 'price', 'stock'])
        ->and($preview['preview'])->toHaveCount(1)
        ->and($preview['suggested_mapping'])->toMatchArray([
            'sku' => 'sku',
            'name' => 'name',
            'price' => 'price',
            'stock' => 'stock',
        ]);

    $this
        ->actingAs(new User)
        ->postJson(route('filament-spreadsheet-editor.csv.import.apply', ['token' => $token]), [
            'import_token' => $preview['import_token'],
            'mapping' => $preview['suggested_mapping'],
            'match_by' => 'unique',
        ])
        ->assertOk()
        ->assertJsonPath('has_errors', false)
        ->assertJsonPath('applied', true)
        ->assertJsonPath('updated_rows', 1);

    $product = Product::query()->where('sku', 'SKU-001')->firstOrFail();

    expect($product->name)->toBe('Updated Chair')
        ->and($product->price)->toEqual(12.50)
        ->and($product->stock)->toBe(5);
});

it('escapes imported text values that could be interpreted as spreadsheet formulas', function (): void {
    $token = registeredCsvImportEditor();
    $preview = previewCsvImport(
        $this,
        $token,
        "sku,name,price,stock\nSKU-001,\"=HYPERLINK(\"\"https://example.com\"\")\",12.50,5\n",
    );

    $this
        ->actingAs(new User)
        ->postJson(route('filament-spreadsheet-editor.csv.import.apply', ['token' => $token]), [
            'import_token' => $preview['import_token'],
            'mapping' => $preview['suggested_mapping'],
            'match_by' => 'unique',
        ])
        ->assertOk()
        ->assertJsonPath('has_errors', false)
        ->assertJsonPath('applied', true);

    expect(Product::query()->where('sku', 'SKU-001')->value('name'))
        ->toBe("'=HYPERLINK(\"https://example.com\")");
});

it('limits previews to twenty rows', function (): void {
    $token = registeredCsvImportEditor();
    $rows = collect(range(1, 21))
        ->map(fn (int $index): string => "SKU-{$index},Product {$index},{$index},{$index}")
        ->implode("\n");
    $preview = previewCsvImport(
        $this,
        $token,
        "sku,name,price,stock\n{$rows}\n",
    );

    expect($preview['total_rows'])->toBe(21)
        ->and($preview['preview'])->toHaveCount(20);
});

it('applies updates by the model primary key', function (): void {
    $product = Product::query()->where('sku', 'SKU-001')->firstOrFail();
    $token = registeredCsvImportEditor();
    $preview = previewCsvImport(
        $this,
        $token,
        "id,name,price,stock\n{$product->id},Primary Updated,14,6\n",
    );

    $this
        ->actingAs(new User)
        ->postJson(route('filament-spreadsheet-editor.csv.import.apply', ['token' => $token]), [
            'import_token' => $preview['import_token'],
            'mapping' => $preview['suggested_mapping'],
            'match_by' => 'primary',
        ])
        ->assertOk()
        ->assertJsonPath('has_errors', false)
        ->assertJsonPath('applied', true);

    expect($product->refresh()->name)->toBe('Primary Updated')
        ->and($product->stock)->toBe(6);
});

it('returns row level validation errors without applying valid sibling values', function (): void {
    $token = registeredCsvImportEditor();
    $preview = previewCsvImport(
        $this,
        $token,
        "sku,name,price,stock\nSKU-001,Updated Chair,-5,7\n",
    );

    $this
        ->actingAs(new User)
        ->postJson(route('filament-spreadsheet-editor.csv.import.apply', ['token' => $token]), [
            'import_token' => $preview['import_token'],
            'mapping' => $preview['suggested_mapping'],
            'match_by' => 'unique',
        ])
        ->assertOk()
        ->assertJsonPath('has_errors', true)
        ->assertJsonPath('applied', false)
        ->assertJsonPath('row_errors.0.line', 2)
        ->assertJsonPath('row_errors.0.field', 'price')
        ->assertJsonPath('row_errors.0.status', 'validation_error');

    $product = Product::query()->where('sku', 'SKU-001')->firstOrFail();

    expect($product->name)->toBe('Old Chair')
        ->and($product->price)->toEqual(10)
        ->and($product->stock)->toBe(4);
});

it('queues imports that exceed the synchronous row limit', function (): void {
    Queue::fake();
    config()->set('filament-spreadsheet-editor.max_sync_import_rows', 1);

    $token = registeredCsvImportEditor();
    $preview = previewCsvImport(
        $this,
        $token,
        "sku,name,price,stock\nSKU-001,Updated Chair,12,5\nSKU-002,Lamp,9,2\n",
    );

    $this
        ->actingAs(new User)
        ->postJson(route('filament-spreadsheet-editor.csv.import.apply', ['token' => $token]), [
            'import_token' => $preview['import_token'],
            'mapping' => $preview['suggested_mapping'],
            'match_by' => 'unique',
            'queue' => true,
        ])
        ->assertOk()
        ->assertJsonPath('queued', true)
        ->assertJsonPath('total_rows', 2);

    Queue::assertPushed(ProcessSpreadsheetCsvImport::class);
});

it('rejects csv import tokens used by a different editor', function (): void {
    $firstToken = registeredCsvImportEditor();
    $secondToken = app(SpreadsheetEditorRegistry::class)
        ->define('csv-import-other-editor', fn (): SpreadsheetEditor => SpreadsheetEditor::make()
            ->model(Product::class)
            ->columns([
                SpreadsheetColumn::make('sku')->unique(),
                SpreadsheetColumn::make('name')->required()->editable(),
            ])
            ->importUniqueColumn('sku')
            ->authorize(fn (?User $user): bool => $user !== null));

    $preview = previewCsvImport(
        $this,
        $firstToken,
        "sku,name,price,stock\nSKU-001,Updated Chair,12.50,5\n",
    );

    $this
        ->actingAs(new User)
        ->postJson(route('filament-spreadsheet-editor.csv.import.apply', ['token' => $secondToken]), [
            'import_token' => $preview['import_token'],
            'mapping' => $preview['suggested_mapping'],
            'match_by' => 'unique',
        ])
        ->assertOk()
        ->assertJsonPath('has_errors', true)
        ->assertJsonPath('errors.0', 'The CSV import token does not belong to this spreadsheet editor.');
});

it('rejects csv import tokens used by a different authenticated user', function (): void {
    $owner = User::query()->create(['name' => 'Owner']);
    $otherUser = User::query()->create(['name' => 'Other']);
    $token = registeredCsvImportEditor();
    $preview = previewCsvImport(
        $this,
        $token,
        "sku,name,price,stock\nSKU-001,Updated Chair,12.50,5\n",
        $owner,
    );

    $this
        ->actingAs($otherUser)
        ->postJson(route('filament-spreadsheet-editor.csv.import.apply', ['token' => $token]), [
            'import_token' => $preview['import_token'],
            'mapping' => $preview['suggested_mapping'],
            'match_by' => 'unique',
        ])
        ->assertOk()
        ->assertJsonPath('has_errors', true)
        ->assertJsonPath('errors.0', 'The CSV import token does not belong to the authenticated user.');
});

it('runs queued imports with restored user and tenant context', function (): void {
    config()->set('filament-spreadsheet-editor.max_sync_import_rows', 1);

    $user = User::query()->create(['name' => 'Importer']);
    $tenant = Product::query()->create([
        'sku' => 'TENANT-A',
        'name' => 'Tenant A',
        'price' => 1,
        'stock' => 1,
        'category' => 'tenant-a',
    ]);
    Product::query()->create([
        'sku' => 'SKU-002',
        'name' => 'Old Desk',
        'price' => 20,
        'stock' => 2,
        'category' => 'tenant-a',
    ]);

    app()->instance('filament', new class($tenant)
    {
        public function __construct(protected Product $tenant)
        {
            //
        }

        public function getTenant(): Product
        {
            return $this->tenant;
        }
    });

    $editor = SpreadsheetEditor::make()
        ->model(Product::class)
        ->columns([
            SpreadsheetColumn::make('sku')->unique(),
            SpreadsheetColumn::make('name')->required()->editable(),
            SpreadsheetColumn::make('price')->number()->min(0)->editable(),
            SpreadsheetColumn::make('stock')->integer()->min(0)->editable(),
        ])
        ->importUniqueColumn('sku')
        ->tenantQuery(fn ($query, Product $tenant) => $query->where('category', $tenant->category))
        ->requiresTenant()
        ->authorize(fn (?User $user): bool => $user?->exists === true);

    $token = app(SpreadsheetEditorRegistry::class)
        ->define('csv-import-queued-tenant', fn (): SpreadsheetEditor => $editor);
    $preview = previewCsvImport(
        $this,
        $token,
        "sku;name;price;stock\nTENANT-A;Tenant Updated;11;3\nSKU-002;Desk Updated;22;4\n",
        $user,
    );

    $this
        ->actingAs($user)
        ->postJson(route('filament-spreadsheet-editor.csv.import.apply', ['token' => $token]), [
            'import_token' => $preview['import_token'],
            'mapping' => $preview['suggested_mapping'],
            'match_by' => 'unique',
            'queue' => true,
        ])
        ->assertOk()
        ->assertJsonPath('queued', true)
        ->assertJsonPath('total_rows', 2);

    expect(Product::query()->where('sku', 'TENANT-A')->value('name'))->toBe('Tenant Updated')
        ->and(Product::query()->where('sku', 'SKU-002')->value('name'))->toBe('Desk Updated');
});

it('detects spreadsheet delimiters, skips unmapped fields and validates without consuming the upload', function (string $separator): void {
    $token = registeredCsvImportEditor();
    $preview = previewCsvImport($this, $token,
        "\xEF\xBB\xBF\"SKU\"{$separator}Name{$separator}\"Notes, comments\"\r\nSKU-001{$separator}\"New, Chair; oak\"{$separator}ignore\r\n",
    );
    expect($preview['delimiter'])->toBe($separator)
        ->and($preview['suggested_mapping'])->toBe(['SKU' => 'sku', 'Name' => 'name'])
        ->and($preview['preview'][0]['Name'])->toBe('New, Chair; oak');

    $url = route('filament-spreadsheet-editor.csv.import.apply', ['token' => $token]);
    $payload = [
        'import_token' => $preview['import_token'],
        'mapping' => [...$preview['suggested_mapping'], 'Notes, comments' => ''],
        'match_by' => 'unique',
    ];
    $this->postJson($url, $payload + ['validate_only' => true])
        ->assertOk()->assertJsonPath('validated', true)->assertJsonPath('applied', false)
        ->assertJsonPath('validated_rows', 1)->assertJsonPath('updated_rows', 0);
    expect(Product::first()->name)->toBe('Old Chair');

    $this->postJson($url, $payload)->assertOk()->assertJsonPath('applied', true);
    expect(Product::first()->name)->toBe('New, Chair; oak');
})->with([',', ';', "\t"]);

it('keeps validation read only on errors and never creates records', function (): void {
    $token = registeredCsvImportEditor();
    $preview = previewCsvImport($this, $token, "sku;stock\nSKU-001;-5\nUNKNOWN;5\n");
    $url = route('filament-spreadsheet-editor.csv.import.apply', ['token' => $token]);
    $this->postJson($url, [
        'import_token' => $preview['import_token'],
        'mapping' => $preview['suggested_mapping'],
        'match_by' => 'unique',
        'validate_only' => true,
    ])->assertOk()->assertJsonPath('has_errors', true)->assertJsonPath('applied', false)
        ->assertJsonCount(2, 'row_errors')->assertJsonPath('updated_rows', 0);

    expect(Product::count())->toBe(1)->and(Product::first()->stock)->toBe(4);
});

it('does not queue writes when validation exceeds the synchronous limit', function (): void {
    Queue::fake();
    config()->set('filament-spreadsheet-editor.max_sync_import_rows', 1);
    $token = registeredCsvImportEditor();
    $preview = previewCsvImport($this, $token, "sku\tstock\nSKU-001\t11\nSKU-002\t6\n");
    $this->postJson(route('filament-spreadsheet-editor.csv.import.apply', ['token' => $token]), [
        'import_token' => $preview['import_token'],
        'mapping' => $preview['suggested_mapping'],
        'match_by' => 'unique',
        'validate_only' => true,
        'queue' => true,
    ])->assertOk()->assertJsonPath('has_errors', true)->assertJsonPath('applied', false);

    Queue::assertNothingPushed();
});

it('rejects uneven rows or empty templates before applying any changes', function (string $csv): void {
    $this->actingAs(new User)
        ->post(route('filament-spreadsheet-editor.csv.import.preview', ['token' => registeredCsvImportEditor()]), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ])->assertOk()->assertJsonPath('has_errors', true)->assertJsonStructure(['errors' => ['file']]);

    expect(Storage::disk('local')->allFiles())->toBeEmpty();
})->with(["sku,name\nSKU-001\n", "sku,name\nSKU-001,Desk,Extra\n", "sku,name\n"]);

it('prefers exact fields, ignores ambiguous labels and offers only writable or matching columns', function (): void {
    $registry = app(SpreadsheetEditorRegistry::class);
    $token = $registry->define('csv-ambiguous', fn () => SpreadsheetEditor::make()
        ->model(Product::class)
        ->columns([
            SpreadsheetColumn::make('sku'),
            SpreadsheetColumn::make('name')->label('Product Name')->editable(),
            SpreadsheetColumn::make('stock')->label('Amount')->editable(),
            SpreadsheetColumn::make('price')->label('Amount')->editable(),
            SpreadsheetColumn::make('internal_cost')->readOnly(),
        ])->importUniqueColumn('sku'));
    $preview = previewCsvImport($this, $token, "sku,Product.Name,name,Amount,internal_cost\nSKU-001,A,B,4,100\n");
    expect($preview['suggested_mapping'])->toBe(['sku' => 'sku', 'name' => 'name'])
        ->and(array_column($preview['columns'], 'field'))->not->toContain('internal_cost')
        ->and($registry->get($token)->toFrontendConfig()['importPrimaryKey'])->toBe('id');
});

it('rejects a malformed validation flag or a mapping without editable fields', function (): void {
    $token = registeredCsvImportEditor();
    $preview = previewCsvImport($this, $token, "sku,name\nSKU-001,Desk\n");
    foreach ([['validate_only' => 'invalid'], ['mapping' => ['sku' => 'sku']], ['mapping' => ['name' => 'name']]] as $overrides) {
        $this->postJson(route('filament-spreadsheet-editor.csv.import.apply', ['token' => $token]), $overrides + [
            'import_token' => $preview['import_token'],
            'mapping' => $preview['suggested_mapping'],
            'match_by' => 'unique',
        ])->assertOk()->assertJsonPath('has_errors', true)->assertJsonPath('applied', false);
    }
    expect(Product::first()->name)->toBe('Old Chair');
});

it('uses an explicit delimiter and rejects invalid UTF-8 outside the preview window', function (): void {
    $token = registeredCsvImportEditor();
    $url = route('filament-spreadsheet-editor.csv.import.preview', ['token' => $token]);
    $this->actingAs(new User)->post($url, [
        'file' => UploadedFile::fake()->createWithContent('products.csv', "sku;Name, description\nSKU-001;Chair\n"),
        'delimiter' => 'semicolon',
    ])->assertOk()->assertJsonPath('headers', ['sku', 'Name, description']);
    $csv = "sku,name\n".str_repeat("SKU-001,Chair\n", 20)."SKU-002,\xff\n";
    $this->post($url, [
        'file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
    ])->assertOk()->assertJsonPath('has_errors', true)
        ->assertJsonPath('errors.file.0', 'Line 22 is not valid UTF-8.');
});
