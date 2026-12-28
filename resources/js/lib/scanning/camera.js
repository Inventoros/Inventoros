/**
 * Choices the camera scanner (Components/BarcodeScanner.vue) makes before it
 * opens the camera: which symbologies to look for, whether the browser's own
 * BarcodeDetector can do the job, how much of the frame the fallback decoder
 * reads, and whether to ask the camera for continuous focus.
 */

/**
 * Symbologies the scanner looks for, in BarcodeDetector's names: every one
 * a label from this app prints, plus UPC-E and Data Matrix found on bought-in
 * stock. Reading fewer symbologies is faster and gives fewer misreads.
 */
export const SCAN_FORMATS = ['code_128', 'code_39', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'qr_code', 'data_matrix'];

/**
 * What the app itself prints: the product barcode types and the QR labels.
 * The browser's detector is only used when it reads all of them.
 */
export const PRINTED_FORMATS = ['code_128', 'code_39', 'ean_13', 'ean_8', 'upc_a', 'qr_code'];

/** html5-qrcode's names for the same symbologies. */
const FALLBACK_NAMES = {
    code_128: 'CODE_128',
    code_39: 'CODE_39',
    ean_13: 'EAN_13',
    ean_8: 'EAN_8',
    upc_a: 'UPC_A',
    upc_e: 'UPC_E',
    qr_code: 'QR_CODE',
    data_matrix: 'DATA_MATRIX',
};

/** The fallback decoder refuses a scan box smaller than this, in pixels. */
export const MIN_REGION = 50;

/**
 * The scanner's formats that a detector reports it supports.
 *
 * @param {unknown} supported the result of BarcodeDetector.getSupportedFormats()
 * @returns {string[]}
 */
export function detectorFormats(supported) {
    const available = new Set(Array.isArray(supported) ? supported : []);

    return SCAN_FORMATS.filter((format) => available.has(format));
}

/**
 * The formats to give the browser's BarcodeDetector, or null when the
 * fallback decoder is to be used instead: the browser has no detector, it
 * cannot list its formats, or it cannot read every symbology the app prints.
 *
 * @param {object} scope where to look for BarcodeDetector (the window)
 * @returns {Promise<string[]|null>}
 */
export async function nativeDetectorFormats(scope = globalThis) {
    const Detector = scope?.BarcodeDetector;
    if (typeof Detector !== 'function' || typeof Detector.getSupportedFormats !== 'function') {
        return null;
    }

    let supported;
    try {
        supported = await Detector.getSupportedFormats();
    } catch {
        return null;
    }

    const formats = detectorFormats(supported);

    return PRINTED_FORMATS.every((format) => formats.includes(format)) ? formats : null;
}

/**
 * The scanner's formats as html5-qrcode format numbers.
 *
 * @param {Record<string, number>} supportedFormats html5-qrcode's Html5QrcodeSupportedFormats
 * @returns {number[]}
 */
export function fallbackFormats(supportedFormats) {
    return SCAN_FORMATS
        .map((format) => supportedFormats?.[FALLBACK_NAMES[format]])
        .filter((value) => Number.isInteger(value));
}

/**
 * The part of the camera view the fallback decoder reads: nearly the whole
 * width, so a long Code 128 label fits with pixels to spare for each bar,
 * and most of the height.
 *
 * @param {number} viewWidth the viewfinder's width in pixels
 * @param {number} viewHeight the viewfinder's height in pixels
 * @returns {{ width: number, height: number }}
 */
export function fallbackRegion(viewWidth, viewHeight) {
    const fit = (size, share) => Math.max(MIN_REGION, Math.floor((Number(size) || 0) * share));

    return { width: fit(viewWidth, 0.95), height: fit(viewHeight, 0.8) };
}

/**
 * The camera to ask for. The browser's detector reads the full frame, so it
 * gets a full HD stream; the fallback decoder runs in JavaScript on every
 * frame, so it gets less to keep phones responsive.
 *
 * @param {boolean} native whether the browser's detector will read it
 * @returns {MediaTrackConstraints}
 */
export function videoConstraints(native) {
    return native
        ? { facingMode: 'environment', width: { ideal: 1920 }, height: { ideal: 1080 } }
        : { facingMode: 'environment', width: { ideal: 1280 }, height: { ideal: 720 } };
}

/**
 * Constraints that turn on continuous autofocus, or null when the camera
 * does not offer it (most laptop cameras, fixed-focus phones).
 *
 * @param {MediaTrackCapabilities|null|undefined} capabilities the track's getCapabilities()
 * @returns {MediaTrackConstraints|null}
 */
export function focusConstraints(capabilities) {
    const modes = capabilities?.focusMode;

    return Array.isArray(modes) && modes.includes('continuous')
        ? { advanced: [{ focusMode: 'continuous' }] }
        : null;
}
