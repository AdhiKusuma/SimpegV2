import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

function pages(directory) {
    return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const file = path.join(directory, entry.name);
        return entry.isDirectory() ? pages(file) : file.endsWith('.jsx') ? [file] : [];
    });
}

const root = path.resolve(import.meta.dirname, '../../resources/js/Pages');
for (const file of pages(root)) {
    const source = fs.readFileSync(file, 'utf8');
    if (!source.includes('<MobileFilterGroup')) continue;
    test(`${path.relative(root, file)} uses the shared filter action row`, () => {
        assert.doesNotMatch(source, /simpeg-desktop-filter-apply/);
        assert.doesNotMatch(source, /simpeg-mobile-filter-apply/);
        assert.doesNotMatch(source, /simpeg-mobile-filter-actions/);
    });
}
