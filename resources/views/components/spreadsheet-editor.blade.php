@php
    use Mivento\FilamentSpreadsheetEditor\SpreadsheetEditor;

    $config = $config ?? null;

    if (($editor ?? null) instanceof SpreadsheetEditor) {
        $config = $editor->toFrontendConfig($rows ?? null);
    }

    $config ??= [
        'adapter' => $adapter ?? 'tabulator',
        'columns' => $columns ?? [],
        'rows' => $rows ?? [],
        'validationRules' => $validationRules ?? [],
        'features' => [
            'selectableRows' => $selectableRows ?? true,
            'clipboard' => $clipboard ?? true,
            'dirtyCells' => true,
            'mockSave' => true,
        ],
    ];
@endphp

<div
    x-data="filamentSpreadsheetEditor(@js($config))"
    x-init="mount($refs.grid)"
    x-id="['pending-panel', 'csv-panel']"
    class="filament-spreadsheet-editor"
>
    <div class="filament-spreadsheet-editor__toolbar">
        <div class="filament-spreadsheet-editor__tools">
            <label x-show="searchable" x-cloak class="filament-spreadsheet-editor__search">
                <x-filament::icon icon="heroicon-m-magnifying-glass" />
                <input type="search" placeholder="Search records" aria-label="Search records"
                    x-model="search" x-bind:disabled="hasChanges || saving"
                    x-on:input.debounce.350ms="if (!hasChanges && !saving) adapter.search(search)" />
            </label>
            <button
                type="button"
                class="filament-spreadsheet-editor__icon-button"
                x-bind:disabled="! canUndo || saving"
                x-on:click="undo()"
                title="Undo"
                aria-label="Undo"
            >
                <x-filament::icon icon="heroicon-m-arrow-uturn-left" />
            </button>

            <button
                type="button"
                class="filament-spreadsheet-editor__icon-button"
                x-bind:disabled="! canRedo || saving"
                x-on:click="redo()"
                title="Redo"
                aria-label="Redo"
            >
                <x-filament::icon icon="heroicon-m-arrow-uturn-right" />
            </button>

            <span class="filament-spreadsheet-editor__divider" aria-hidden="true"></span>

            <button
                type="button"
                class="filament-spreadsheet-editor__changes-toggle filament-spreadsheet-editor__pill-button"
                x-bind:class="{ 'is-active': panelOpen }"
                x-on:click="panelOpen = ! panelOpen"
                x-bind:aria-expanded="panelOpen"
                x-bind:aria-controls="$id('pending-panel')"
            >
                <x-filament::icon icon="heroicon-m-list-bullet" />
                <span>Pending changes</span>
                <span class="filament-spreadsheet-editor__count" x-text="pendingChanges.length"></span>
            </button>

            <span
                class="filament-spreadsheet-editor__dirty-rows filament-spreadsheet-editor__status-pill"
                x-show="dirtyRowCount > 0"
                x-cloak
                x-text="`${dirtyRowCount} edited ${dirtyRowCount === 1 ? 'row' : 'rows'}`"
            ></span>
        </div>

        <div class="filament-spreadsheet-editor__actions">
            <input
                x-ref="csvFile"
                type="file"
                accept=".csv,.tsv,.txt,text/csv,text/tab-separated-values"
                class="filament-spreadsheet-editor__file-input"
                x-on:change="previewCsv($event.target.files[0]); $event.target.value = ''"
            />

            <button
                x-show="csvImportEnabled"
                x-cloak
                type="button"
                class="filament-spreadsheet-editor__secondary-action filament-spreadsheet-editor__secondary-action--import"
                x-bind:disabled="csvBusy"
                x-bind:aria-expanded="csvPanelOpen"
                x-bind:aria-controls="$id('csv-panel')"
                x-bind:class="{ 'is-active': csvPanelOpen }"
                x-on:click="csvPanelOpen = !csvPanelOpen"
            >
                <x-filament::icon icon="heroicon-m-arrow-up-tray" />
                <span x-text="csvPreviewing ? 'Reading...' : 'Import CSV'"></span>
            </button>

            <button
                x-show="csvExportEnabled"
                x-cloak
                type="button"
                class="filament-spreadsheet-editor__secondary-action filament-spreadsheet-editor__secondary-action--export"
                x-on:click="exportCsv(false)"
            >
                <x-filament::icon icon="heroicon-m-arrow-down-tray" />
                <span>Export visible</span>
            </button>

            <button
                x-show="csvExportEnabled"
                x-cloak
                type="button"
                class="filament-spreadsheet-editor__icon-button"
                x-on:click="exportCsv(true)"
                title="Export all configured columns"
                aria-label="Export all configured columns"
            >
                <x-filament::icon icon="heroicon-m-table-cells" />
            </button>

            <button
                type="button"
                class="filament-spreadsheet-editor__discard filament-spreadsheet-editor__danger-action"
                x-bind:disabled="! hasChanges || saving"
                x-on:click="discardAll()"
            >
                Discard all
            </button>

            <button
                type="button"
                class="filament-spreadsheet-editor__save filament-spreadsheet-editor__primary-action"
                x-bind:disabled="! hasChanges || saving"
                x-on:click="saveAll()"
            >
                <x-filament::icon x-show="! saving" x-cloak icon="heroicon-m-check" />
                <x-filament::icon x-show="saving" x-cloak icon="heroicon-m-arrow-path" class="filament-spreadsheet-editor__spin" />
                <span x-text="saving ? 'Saving...' : 'Save all'"></span>
            </button>
        </div>
    </div>

    <section
        x-bind:id="$id('pending-panel')"
        class="filament-spreadsheet-editor__pending"
        x-show="panelOpen"
        x-cloak
        x-transition.opacity.duration.150ms
    >
        <div class="filament-spreadsheet-editor__pending-heading">
            <h3>Pending changes</h3>
            <span x-text="`${pendingChanges.length} ${pendingChanges.length === 1 ? 'cell' : 'cells'}`"></span>
        </div>

        <div class="filament-spreadsheet-editor__pending-empty" x-show="pendingChanges.length === 0">
            No unsaved changes.
        </div>

        <div class="filament-spreadsheet-editor__pending-list" x-show="pendingChanges.length > 0">
            <template x-for="change in pendingChanges" x-bind:key="`${change.rowId}:${change.field}`">
                <div
                    class="filament-spreadsheet-editor__pending-item"
                    x-bind:class="{
                        'has-error': resultFor(change) && (resultFor(change).status !== 'success' || resultFor(change).committed === false),
                        'has-conflict': resultFor(change)?.status === 'conflict',
                    }"
                >
                    <div class="filament-spreadsheet-editor__pending-cell">
                        <strong x-text="fieldLabel(change.field)"></strong>
                        <span x-text="`Row ${change.rowId}`"></span>
                    </div>

                    <div class="filament-spreadsheet-editor__value-change">
                        <span x-text="displayValue(change.oldValue)"></span>
                        <x-filament::icon icon="heroicon-m-arrow-right" />
                        <strong x-text="displayValue(change.value)"></strong>
                    </div>

                    <template x-if="resultFor(change) && resultMessage(resultFor(change))">
                        <div class="filament-spreadsheet-editor__cell-error" role="alert">
                            <x-filament::icon icon="heroicon-m-exclamation-circle" />
                            <span x-text="resultMessage(resultFor(change))"></span>
                        </div>
                    </template>

                    <template x-if="canReloadConflict(resultFor(change))">
                        <button
                            type="button"
                            class="filament-spreadsheet-editor__reload"
                            x-on:click="reloadConflict(resultFor(change))"
                        >
                            <x-filament::icon icon="heroicon-m-arrow-path" />
                            <span>Reload cell</span>
                        </button>
                    </template>
                </div>
            </template>
        </div>
    </section>

    <section
        class="filament-spreadsheet-editor__csv"
        x-show="csvPanelOpen"
        x-bind:id="$id('csv-panel')"
        x-bind:aria-busy="csvBusy"
        x-cloak
        aria-label="CSV import"
    >
        <div class="filament-spreadsheet-editor__pending-heading">
            <div>
                <h3>Import CSV</h3>
                <span>Update existing records by matching a key. New records will not be created.</span>
            </div>
            <button type="button" class="filament-spreadsheet-editor__icon-button"
                x-on:click="csvPanelOpen = false" x-bind:disabled="csvBusy" aria-label="Close CSV import">
                <x-filament::icon icon="heroicon-m-x-mark" />
            </button>
        </div>

        <div class="filament-spreadsheet-editor__csv-body">
            <div class="filament-spreadsheet-editor__csv-setup" x-show="!csvPreview">
                <div class="filament-spreadsheet-editor__csv-options">
                    <label>
                        <span>Delimiter</span>
                        <select x-model="csvDelimiter" x-bind:disabled="csvBusy">
                            <option value="auto">Auto-detect</option>
                            <option value="comma">Comma (,)</option>
                            <option value="semicolon">Semicolon (;)</option>
                            <option value="tab">Tab</option>
                        </select>
                    </label>
                    <label x-show="csvUniqueColumn">
                        <span>Template key</span>
                        <select x-model="csvTemplateKey">
                            <option value="primary" x-text="csvPrimaryKey"></option>
                            <option value="unique" x-text="csvUniqueColumn"></option>
                        </select>
                    </label>
                    <button type="button" class="filament-spreadsheet-editor__secondary-action" x-on:click="downloadTemplate()">
                        <x-filament::icon icon="heroicon-m-document-arrow-down" />
                        Download template
                    </button>
                </div>
                <button type="button" class="filament-spreadsheet-editor__upload"
                    x-on:click="$refs.csvFile.click()" x-bind:disabled="csvBusy"
                    x-on:dragover.prevent="$el.classList.add('is-active')"
                    x-on:dragleave="$el.classList.remove('is-active')"
                    x-on:drop.prevent="$el.classList.remove('is-active'); previewCsv($event.dataTransfer.files[0])">
                    <x-filament::icon icon="heroicon-m-arrow-up-tray" />
                    <strong x-text="csvPreviewing ? 'Reading file…' : 'Choose a file or drop it here'"></strong>
                    <span>UTF-8 CSV or TSV · Up to 20 MB</span>
                </button>
            </div>

            <div class="filament-spreadsheet-editor__csv-errors" role="alert" x-show="csvErrors.length">
                <template x-for="(error, index) in csvErrors" x-bind:key="index">
                    <p x-text="error"></p>
                </template>
            </div>

            <template x-if="csvPreview">
                <div class="filament-spreadsheet-editor__csv-review">
                    <div class="filament-spreadsheet-editor__csv-summary">
                        <div>
                            <strong x-text="csvFileName"></strong>
                            <span x-text="`${csvPreview.total_rows} rows · ${csvSelection.count} of ${csvPreview.headers.length} columns mapped · ${csvPreview.delimiter === ';' ? 'Semicolon' : csvPreview.delimiter === '\t' ? 'Tab' : 'Comma'}`"></span>
                        </div>
                        <button type="button" class="filament-spreadsheet-editor__secondary-action"
                            x-on:click="resetCsv()" x-bind:disabled="csvBusy">Change file</button>
                    </div>

                    <div role="status" x-show="csvResult?.applied || csvResult?.queued" class="filament-spreadsheet-editor__success"
                        x-text="csvResult?.queued ? 'Import queued for processing.' : `${csvResult?.updated_rows ?? 0} rows updated.`"></div>

                    <fieldset class="filament-spreadsheet-editor__csv-fields"
                        x-show="!csvResult?.applied && !csvResult?.queued" x-bind:disabled="csvBusy"
                        x-on:change="csvResult = null; csvErrors = []">
                        <div class="filament-spreadsheet-editor__csv-options">
                            <h4>Map columns</h4>
                            <label class="filament-spreadsheet-editor__csv-match">
                                <span>Match rows by</span>
                                <select x-bind:value="csvMatchBy" x-on:change="changeMatchBy($event.target.value)">
                                    <option value="primary" x-text="`Primary key (${csvPreview.primary_key})`"></option>
                                    <option x-show="csvPreview.unique_column" x-bind:disabled="!csvPreview.unique_column"
                                        value="unique" x-text="`Unique column (${csvPreview.unique_column})`"></option>
                                </select>
                            </label>
                        </div>

                        <div class="filament-spreadsheet-editor__csv-mapping">
                            <template x-for="header in csvPreview.headers" x-bind:key="header">
                                <label x-bind:class="{ 'is-skipped': !csvMapping[header] }">
                                    <span x-text="header" x-bind:title="header"></span>
                                    <select x-model="csvMapping[header]">
                                        <option value="">Do not import</option>
                                        <template x-for="column in csvTargets" x-bind:key="column.field">
                                            <option x-bind:value="column.field" x-text="column.label"></option>
                                        </template>
                                    </select>
                                </label>
                            </template>
                        </div>

                        <div class="filament-spreadsheet-editor__csv-summary">
                            <h4>Data preview</h4>
                            <span x-text="`Showing ${csvPreview.preview.length} of ${csvPreview.total_rows} rows`"></span>
                        </div>
                        <div class="filament-spreadsheet-editor__csv-preview" tabindex="0">
                            <table aria-label="CSV data preview">
                                <thead>
                                    <tr>
                                        <th scope="col">Line</th>
                                        <template x-for="header in csvPreview.headers" x-bind:key="header">
                                            <th scope="col" x-text="header" x-bind:class="{ 'is-skipped': !csvMapping[header] }"></th>
                                        </template>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="(row, index) in csvPreview.preview" x-bind:key="index">
                                        <tr>
                                            <td x-text="row.line"></td>
                                            <template x-for="header in csvPreview.headers" x-bind:key="header">
                                                <td x-text="displayValue(row[header])" x-bind:class="{ 'is-skipped': !csvMapping[header] }"></td>
                                            </template>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>

                        <div class="filament-spreadsheet-editor__csv-errors" role="alert" x-show="csvResult?.row_errors?.length">
                            <template x-for="(error, index) in (csvResult?.row_errors ?? [])" x-bind:key="index">
                                <p x-text="`Line ${error.line}, ${error.field} — ${(error.errors ?? []).join(' ')}`"></p>
                            </template>
                        </div>
                        <div class="filament-spreadsheet-editor__success" role="status" x-show="csvResult?.validated"
                            x-text="`${csvResult?.validated_rows ?? 0} rows passed validation. No changes saved.`"></div>
                        <p class="filament-spreadsheet-editor__notice" role="status" x-show="csvSelection.error || hasChanges"
                            x-text="csvSelection.error || 'Save or discard pending edits before applying the import.'"></p>
                        <label class="filament-spreadsheet-editor__csv-queue" x-show="csvLarge">
                            <input type="checkbox" x-model="csvQueue" />
                            <span x-text="`Queue import. Files over ${maxSyncImportRows} rows are validated by the worker before saving.`"></span>
                        </label>
                    </fieldset>
                    <div class="filament-spreadsheet-editor__csv-footer" x-show="!csvResult?.applied && !csvResult?.queued">
                        <button type="button" class="filament-spreadsheet-editor__secondary-action" x-show="!csvLarge"
                            x-bind:disabled="csvBusy || !!csvSelection.error" x-on:click="applyCsvImport(true)">
                            <x-filament::icon icon="heroicon-m-check-circle" />
                            <span x-text="csvValidating ? 'Validating…' : 'Validate without saving'"></span>
                        </button>
                        <button type="button" class="filament-spreadsheet-editor__save"
                            x-bind:disabled="csvBusy || !!csvSelection.error || (csvLarge && !csvQueue) || hasChanges || saving"
                            x-on:click="applyCsvImport()">
                            <x-filament::icon icon="heroicon-m-arrow-up-tray" />
                            <span x-text="csvImporting ? 'Importing…' : csvLarge ? 'Queue import' : 'Apply import'"></span>
                        </button>
                    </div>
                </div>
            </template>
        </div>
    </section>

    <div x-ref="grid" wire:ignore class="filament-spreadsheet-editor__grid"></div>
</div>
