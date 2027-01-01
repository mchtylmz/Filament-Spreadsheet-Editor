const separators = { comma: ',', semicolon: ';', tab: '\t' };

export function csvTemplate(config, matchBy, delimiter) {
    const key = matchBy === 'unique' ? config.importUniqueColumn : config.importPrimaryKey;
    const fields = new Set([key, ...config.columns.filter((column) => column.editable).map((column) => column.field)]);
    const header = [...fields].filter(Boolean).map((field) => {
        const safe = /^\s*[=+@-]/.test(field) ? "'" + field : field;
        return '"' + safe.replaceAll('"', '""') + '"';
    });

    return '\uFEFF' + header.join(separators[delimiter] ?? ',') + '\r\n';
}

export function initialMatch(preview) {
    const fields = Object.values(preview.suggested_mapping ?? {});

    return preview.unique_column && (fields.includes(preview.unique_column) || !fields.includes(preview.primary_key))
        ? 'unique' : 'primary';
}

export function importMapping(preview, mapping, matchBy) {
    const key = matchBy === 'unique' ? preview.unique_column : preview.primary_key;
    const editable = new Set(preview.columns.filter((column) => column.editable).map((column) => column.field));
    const entries = preview.headers
        .map((header) => [header, mapping[header]])
        .filter(([, field]) => field && (field === key || editable.has(field)));
    const targets = entries.map(([, field]) => field);
    let error = '';

    if (!targets.includes(key)) {
        error = `Map a column to ${key} to identify existing records.`;
    } else if (targets.length !== new Set(targets).size) {
        error = 'Choose a different destination for each column.';
    } else if (targets.length < 2) {
        error = 'Map at least one editable column to update.';
    }

    return { fields: Object.fromEntries(entries), error, count: entries.length };
}
