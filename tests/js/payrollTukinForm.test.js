import test from 'node:test';
import assert from 'node:assert/strict';
import { submitTukinIndices } from '../../resources/js/lib/tukinIndices.js';

test('submits using the React Inertia API even when transform returns void', () => {
    const data = {
        tahun: 2026,
        bulan: 12,
        indices: [
            { branch_code: '000', percentage: '100' },
            { branch_code: '001', percentage: 0 },
            { branch_code: '002', percentage: '' },
            { branch_code: '003', percentage: '95.25' },
        ],
    };
    let transform;
    let submissions = 0;
    const form = {
        transform(callback) { transform = callback; },
        put(url, options) {
            submissions++;
            assert.equal(url, '/payroll/tukin-indices');
            assert.deepEqual(options, { preserveScroll: true });
            assert.deepEqual(transform(data), {
                tahun: 2026,
                bulan: 12,
                indices: [data.indices[0], data.indices[1], data.indices[3]],
            });
        },
    };
    submitTukinIndices(form);
    assert.equal(submissions, 1);
    assert.equal(data.indices.length, 4);
});
