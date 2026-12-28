// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    MIN_REGION,
    PRINTED_FORMATS,
    SCAN_FORMATS,
    detectorFormats,
    fallbackRegion,
    focusConstraints,
    nativeDetectorFormats,
    videoConstraints,
} from '../../resources/js/lib/scanning/camera.js';

const detector = (supported) => {
    class FakeDetector {}
    FakeDetector.getSupportedFormats = async () => supported;

    return { BarcodeDetector: FakeDetector };
};

const everything = ['aztec', 'codabar', 'code_128', 'code_39', 'code_93', 'data_matrix', 'ean_13', 'ean_8', 'itf', 'pdf417', 'qr_code', 'upc_a', 'upc_e'];

test('the detector looks for the printed symbologies plus the other retail, carton and 2D codes', () => {
    assert.deepEqual(SCAN_FORMATS, [
        'code_128', 'code_39', 'code_93', 'codabar', 'itf',
        'ean_13', 'ean_8', 'upc_a', 'upc_e', 'qr_code', 'data_matrix',
    ]);
    for (const format of PRINTED_FORMATS) {
        assert.ok(SCAN_FORMATS.includes(format), format);
    }
});

test('only the scanner formats the detector supports are requested', () => {
    assert.deepEqual(detectorFormats(everything), SCAN_FORMATS);
    assert.deepEqual(detectorFormats(['qr_code', 'pdf417', 'ean_13']), ['ean_13', 'qr_code']);
    // ITF-14 carton codes, Code 93 and Codabar are asked for where supported.
    assert.deepEqual(detectorFormats(['itf', 'codabar', 'code_93', 'aztec']), ['code_93', 'codabar', 'itf']);
    assert.deepEqual(detectorFormats(undefined), []);
});

test('the browser detector is used when it reads every printed symbology', async () => {
    assert.deepEqual(await nativeDetectorFormats(detector(everything)), SCAN_FORMATS);
    // The extras are not needed: their absence does not rule it out.
    const extras = ['code_93', 'codabar', 'itf', 'upc_e', 'data_matrix'];
    const withoutExtras = everything.filter((f) => !extras.includes(f));
    assert.deepEqual(await nativeDetectorFormats(detector(withoutExtras)), PRINTED_FORMATS);
});

test('the fallback decoder is used when the detector misses a printed symbology', async () => {
    // A detector that reads QR codes only would stop 1D labels scanning.
    assert.equal(await nativeDetectorFormats(detector(['qr_code'])), null);
    assert.equal(await nativeDetectorFormats(detector(everything.filter((f) => f !== 'code_39'))), null);
});

test('the fallback decoder is used without a usable detector', async () => {
    assert.equal(await nativeDetectorFormats({}), null);
    assert.equal(await nativeDetectorFormats(undefined), null);
    assert.equal(await nativeDetectorFormats({ BarcodeDetector: class {} }), null);

    class Failing {}
    Failing.getSupportedFormats = async () => {
        throw new Error('not allowed');
    };
    assert.equal(await nativeDetectorFormats({ BarcodeDetector: Failing }), null);
});

test('the fallback decoder is not limited to some symbologies', () => {
    // It is the only reader on its browsers: ITF-14, PDF417, Aztec and the
    // rest must stay readable, so the scanner gives it no format list.
    const source = readFileSync(new URL('../../resources/js/Components/BarcodeScanner.vue', import.meta.url), 'utf8');
    assert.doesNotMatch(source, /formatsToSupport/);
});

test('the fallback decoder reads most of the view, more than the old 250 x 150 box', () => {
    const region = fallbackRegion(300, 200);
    assert.deepEqual(region, { width: 285, height: 160 });
    assert.ok(region.width > 250 && region.height > 150);

    // It grows with the view instead of stopping at a fixed size.
    assert.deepEqual(fallbackRegion(800, 600), { width: 760, height: 480 });
});

test('the fallback region never goes below the decoder minimum', () => {
    assert.deepEqual(fallbackRegion(40, 30), { width: MIN_REGION, height: MIN_REGION });
    assert.deepEqual(fallbackRegion(undefined, NaN), { width: MIN_REGION, height: MIN_REGION });
});

test('the browser detector gets a full HD rear camera, the fallback less', () => {
    assert.deepEqual(videoConstraints(true), { facingMode: 'environment', width: { ideal: 1920 }, height: { ideal: 1080 } });
    assert.deepEqual(videoConstraints(false), { facingMode: 'environment', width: { ideal: 1280 }, height: { ideal: 720 } });
});

test('continuous autofocus is asked for only when the camera offers it', () => {
    assert.deepEqual(focusConstraints({ focusMode: ['manual', 'single-shot', 'continuous'] }), { advanced: [{ focusMode: 'continuous' }] });
    assert.equal(focusConstraints({ focusMode: ['manual'] }), null);
    assert.equal(focusConstraints({}), null);
    assert.equal(focusConstraints(null), null);
    assert.equal(focusConstraints(undefined), null);
});
