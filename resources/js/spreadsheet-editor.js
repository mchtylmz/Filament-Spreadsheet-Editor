import { TabulatorFull as Tabulator } from 'tabulator-tables';
import { TabulatorSpreadsheetAdapter } from './adapters/tabulator.js';
import { csvTemplate, importMapping, initialMatch } from './core/csv-import.js';
import { saveChanges } from './core/save.js';
import { isTextEntryTarget, spreadsheetShortcut } from './core/shortcuts.js';

window.filamentSpreadsheetEditor = function filamentSpreadsheetEditor(config = {}) {
    return {
        adapter: null,
        hasChanges: false,
        saving: false,
        canUndo: false,
        canRedo: false,
        dirtyRowCount: 0,
        pendingChanges: [],
        saveResults: [],
        panelOpen: false,
        search: config.search ?? '',
        searchable: Boolean(config.dataUrl && config.columns?.some((column) => column.searchable)),
        csvPanelOpen: false,
        csvDelimiter: 'auto',
        csvFileName: '',
        csvValidating: false,
        csvUniqueColumn: config.importUniqueColumn,
        csvPrimaryKey: config.importPrimaryKey,
        csvTemplateKey: config.importUniqueColumn ? 'unique' : 'primary',
        csvPreviewing: false,
        csvImporting: false,
        csvPreview: null,
        csvMapping: {},
        csvMatchBy: 'primary',
        csvQueue: false,
        csvErrors: [],
        csvResult: null,
        csvImportEnabled: config.features?.csvImport === true,
        csvExportEnabled: config.features?.csvExport === true,
        maxSyncImportRows: config.maxSyncImportRows ?? 1000,
        rootElement: null,
        activationHandler: null,
        keydownHandler: null,
        beforeUnloadHandler: null,

        mount(element) {
            if ((config.adapter ?? 'tabulator') !== 'tabulator') {
                throw new Error(`Unsupported spreadsheet grid adapter [${config.adapter}].`);
            }

            this.rootElement = element.closest('.filament-spreadsheet-editor');
            this.adapter = new TabulatorSpreadsheetAdapter(element, config).mount(Tabulator);
            this.adapter.onChange(({
                hasChanges,
                changes,
                dirtyRowCount,
                canUndo,
                canRedo,
                lastChanged,
            }) => {
                this.hasChanges = hasChanges;
                this.pendingChanges = changes;
                this.dirtyRowCount = dirtyRowCount;
                this.canUndo = canUndo;
                this.canRedo = canRedo;

                if (lastChanged) {
                    this.saveResults = this.saveResults.filter((result) => (
                        String(result.id) !== String(lastChanged.rowId)
                        || result.field !== lastChanged.field
                    ));
                }
            });

            this.activationHandler = () => {
                window.filamentSpreadsheetEditorActive = this;
            };
            this.keydownHandler = (event) => this.handleKeydown(event);
            this.beforeUnloadHandler = (event) => this.handleBeforeUnload(event);
            this.rootElement?.addEventListener('pointerdown', this.activationHandler);
            this.rootElement?.addEventListener('focusin', this.activationHandler);
            window.addEventListener('keydown', this.keydownHandler);
            window.addEventListener('beforeunload', this.beforeUnloadHandler);

            window.filamentSpreadsheetEditorActive ??= this;
        },

        async saveAll() {
            if (!this.adapter || !this.hasChanges) {
                return;
            }

            this.saving = true;

            const changes = this.adapter.changes();
            this.$dispatch('filament-spreadsheet-editor:saving', { changes });

            try {
                const payload = await saveChanges(config, changes, {
                    fetcher: window.fetch.bind(window),
                    csrfToken: this.csrfToken(),
                });

                if (payload.mocked) {
                    this.adapter.clearChanges();
                } else {
                    this.adapter.applySaveResults(payload.results ?? []);
                }

                this.saveResults = payload.results ?? [];
                this.panelOpen = payload.has_errors === true || this.panelOpen;
                this.hasChanges = this.adapter.buffer.hasChanges();
                this.saving = false;
                this.$dispatch('filament-spreadsheet-editor:saved', { changes, response: payload });
            } catch (error) {
                this.saving = false;
                this.$dispatch('filament-spreadsheet-editor:save-failed', { changes, error });
            }
        },

        save() {
            return this.saveAll();
        },

        undo() {
            if (!this.adapter || !this.canUndo || this.saving) {
                return;
            }

            this.saveResults = [];
            this.adapter.clearResultClasses();
            this.adapter.undo();
        },

        redo() {
            if (!this.adapter || !this.canRedo || this.saving) {
                return;
            }

            this.saveResults = [];
            this.adapter.clearResultClasses();
            this.adapter.redo();
        },

        discardAll() {
            if (!this.adapter || !this.hasChanges || this.saving) {
                return;
            }

            this.adapter.discardAll();
            this.saveResults = [];
            this.panelOpen = false;
            this.$dispatch('filament-spreadsheet-editor:discarded');
        },

        reloadConflict(result) {
            this.adapter?.reloadCell(result);
            this.saveResults = this.saveResults.filter((item) => this.resultKey(item) !== this.resultKey(result));
        },

        canReloadConflict(result) {
            return result?.status === 'conflict' && Object.hasOwn(result, 'current');
        },

        resultFor(change) {
            return this.saveResults.find((result) => (
                String(result.id) === String(change.rowId)
                && result.field === change.field
            )) ?? null;
        },

        resultKey(result) {
            return `${result.id}:${result.field}`;
        },

        fieldLabel(field) {
            return config.columns?.find((column) => column.field === field)?.title ?? field;
        },

        displayValue(value) {
            if (value === null || value === undefined || value === '') {
                return 'Empty';
            }

            if (typeof value === 'boolean') {
                return value ? 'True' : 'False';
            }

            return String(value);
        },

        resultMessage(result) {
            if (!result) {
                return '';
            }

            if ((result.errors ?? []).length > 0) {
                return result.errors.join(' ');
            }

            if (result.status === 'conflict') {
                const current = Object.hasOwn(result, 'current')
                    ? ` Current value: ${this.displayValue(result.current)}.`
                    : '';

                return (result.message ?? 'This cell changed on the server.') + current;
            }

            if (result.status === 'forbidden') {
                return 'You are not allowed to edit this cell.';
            }

            if (result.committed === false) {
                return 'The batch was not committed.';
            }

            return '';
        },

        exportCsv(allConfiguredColumns = false) {
            if (!config.features?.csvExport || !config.exportUrl) {
                return;
            }

            window.location.assign(this.adapter.csvExportUrl(allConfiguredColumns));
        },

        downloadTemplate() {
            const csv = csvTemplate(config, this.csvTemplateKey, this.csvDelimiter);
            const link = document.createElement('a');
            link.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
            link.download = 'spreadsheet-template.csv';
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        },

        resetCsv() {
            this.csvErrors = [];
            this.csvResult = null;
            this.csvPreview = null;
            this.csvQueue = false;
            this.csvMapping = {};
            this.csvFileName = '';
        },

        get csvBusy() {
            return this.csvPreviewing || this.csvImporting || this.csvValidating;
        },

        get csvLarge() {
            return this.csvPreview?.total_rows > this.maxSyncImportRows;
        },

        get csvSelection() {
            return this.csvPreview ? importMapping(this.csvPreview, this.csvMapping, this.csvMatchBy)
                : { fields: {}, error: '', count: 0 };
        },

        get csvTargets() {
            const key = this.csvMatchBy === 'unique' ? this.csvPreview?.unique_column : this.csvPreview?.primary_key;
            return (this.csvPreview?.columns ?? []).filter((column) => column.editable || column.field === key);
        },

        changeMatchBy(value) {
            this.csvMatchBy = value;
            const targets = this.csvTargets.map((column) => column.field);
            for (const header of this.csvPreview.headers) {
                const suggestion = this.csvPreview.suggested_mapping[header];
                if (!targets.includes(this.csvMapping[header])) {
                    this.csvMapping[header] = targets.includes(suggestion) ? suggestion : '';
                }
            }
        },

        async previewCsv(file) {
            if (!file || this.csvBusy || !config.features?.csvImport || !config.importPreviewUrl) {
                return;
            }

            this.resetCsv();
            this.csvFileName = file.name;
            this.csvPreviewing = true;
            this.csvPanelOpen = true;
            const body = new FormData();
            body.append('file', file);
            body.append('delimiter', this.csvDelimiter);

            try {
                const response = await window.fetch(config.importPreviewUrl, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken(),
                    },
                    body,
                });
                const payload = await response.json();

                if (!response.ok || payload.has_errors) {
                    this.csvErrors = Object.values(payload.errors ?? [payload.message || 'The CSV preview failed.']).flat();

                    return;
                }

                this.csvPreview = payload;
                this.csvMapping = Object.fromEntries(payload.headers.map((header) => [header, payload.suggested_mapping[header] ?? '']));
                this.changeMatchBy(initialMatch(payload));
                this.csvQueue = this.csvLarge;
                this.csvPanelOpen = true;
            } catch (error) {
                this.csvErrors = [error.message ?? 'The CSV preview failed.'];
            } finally {
                this.csvPreviewing = false;
            }
        },

        async applyCsvImport(validateOnly = false) {
            if (!this.csvPreview || this.csvBusy || this.csvSelection.error || this.csvResult?.queued
                || this.csvResult?.applied || (this.csvLarge && (validateOnly || !this.csvQueue))
                || (!validateOnly && (this.hasChanges || this.saving))) {
                return;
            }

            this.csvImporting = !validateOnly;
            this.csvValidating = validateOnly;
            this.csvErrors = [];
            this.csvResult = null;

            try {
                const response = await window.fetch(config.importApplyUrl, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken(),
                    },
                    body: JSON.stringify({
                        import_token: this.csvPreview.import_token,
                        mapping: this.csvSelection.fields,
                        validate_only: validateOnly,
                        match_by: this.csvMatchBy,
                        queue: !validateOnly && this.csvLarge && this.csvQueue,
                    }),
                });
                const payload = await response.json();

                this.csvErrors = Object.values(payload.errors ?? {}).flat();
                if (!response.ok && this.csvErrors.length === 0) {
                    this.csvErrors = [payload.message || 'The CSV request failed.'];
                }
                if (!response.ok) {
                    return;
                }

                this.csvResult = payload;
                if (payload.applied && !this.hasChanges) {
                    await this.adapter.refreshData();
                }
            } catch (error) {
                this.csvErrors = [error.message ?? 'The CSV import failed.'];
            } finally {
                this.csvImporting = false;
                this.csvValidating = false;
            }
        },

        csrfToken() {
            return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
        },

        handleKeydown(event) {
            if (window.filamentSpreadsheetEditorActive !== this) {
                return;
            }

            const target = event.target;
            const action = spreadsheetShortcut(event);

            if (!action) {
                return;
            }

            if (isTextEntryTarget(target)) {
                if (action !== 'save' || !this.rootElement?.contains(target)) {
                    return;
                }

                event.preventDefault();
                target.blur();
                queueMicrotask(() => this.saveAll());

                return;
            }

            event.preventDefault();

            if (action === 'save') {
                this.saveAll();

                return;
            }

            if (action === 'redo') {
                this.redo();
            } else {
                this.undo();
            }
        },

        handleBeforeUnload(event) {
            if (!this.hasChanges) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        },

        destroy() {
            this.rootElement?.removeEventListener('pointerdown', this.activationHandler);
            this.rootElement?.removeEventListener('focusin', this.activationHandler);
            window.removeEventListener('keydown', this.keydownHandler);
            window.removeEventListener('beforeunload', this.beforeUnloadHandler);

            if (window.filamentSpreadsheetEditorActive === this) {
                window.filamentSpreadsheetEditorActive = null;
            }

            this.adapter?.destroy();
            this.adapter = null;
        },
    };
};
