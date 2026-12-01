import assert from 'node:assert/strict';
import test from 'node:test';
import { componentUnits } from '../../resources/js/lib/workOrder.js';

test('a partial completion asks for the units the server takes', () => {
    // 1.4 per unit, 23 planned (32.2 in all), 15 produced: exactly 21.
    assert.equal(componentUnits(32.2, 15, 23), 21);
    assert.equal(componentUnits(100, 55, 100), 55);
    assert.equal(componentUnits(2.5, 1, 1), 3);
    assert.equal(componentUnits(10, 0, 5), 0);
    assert.equal(componentUnits(10, 5, 0), 0);
});

test('it agrees with whole-number arithmetic everywhere', () => {
    for (let planned = 1; planned <= 40; planned++) {
        for (let perUnit = 1; perUnit <= 300; perUnit += 7) {
            for (let produced = 1; produced <= planned; produced++) {
                const hundredths = perUnit * planned * produced;
                const exact = Number((BigInt(hundredths) + BigInt(100 * planned) - 1n) / BigInt(100 * planned));
                assert.equal(componentUnits((perUnit * planned) / 100, produced, planned), exact);
            }
        }
    }
});
