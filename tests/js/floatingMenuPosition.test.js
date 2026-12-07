import { test } from 'node:test';
import assert from 'node:assert/strict';
import { floatingMenuPosition } from '../../resources/js/lib/floatingMenuPosition.js';

for (const [width, height] of [[320, 568], [375, 667], [440, 956], [667, 375], [768, 1024], [1024, 768], [1440, 900]]) {
    test(`menu stays inside ${width} × ${height}, including screen edges`, () => {
        for (const right of [40, width / 2, width - 8]) {
            for (const top of [8, height / 2, height - 48]) {
                const menu = floatingMenuPosition({ right, top, bottom: top + 36 }, 280, { width, height });
                assert.ok(menu.left >= 12);
                assert.ok(menu.left + menu.width <= width - 12);
                assert.ok(menu.top >= 12);
                assert.ok(menu.top + Math.min(280, menu.maxHeight) <= height - 12);
            }
        }
    });
}

test('menu flips upwards near the bottom of the viewport', () => {
    const menu = floatingMenuPosition({ right: 360, top: 600, bottom: 636 }, 240, { width: 375, height: 667 });
    assert.ok(menu.top + 240 < 600);
});

test('visual viewport offsets are respected during pinch zoom', () => {
    const menu = floatingMenuPosition({ right: 480, top: 520, bottom: 556 }, 700, { width: 320, height: 480, left: 180, top: 120 });
    assert.ok(menu.left >= 192);
    assert.ok(menu.left + menu.width <= 488);
    assert.ok(menu.top >= 132);
    assert.ok(menu.top + menu.maxHeight <= 588);
});
