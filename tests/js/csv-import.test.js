import test from 'node:test';
import assert from 'node:assert/strict';
import { csvTemplate, importMapping, initialMatch } from '../../resources/js/core/csv-import.js';

const columns = [
    { field: 'sku', editable: false },
    { field: 'name', editable: true },
    { field: 'price', editable: true },
    { field: 'internal_cost', editable: false },
];
const preview = {
    primary_key: 'id',
    unique_column: 'sku',
    columns,
    headers: ['ID', 'SKU', 'Name', 'Cost', 'Other'],
    suggested_mapping: { ID: 'id', SKU: 'sku', Name: 'name' },
};

test('templates include one match key and only the editable columns', () => {
    const config = { columns, importPrimaryKey: 'product_id', importUniqueColumn: 'sku' };

    assert.equal(csvTemplate(config, 'unique', 'auto'), '\uFEFF"sku","name","price"\r\n');
    assert.equal(csvTemplate(config, 'primary', 'semicolon'), '\uFEFF"product_id";"name";"price"\r\n');
    assert.equal(csvTemplate(config, 'unique', 'tab'), '\uFEFF"sku"\t"name"\t"price"\r\n');
});

test('templates escape quoted and formula-like headers', () => {
    const config = { columns: [{ editable: true, field: '=x"y' }], importPrimaryKey: 'id' };
    assert.equal(csvTemplate(config, 'primary', 'comma'), '\uFEFF"id","\'=x""y"\r\n');
});

test('uses the key present in the file and prefers a mapped unique key when both exist', () => {
    assert.equal(initialMatch(preview), 'unique');
    assert.equal(initialMatch({ ...preview, suggested_mapping: { ID: 'id' } }), 'primary');
    assert.equal(initialMatch({ ...preview, unique_column: null }), 'primary');
});

test('drops skipped, read-only and inactive match fields from the submitted mapping', () => {
    const mapping = { ...preview.suggested_mapping, Cost: 'internal_cost', Other: '' };
    assert.deepEqual(importMapping(preview, mapping, 'unique'), {
        fields: { SKU: 'sku', Name: 'name' }, error: '', count: 2,
    });
    assert.deepEqual(importMapping(preview, mapping, 'primary').fields, { ID: 'id', Name: 'name' });
});

test('blocks missing keys, duplicate destinations and imports with no writable values', () => {
    assert.match(importMapping(preview, { Name: 'name' }, 'unique').error, /sku/);
    assert.match(importMapping(preview, { ID: 'id' }, 'primary').error, /editable/);
    assert.match(importMapping(preview, { ID: 'id', Name: 'name', Other: 'name' }, 'primary').error, /different/);
});
