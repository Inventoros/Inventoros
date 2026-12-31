<script setup>
// The scan station: one keyboard-wedge-first screen for every workflow.
//
// The scan field keeps focus; a scanner types the code and presses Enter.
// Commands (CMD:...) and typed shorthands (x12, +5, -3, Enter, Esc, F8, F9)
// drive everything, so no mouse is ever needed. Each scan is posted with its
// own client id (kept across retries and resends), so a retry after a network
// error can never apply twice.
//
// The page reads scans from its own field only. It does not use
// useBarcodeWedge (the window-level listener other pages use), so a scan is
// never handled twice.
import AppLayout from '@/Layouts/AppLayout.vue';
import Button from '@/Components/ui/Button.vue';
import TableViewport from '@/Components/ui/TableViewport.vue';
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Camera, ClipboardCheck, EyeOff, History, Home, QrCode, Trash2, Undo2, Volume2, VolumeX, CheckCircle2 } from '@lucide/vue';
import { duplicateFilter, isCommand, parseCommand, parseQuantity } from '@/lib/scanning/commands';
import { abandonStep, cancelAction, isAbandonable, unitsOnLines } from '@/lib/scanning/abandon';
import { openedFeedback } from '@/lib/scanning/opened';
import { toneFor, undoTarget } from '@/lib/scanning/history';
import { pickUnit } from '@/lib/scanning/pickUnit';
import { awaitsReceiveLocation } from '@/lib/scanning/receive';
import { completePayload, offersRecordSerials, recordedSerialText } from '@/lib/scanning/recordSerials';
import { createSender } from '@/lib/scanning/sender';
import { offersUnreadable, unreadableRequest, unreadableRetry } from '@/lib/scanning/unreadable';
import { setSoundEnabled, signal, soundEnabled } from '@/lib/scanning/feedback';

const BarcodeScannerModal = defineAsyncComponent(() => import('@/Components/BarcodeScannerModal.vue'));

const { t } = useI18n();

const props = defineProps({
    workflows: { type: Array, default: () => [] },
    canReceiveBlind: { type: Boolean, default: false },
    canReceivePo: { type: Boolean, default: false },
    canVerifyWithoutSerial: { type: Boolean, default: false },
    reasons: { type: Array, default: () => [] },
    urls: { type: Object, required: true },
});

const DOCUMENT_WORKFLOWS = { pick: ['order'], verify: ['order', 'shipment'], count: ['stock_audit'], receive: ['purchase_order'] };
const EXPECT = { pick: 'order', verify: 'order', count: 'stock_audit', receive: 'purchase_order' };
const ITEM_WORKFLOWS = ['receive', 'pick', 'verify', 'count'];

const root = ref(null);
const workflow = ref(null);
const session = ref(null);
const history = ref([]);
const poLines = ref([]);
const audit = ref(null);
const finished = ref(null);
const result = ref(null);
const rescan = ref([]);
// What refused the finish whose units are listed: a pick ('pick') or "Record
// scanned serials" at Verify ('record').
const rescanKind = ref('pick');
const code = ref('');
const input = ref(null);
const busy = ref(false);
const sound = ref(soundEnabled());
const camera = ref(false);
// The session id Abandon is armed for: a second Abandon discards it, anything else disarms.
const abandonArmed = ref(null);
// The verify scan refused for want of its serial, as { url, payload }: Unreadable
// sends it again with serial_unreadable. Anything else scanned clears it.
const unreadable = ref(null);
const status = reactive({ kind: 'info', text: '' });

const blank = () => ({
    product: null,
    variant: null,
    serial: null,
    batch: null,
    // 'serial' or 'batch' while a tracked pick line waits for its unit
    awaitUnit: null,
    location: null,
    toLocation: null,
    quantity: 1,
    quantitySet: false,
    sign: 1,
    reason: 'manual',
    reset: false,
});
const pending = reactive(blank());

// ---------- display ----------

const workflowLabel = (name) => t(`scanStation.workflows.${name}`);
const reasonLabel = (name) => t(`scanStation.reasons.${name}`);
const outcomeLabel = (name) => t(`scanStation.outcomes.${name}`);

const prompt = computed(() => {
    const w = workflow.value;
    if (w === null) return t('scanStation.station.menuPrompt');
    if (finished.value) return t('scanStation.prompts.finished');

    switch (w) {
        case 'receive':
            if (!session.value) return t('scanStation.prompts.receiveDocument');
            if (awaitsReceiveLocation({ reference: session.value.reference, location: pending.location })) return t('scanStation.prompts.receiveLocation');
            return t('scanStation.prompts.receiveItem');
        case 'identify':
            return t('scanStation.prompts.identify');
        case 'locate':
            return t('scanStation.prompts.locate');
        case 'move':
            if (!pending.location) return t('scanStation.prompts.moveFrom');
            if (!pending.product) return t('scanStation.prompts.moveItem');
            return t('scanStation.prompts.moveTo');
        case 'adjust':
            return pending.product ? t('scanStation.prompts.adjustConfirm') : t('scanStation.prompts.adjustItem');
        case 'pick':
            if (!session.value) return t('scanStation.prompts.pickDocument');
            if (!pending.location) return t('scanStation.prompts.pickLocation');
            if (pending.awaitUnit === 'serial') return t('scanStation.prompts.pickSerial', { item: itemLabel(pending.product, pending.variant) });
            if (pending.awaitUnit === 'batch') return t('scanStation.prompts.pickBatch', { item: itemLabel(pending.product, pending.variant) });
            return t('scanStation.prompts.pickItem');
        case 'verify':
            return session.value ? t('scanStation.prompts.verifyItem') : t('scanStation.prompts.verifyDocument');
        case 'count':
            return session.value ? t('scanStation.prompts.countItem') : t('scanStation.prompts.countDocument');
        default:
            return '';
    }
});

const itemLabel = (product, variant) =>
    product ? `${variant?.sku || product.sku}${variant ? ` ${variant.title}` : ''} ${product.name}`.trim() : '';
const locationLabel = (location) => (location ? location.code || location.name : '');

const chips = computed(() => {
    const list = [];
    if (session.value?.reference) list.push({ key: 'document', label: t('scanStation.station.document'), value: session.value.reference.label });
    if (pending.location) {
        list.push({
            key: 'location',
            label: workflow.value === 'move' ? t('scanStation.station.from') : t('scanStation.station.location'),
            value: locationLabel(pending.location),
        });
    }
    if (pending.product) list.push({ key: 'item', label: t('scanStation.station.item'), value: itemLabel(pending.product, pending.variant) });
    if (pending.toLocation) list.push({ key: 'to', label: t('scanStation.station.to'), value: locationLabel(pending.toLocation) });
    if (workflow.value && !['identify', 'locate'].includes(workflow.value)) {
        list.push({ key: 'quantity', label: t('scanStation.station.quantity'), value: String(pending.quantity), strong: pending.quantitySet });
    }
    if (workflow.value === 'adjust') {
        list.push({ key: 'direction', label: t('scanStation.station.direction'), value: pending.sign > 0 ? '+' : '-', strong: true });
        list.push({ key: 'reason', label: t('scanStation.station.reason'), value: reasonLabel(pending.reason) });
    }
    if (pending.reset) list.push({ key: 'recount', label: t('scanStation.commands.labels.RECOUNT'), value: '0', strong: true });
    return list;
});

const lines = computed(() => session.value?.lines ?? []);

// What a pick line records: 'serial', 'batch' or null (untracked, variant or kit).
const trackingFor = (product, variant) =>
    lines.value.find((line) => line.product_id === product?.id && (line.variant_id ?? null) === (variant?.id ?? null))?.tracking ?? null;

const unitsText = (units) => (units ?? []).map((unit) => (unit.serial ? unit.serial : `${unit.batch} x ${unit.quantity}`)).join(', ');

const STATUS_CLASSES = {
    info: 'border-border-strong bg-surface-sunken text-text-primary',
    success: 'border-status-success bg-status-success-soft text-status-success',
    recorded: 'border-status-success bg-status-success-soft text-status-success',
    held: 'border-status-warning bg-status-warning-soft text-status-warning',
    error: 'border-status-danger bg-status-danger-soft text-status-danger',
};
const statusClass = computed(() => STATUS_CLASSES[status.kind] ?? STATUS_CLASSES.info);

const OUTCOME_CLASSES = {
    applied: 'bg-status-success-soft text-status-success',
    recorded: 'bg-status-success-soft text-status-success',
    held: 'bg-status-warning-soft text-status-warning',
    refused: 'bg-status-danger-soft text-status-danger',
    lookup: 'bg-surface-sunken text-text-secondary',
};
const outcomeClass = (outcome) => OUTCOME_CLASSES[outcome] ?? OUTCOME_CLASSES.lookup;

function say(kind, text) {
    status.kind = kind;
    status.text = text;
    signal(kind, { sound: sound.value });
}

function toggleSound() {
    sound.value = !sound.value;
    setSoundEnabled(sound.value);
    focusInput();
}

// ---------- focus: the scan field keeps it ----------

// Focus goes back to the scan field unless the operator deliberately moved it
// elsewhere: into a dialog (the camera, an expanded table) or out of the
// station (the sidebar, the search box), so keyboard users are never trapped.
function shouldRefocus() {
    if (camera.value || !input.value) return false;
    const active = document.activeElement;
    if (!active || active === document.body) return true;
    if (active === input.value) return false;
    if (active.closest('dialog, [role="dialog"]')) return false;

    return Boolean(root.value?.contains(active));
}

function focusInput() {
    nextTick(() => {
        if (shouldRefocus()) input.value.focus({ preventScroll: true });
    });
}

let blurTimer = null;
function onBlur() {
    clearTimeout(blurTimer);
    blurTimer = setTimeout(focusInput, 120);
}

const onVisibility = () => {
    if (document.visibilityState === 'visible') focusInput();
};

onMounted(() => {
    input.value?.focus({ preventScroll: true });
    document.addEventListener('visibilitychange', onVisibility);
});

onBeforeUnmount(() => {
    clearTimeout(blurTimer);
    document.removeEventListener('visibilitychange', onVisibility);
});

// ---------- input queue: scans are handled strictly in order ----------

const queue = [];
let running = false;
const isBounce = duplicateFilter(300);

function onKeydown(event) {
    if (event.key === 'Enter') {
        event.preventDefault();
        const text = code.value;
        code.value = '';
        enqueue(text);
    } else if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        code.value = '';
        enqueue('CMD:CANCEL', false);
    } else if (event.key === 'F8') {
        event.preventDefault();
        enqueue('CMD:UNDO', false);
    } else if (event.key === 'F9') {
        event.preventDefault();
        enqueue('CMD:DONE', false);
    }
}

function enqueue(text, debounce = true) {
    const trimmed = String(text ?? '').trim();

    // A scanner that bounces sends the same code twice within milliseconds.
    // Keys (Esc, F8, F9) and buttons are never debounced.
    const bounce = isBounce(trimmed);
    if (debounce && bounce) {
        return;
    }

    queue.push(trimmed);
    if (!running) drain();
}

// Queue a button's action behind the scans already waiting.
function enqueueAction(action) {
    queue.push(action);
    if (!running) drain();
}

async function drain() {
    running = true;
    busy.value = true;
    while (queue.length > 0) {
        const next = queue.shift();
        try {
            // A button's action is queued as a function, so it waits its turn.
            await (typeof next === 'function' ? next() : handle(next));
        } catch (error) {
            failure(error);
        }
    }
    busy.value = false;
    running = false;
    focusInput();
}

function failure(error) {
    const response = error?.response;
    if (!response) {
        say('error', t('scanStation.station.networkError'));
    } else if (response.status === 403) {
        say('error', response.data?.message || t('scanStation.station.forbidden'));
    } else {
        say('error', response.data?.message || t('scanStation.station.networkError'));
    }
}

// ---------- dispatch ----------

async function handle(text) {
    // Anything but a second Abandon (or Esc, handled in cancel()) disarms it.
    const parsed = isCommand(text) ? parseCommand(text) : null;
    if (parsed?.name !== 'abandon' && parsed?.name !== 'cancel') {
        abandonArmed.value = null;
    }
    // Unreadable only follows the refusal it answers.
    if (parsed?.name !== 'unreadable') {
        unreadable.value = null;
    }

    if (text === '') {
        return confirm();
    }

    if (isCommand(text)) {
        const command = parseCommand(text);
        if (!command) {
            return say('error', t('scanStation.station.unknownCommand', { code: text }));
        }
        return runCommand(command);
    }

    const quantity = parseQuantity(text);
    if (quantity) {
        pending.quantity = quantity.quantity;
        pending.quantitySet = true;
        if (quantity.sign !== null && workflow.value === 'adjust') pending.sign = quantity.sign;
        return say('info', t('scanStation.station.quantitySet', { qty: (quantity.sign === -1 ? '-' : '') + quantity.quantity }));
    }

    if (workflow.value === null) {
        const index = /^[1-9]$/.test(text) ? Number(text) - 1 : -1;
        if (index >= 0 && index < props.workflows.length) {
            return selectWorkflow(props.workflows[index]);
        }
        return say('error', t('scanStation.station.menuPrompt'));
    }

    return handleCode(text);
}

async function runCommand(command) {
    switch (command.name) {
        case 'confirm':
            return confirm();
        case 'cancel':
            return cancel();
        case 'undo':
            return undoLast();
        case 'done':
            return done();
        case 'abandon':
            return abandon();
        case 'unreadable':
            return verifyUnreadable();
        case 'home':
            return goHome();
        case 'mode':
            return selectWorkflow(command.value);
        case 'qty':
            pending.quantity = command.value;
            pending.quantitySet = true;
            return say('info', t('scanStation.station.quantitySet', { qty: command.value }));
        case 'add':
            pending.sign = 1;
            return say('info', t('scanStation.station.directionAdd'));
        case 'remove':
            pending.sign = -1;
            return say('info', t('scanStation.station.directionRemove'));
        case 'reason':
            pending.reason = command.value;
            return say('info', t('scanStation.station.reasonSet', { reason: reasonLabel(command.value) }));
        case 'recount':
            pending.reset = true;
            return say('info', t('scanStation.station.recountArmed'));
        default:
            return say('error', t('scanStation.station.unknownCommand', { code: command.name }));
    }
}

function resetPending(keep = []) {
    const fresh = blank();
    for (const key of Object.keys(fresh)) {
        if (!keep.includes(key)) pending[key] = fresh[key];
    }
}

function goHome(announce = true) {
    workflow.value = null;
    session.value = null;
    abandonArmed.value = null;
    unreadable.value = null;
    history.value = [];
    poLines.value = [];
    audit.value = null;
    finished.value = null;
    result.value = null;
    rescan.value = [];
    resetPending();
    status.kind = 'info';
    status.text = '';
    if (announce) signal('info', { sound: sound.value });
}

async function selectWorkflow(name) {
    if (!props.workflows.includes(name)) {
        return say('error', t('scanStation.station.notAllowed'));
    }

    goHome(false);
    workflow.value = name;

    const needsDocument = name in DOCUMENT_WORKFLOWS && !(name === 'receive' && !props.canReceivePo);
    if (!needsDocument) {
        await openSession(null, null);
    }

    say('info', workflowLabel(name));
}

async function openSession(type, id) {
    const { data } = await axios.post(props.urls.sessions, {
        workflow: workflow.value,
        document_type: type,
        document_id: id,
    });
    finished.value = null;
    applyState(data);

    return data;
}

function applyState(data) {
    if (data.session) session.value = data.session;
    if (data.history) history.value = data.history;
    poLines.value = data.purchase_order_lines ?? [];
    audit.value = data.audit ?? null;
}

async function resolve(text) {
    try {
        const { data } = await axios.post(props.urls.resolve, {
            code: text,
            expect: !session.value || workflow.value === 'receive' ? EXPECT[workflow.value] ?? null : null,
            session_id: session.value?.id ?? null,
        });
        return data;
    } catch (error) {
        if (error?.response?.status === 404) {
            say('error', error.response.data?.message || t('scanStation.station.unknownCommand', { code: text }));
            return null;
        }
        throw error;
    }
}

async function handleCode(text) {
    const found = await resolve(text);
    if (['identify', 'locate'].includes(workflow.value) && session.value?.urls?.show) {
        // The lookup was logged in the session: refresh its history.
        axios.get(session.value.urls.show).then(({ data }) => applyState(data)).catch(() => {});
    }
    if (!found) return;

    const w = workflow.value;
    const documentTypes = DOCUMENT_WORKFLOWS[w] ?? [];

    if (['purchase_order', 'order', 'shipment', 'stock_audit'].includes(found.type)) {
        if (!documentTypes.includes(found.type)) {
            return say('error', `${found.document.label}: ${prompt.value}`);
        }
        resetPending();
        const opened = await openSession(found.type, found.document.id);
        const feedback = openedFeedback({
            label: found.document.label,
            prompt: prompt.value,
            hold: opened?.hold,
            abandonHint: t('scanStation.station.heldPickHint'),
        });
        return say(feedback.kind, feedback.text);
    }

    if (found.type === 'location') {
        return onLocation(found);
    }

    if (found.type === 'product') {
        return onProduct(found);
    }

    return say('error', prompt.value);
}

async function onLocation(found) {
    const location = found.location;

    switch (workflow.value) {
        case 'identify':
        case 'locate':
            result.value = { type: 'location', location, contents: found.contents };
            return say('success', locationLabel(location));
        case 'move':
            if (!pending.location || !pending.product) {
                pending.location = location;
                return say('info', `${t('scanStation.station.from')}: ${locationLabel(location)}`);
            }
            pending.toLocation = location;
            return confirm();
        case 'receive':
        case 'adjust':
        case 'pick':
            pending.location = location;
            return say('info', `${t('scanStation.station.location')}: ${locationLabel(location)}`);
        default:
            // Verify and count take no location: say what it is, keep nothing.
            return say('info', `${t('scanStation.station.location')}: ${locationLabel(location)}`);
    }
}

async function onProduct(found) {
    const w = workflow.value;

    if (w === 'identify' || w === 'locate') {
        result.value = { type: 'product', product: found.product, variant: found.variant, batch: found.batch, serial: found.serial, details: found.details };
        return say('success', itemLabel(found.product, found.variant));
    }

    if (ITEM_WORKFLOWS.includes(w) && !session.value) {
        return say('error', prompt.value);
    }

    pending.product = found.product;
    pending.variant = found.variant;

    if (w === 'adjust') {
        return say('info', `${itemLabel(found.product, found.variant)}. ${t('scanStation.prompts.adjustConfirm')}`);
    }

    if (w === 'move') {
        if (!pending.location) {
            pending.product = null;
            pending.variant = null;
            return say('error', t('scanStation.prompts.moveFrom'));
        }
        return say('info', `${itemLabel(found.product, found.variant)}. ${t('scanStation.prompts.moveTo')}`);
    }

    if (w === 'pick' && !pending.location) {
        return say('error', t('scanStation.prompts.pickLocation'));
    }

    // A serial- or batch-tracked pick line records the unit picked: a product
    // barcode alone waits for the serial or batch number.
    if (w === 'pick') {
        const unit = pickUnit(found, trackingFor(found.product, found.variant));
        pending.serial = unit.serial;
        pending.batch = unit.batch;
        pending.awaitUnit = unit.awaitUnit;
        if (unit.awaitUnit) {
            return say('info', prompt.value);
        }
    }

    if (w === 'verify') {
        pending.serial = found.serial ?? null;
        pending.batch = found.batch ?? null;
    }

    if (w === 'receive' && awaitsReceiveLocation({ reference: session.value.reference, location: pending.location, variant: found.variant })) {
        return say('error', t('scanStation.prompts.receiveLocation'));
    }

    return commit();
}

// ---------- commit, confirm, undo, done ----------

async function commit() {
    const payload = {
        code: pending.product ? pending.serial?.serial_number || pending.batch?.batch_number || pending.variant?.sku || pending.product.sku : null,
        product_id: pending.product?.id ?? null,
        variant_id: pending.variant?.id ?? null,
        serial_id: pending.serial?.id ?? null,
        batch_id: pending.batch?.id ?? null,
        location_id: pending.location?.id ?? null,
        to_location_id: pending.toLocation?.id ?? null,
        quantity: workflow.value === 'adjust' ? pending.sign * pending.quantity : pending.quantity,
        type: workflow.value === 'adjust' ? pending.reason : null,
        reset: pending.reset,
    };

    const url = session.value.urls.scans;
    const data = await sender.send(JSON.stringify([url, payload]), (clientId) => axios.post(url, { ...payload, client_id: clientId }).then((r) => r.data));

    rescan.value = [];
    applyState(data);
    announce(data);
    unreadable.value = workflow.value === 'verify' ? unreadableRetry(data.scan, url, payload) : null;

    // The location stays for the next item (receiving into one bin, picking
    // from one bin); everything item-specific is cleared.
    const keep = ['receive', 'pick'].includes(workflow.value) ? ['location', 'reason', 'sign'] : ['reason', 'sign'];
    resetPending(keep);
}

// One sender for the page: a pending scan keeps its client id across retries
// and resends, and the session is refetched after a network failure.
const sender = createSender({
    refresh: async () => {
        const show = session.value?.urls?.show;
        if (!show) return;
        const { data } = await axios.get(show);
        applyState(data);
    },
});

function announce(data) {
    const scan = data.scan;
    if (!scan) return;
    const kind = toneFor(scan.outcome);
    if (data.duplicate) {
        return say(kind, `${t('scanStation.station.duplicate')} ${scan.message ?? ''}`.trim());
    }
    say(kind, scan.message ?? outcomeLabel(scan.outcome));
}

async function confirm() {
    const w = workflow.value;

    if (w === 'receive' && !session.value && props.canReceiveBlind) {
        await openSession(null, null);
        return say('info', prompt.value);
    }

    if (w === 'adjust' && pending.product) {
        return commit();
    }

    if (w === 'move' && pending.location && pending.product && pending.toLocation) {
        return commit();
    }

    return say('error', t('scanStation.station.nothingPending'));
}

// Esc and CMD:CANCEL only drop the pending scan. They never discard a session.
async function cancel() {
    const step = abandonStep(abandonArmed.value, session.value?.id ?? null, 'cancel');
    abandonArmed.value = step.armed;
    if (step.action === 'kept') {
        return say('info', t('scanStation.station.abandonKept'));
    }

    const hadPending = pending.product || pending.location || pending.toLocation || pending.quantitySet || pending.reset;
    switch (cancelAction({ hadPending: Boolean(hadPending), abandonable: isAbandonable(session.value, workflow.value) })) {
        case 'drop':
            resetPending();
            return say('info', t('scanStation.station.cancelled'));
        case 'nothing':
            return say('info', t('scanStation.station.nothingToCancel'));
        default:
            return goHome();
    }
}

// Discarding a session takes two Abandon commands in a row; there is no
// dialog, so it works from a scanner.
async function abandon() {
    if (!isAbandonable(session.value, workflow.value)) {
        abandonArmed.value = null;
        return say('error', t('scanStation.station.nothingToAbandon'));
    }

    const step = abandonStep(abandonArmed.value, session.value.id, 'abandon');
    abandonArmed.value = step.armed;
    if (step.action === 'arm') {
        return say('held', t('scanStation.station.abandonArmed', { units: unitsOnLines(session.value.lines) }));
    }

    const { data } = await axios.post(session.value.urls.cancel);
    applyState(data);
    session.value = null;
    return say('info', t('scanStation.station.sessionCancelled'));
}

// Verify the unit whose serial was just asked for without it: the refused
// scan goes out again with serial_unreadable. The flag changes the sender's
// key, so it carries a new client id (the refused id keeps its refusal).
// The server checks verify_without_serial.
async function verifyUnreadable() {
    if (!unreadable.value) {
        return say('error', t('scanStation.station.nothingUnreadable'));
    }

    const { url, payload } = unreadableRequest(unreadable.value);
    const data = await sender.send(JSON.stringify([url, payload]), (clientId) => axios.post(url, { ...payload, client_id: clientId }).then((r) => r.data));
    // Kept until the resend gets an answer, so a retry after a network
    // error reuses the same client id.
    unreadable.value = null;
    applyState(data);
    announce(data);
}

async function undoLast() {
    const { scan: target, refusal } = undoTarget(history.value);
    if (refusal === 'nothing') {
        return say('error', t('scanStation.station.nothingToUndo'));
    }
    if (refusal) {
        const key = { pending: 'undoWaiting', held: 'undoHeld', not_undoable: 'undoNotUndoable' }[refusal];
        return say('error', t(`scanStation.station.${key}`, { id: target.id }));
    }

    const data = await sender.send(JSON.stringify([target.undo_url]), (clientId) =>
        axios.post(target.undo_url, { client_id: clientId }).then((r) => r.data),
    );
    applyState(data);
    announce(data);
}

// Finish the session. With recordSerials ("Record scanned serials" at
// Verify) the free serials it scanned are recorded on their order lines;
// plain Done never asks for that, so Verify changes nothing.
async function done({ recordSerials = false } = {}) {
    if (!session.value || session.value.status !== 'open') {
        return goHome();
    }

    let data;
    try {
        ({ data } = await axios.post(session.value.urls.complete, completePayload(recordSerials)));
    } catch (error) {
        // A refused pick lists the scanned units to undo and rescan; a refused
        // recording, the serials that could not be recorded.
        rescan.value = error?.response?.data?.rescan ?? [];
        rescanKind.value = recordSerials ? 'record' : 'pick';
        throw error;
    }
    rescan.value = [];
    const hadDocument = Boolean(session.value.reference);
    applyState(data);
    finished.value = data.session;

    const summary = data.session.summary;
    if (data.session.workflow === 'pick' && summary) {
        say('success', t('scanStation.station.shipmentCreated', { units: summary.units }));
    } else if (data.session.workflow === 'verify' && summary) {
        const match = summary.result === 'match';
        say(match ? 'success' : 'held', match ? t('scanStation.station.verifyMatch') : t('scanStation.station.verifyMismatch'));
    } else {
        say('success', outcomeLabel('applied'));
    }

    session.value = null;
    resetPending();

    // Adjust, move and blind receive have no document: with the session gone
    // there is nothing left to scan into, so return to Home.
    if (!hadDocument) {
        const text = status.text;
        goHome(false);
        status.kind = 'success';
        status.text = text;
    }
}

// ---------- camera ----------

function openCamera() {
    clearTimeout(blurTimer);
    camera.value = true;
}

function closeCamera() {
    camera.value = false;
    nextTick(() => input.value?.focus({ preventScroll: true }));
}

function onCamera(text) {
    closeCamera();
    enqueue(text);
}

const tool = 'min-h-11';
</script>

<template>
    <Head :title="t('scanStation.station.title')" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <span data-crumb-root class="text-text-tertiary">{{ t('nav.sections.workspace') }}</span>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ t('nav.scanStation') }}</span>
            </div>
        </template>

        <div ref="root" class="mx-auto flex w-full max-w-4xl min-w-0 flex-col gap-4" data-testid="scan-station" @click="focusInput">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex min-w-0 flex-wrap items-center gap-3">
                    <h1 class="text-xl font-semibold tracking-tight text-text-primary sm:text-2xl">{{ t('scanStation.station.title') }}</h1>
                    <span v-if="workflow" class="rounded-full bg-brand-solid px-3 py-1 text-sm font-semibold text-brand-solid-foreground" data-testid="mode">
                        {{ workflowLabel(workflow) }}
                    </span>
                </div>
                <nav class="flex flex-wrap gap-2" :aria-label="t('scanStation.station.title')">
                    <Button v-if="workflow" variant="secondary" size="sm" :class="tool" tabindex="-1" @click="enqueue('CMD:HOME', false)">
                        <Home :size="16" aria-hidden="true" />
                        {{ t('scanStation.station.home') }}
                    </Button>
                    <Button variant="secondary" size="sm" as="Link" :href="urls.commands" :class="tool" tabindex="-1">
                        <QrCode :size="16" aria-hidden="true" />
                        {{ t('scanStation.station.commandSheet') }}
                    </Button>
                    <Button variant="secondary" size="sm" as="Link" :href="urls.history" :class="tool" tabindex="-1">
                        <History :size="16" aria-hidden="true" />
                        {{ t('scanStation.station.history') }}
                    </Button>
                    <Button variant="secondary" size="sm" :class="tool" tabindex="-1" :aria-pressed="sound" data-testid="sound" @click="toggleSound">
                        <component :is="sound ? Volume2 : VolumeX" :size="16" aria-hidden="true" />
                        {{ sound ? t('scanStation.station.soundOn') : t('scanStation.station.soundOff') }}
                    </Button>
                    <Button variant="secondary" size="sm" :class="tool" tabindex="-1" data-testid="camera" @click="openCamera">
                        <Camera :size="16" aria-hidden="true" />
                        {{ t('scanStation.station.camera') }}
                    </Button>
                </nav>
            </div>

            <div
                :class="['flex min-h-[4.5rem] items-center rounded-xl border-2 px-5 py-4 text-lg font-bold leading-snug [overflow-wrap:anywhere] sm:text-2xl', statusClass]"
                role="status"
                aria-live="assertive"
                :data-kind="status.kind"
                data-testid="status"
            >
                {{ status.text || t('scanStation.station.ready') }}
            </div>

            <p class="text-base font-semibold text-text-secondary sm:text-lg" data-testid="prompt">{{ prompt }}</p>

            <form class="flex flex-col gap-1.5" @submit.prevent>
                <label for="scan-station-input" class="text-sm font-semibold text-text-primary">{{ t('scanStation.station.input') }}</label>
                <input
                    id="scan-station-input"
                    ref="input"
                    v-model="code"
                    class="w-full rounded-xl border-[3px] border-brand bg-surface-canvas px-4 py-3 font-mono text-2xl text-text-primary sm:text-3xl ds-focus-ring"
                    type="text"
                    inputmode="text"
                    autocomplete="off"
                    autocapitalize="off"
                    autocorrect="off"
                    spellcheck="false"
                    enterkeyhint="go"
                    maxlength="2048"
                    data-testid="scan-input"
                    :aria-busy="busy"
                    @keydown="onKeydown"
                    @blur="onBlur"
                />
                <p class="text-sm text-text-tertiary">{{ t('scanStation.station.inputHelp') }}</p>
            </form>

            <ul v-if="chips.length" class="flex flex-wrap gap-2" data-testid="pending">
                <li
                    v-for="chip in chips"
                    :key="chip.key"
                    :class="['flex min-w-24 max-w-full flex-col rounded-lg border bg-surface-raised px-3 py-2', chip.strong ? 'border-brand' : 'border-border-subtle']"
                >
                    <span class="text-xs uppercase tracking-wide text-text-tertiary">{{ chip.label }}</span>
                    <span class="text-xl font-bold text-text-primary [overflow-wrap:anywhere]">{{ chip.value }}</span>
                </li>
            </ul>

            <!-- Workflow menu -->
            <ol v-if="workflow === null" class="grid grid-cols-1 gap-3 sm:grid-cols-[repeat(auto-fill,minmax(15rem,1fr))]" data-testid="menu">
                <li v-for="(name, index) in workflows" :key="name">
                    <button
                        type="button"
                        tabindex="-1"
                        class="flex w-full items-center gap-3.5 rounded-xl border border-border-strong bg-surface-raised p-4 text-start text-text-primary transition-colors hover:bg-surface-overlay ds-focus-ring"
                        @click="enqueue(`CMD:MODE:${name.toUpperCase()}`, false)"
                    >
                        <span class="flex h-11 w-11 flex-none items-center justify-center rounded-lg bg-brand-solid text-2xl font-extrabold text-brand-solid-foreground">{{ index + 1 }}</span>
                        <span class="flex min-w-0 flex-col gap-0.5">
                            <strong class="text-lg">{{ workflowLabel(name) }}</strong>
                            <span class="text-sm text-text-secondary">{{ t(`scanStation.workflowHelp.${name}`) }}</span>
                        </span>
                    </button>
                </li>
            </ol>

            <!-- Finished session summary -->
            <section v-if="finished" class="flex flex-col gap-3 rounded-xl border border-border-subtle bg-surface-raised p-4" data-testid="finished">
                <h2 class="text-lg font-bold text-text-primary">{{ finished.reference?.label }}</h2>
                <p v-if="finished.workflow === 'pick' && finished.summary" class="text-text-primary">
                    {{ t('scanStation.station.shipmentCreated', { units: finished.summary.units }) }}
                    <Link v-if="finished.shipment_url" :href="finished.shipment_url" class="text-brand underline underline-offset-4" tabindex="-1">{{ t('scanStation.station.openShipment') }}</Link>
                </p>
                <template v-if="finished.workflow === 'verify' && finished.summary">
                    <p :class="['font-bold', finished.summary.result === 'match' ? 'text-status-success' : 'text-status-danger']">
                        <CheckCircle2 v-if="finished.summary.result === 'match'" :size="18" class="me-1 inline" aria-hidden="true" />
                        {{ finished.summary.result === 'match' ? t('scanStation.station.verifyMatch') : t('scanStation.station.verifyMismatch') }}
                    </p>
                    <p v-if="finished.summary.reason" class="text-status-danger" data-testid="verify-reason">{{ finished.summary.reason }}</p>
                    <p v-if="finished.summary.document_changed" class="text-status-danger" data-testid="verify-document-changed">{{ t('scanStation.station.documentChanged') }}</p>
                    <ul class="flex flex-col gap-1 text-text-primary">
                        <li v-for="row in finished.summary.short" :key="`s-${row.label}`">{{ t('scanStation.station.short') }}: {{ row.label }} ({{ row.scanned }} / {{ row.expected }})</li>
                        <li v-for="row in finished.summary.over" :key="`o-${row.label}`">{{ t('scanStation.station.over') }}: {{ row.label }} ({{ row.scanned }} / {{ row.expected }})</li>
                        <li v-for="row in finished.summary.extra" :key="`e-${row.label}`">{{ t('scanStation.station.extra') }}: {{ row.label }} ({{ row.scanned }})</li>
                        <li v-for="row in finished.summary.without_serial ?? []" :key="`w-${row.label}`" data-testid="without-serial">{{ t('scanStation.station.withoutSerial') }}: {{ row.label }} ({{ row.count }})</li>
                        <li v-for="(unit, index) in finished.summary.mismatched_units ?? []" :key="`m-${unit.kind ?? ''}-${unit.type}-${unit.code}-${index}`" data-testid="mismatched-unit">
                            <template v-if="unit.kind === 'surplus'">{{ t('scanStation.station.batchSurplus', { scanned: unit.scanned, recorded: unit.recorded }) }}</template>
                            <template v-else-if="unit.kind === 'other_shipment'">{{ t('scanStation.station.otherShipment', { shipment: unit.shipment }) }}</template>
                            <template v-else-if="unit.kind === 'free'">{{ t('scanStation.station.freeSerial') }}</template>
                            <template v-else>{{ t('scanStation.station.notAllocated') }}</template>: {{ unit.code }} <span v-if="unit.label" class="text-text-tertiary">({{ unit.label }})</span>
                            <span v-if="unit.reason" class="block text-sm text-text-tertiary">{{ unit.reason }}</span>
                        </li>
                        <li v-for="row in finished.summary.recorded_serials ?? []" :key="`r-${row.serial}`" class="text-status-success" data-testid="recorded-serial">
                            {{ recordedSerialText(t, row) }} <span v-if="row.label" class="text-text-tertiary">({{ row.label }})</span>
                        </li>
                    </ul>
                </template>
            </section>

            <!-- Units a refused pick asks to undo and rescan -->
            <section v-if="rescan.length" class="flex flex-col gap-2 rounded-xl border border-status-danger bg-status-danger-soft p-4 text-status-danger" data-testid="rescan">
                <h2 class="text-lg font-bold">{{ rescanKind === 'record' ? t('scanStation.station.notRecorded') : t('scanStation.station.rescan') }}</h2>
                <ul class="flex flex-col gap-1">
                    <li v-for="unit in rescan" :key="`r-${unit.code}`" class="[overflow-wrap:anywhere]">
                        <span class="font-mono font-bold">{{ unit.code }}</span>: {{ unit.reason }}
                    </li>
                </ul>
            </section>

            <!-- Purchase order lines while receiving -->
            <section v-if="poLines.length" class="rounded-xl border border-border-subtle bg-surface-raised p-2">
                <TableViewport :label="t('scanStation.station.received')" class="w-full overflow-x-auto">
                    <table class="w-full text-base" data-testid="po-lines">
                        <thead>
                            <tr class="text-xs uppercase tracking-wide text-text-tertiary">
                                <th class="px-2 py-2 text-start">{{ t('scanStation.station.item') }}</th>
                                <th class="px-2 py-2 text-end">{{ t('scanStation.station.ordered') }}</th>
                                <th class="px-2 py-2 text-end">{{ t('scanStation.station.received') }}</th>
                                <th class="px-2 py-2 text-end">{{ t('scanStation.station.remaining') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="line in poLines" :key="line.id" :class="['border-t border-border-subtle', line.remaining === 0 ? 'text-status-success' : 'text-text-primary']">
                                <td class="px-2 py-2 [overflow-wrap:anywhere]"><span class="font-mono font-bold">{{ line.sku }}</span> {{ line.name }}</td>
                                <td class="px-2 py-2 text-end font-bold tabular-nums">{{ line.ordered }}</td>
                                <td class="px-2 py-2 text-end font-bold tabular-nums">{{ line.received }}</td>
                                <td class="px-2 py-2 text-end font-bold tabular-nums">{{ line.remaining }}</td>
                            </tr>
                        </tbody>
                    </table>
                </TableViewport>
            </section>

            <!-- Session lines: picks, verification, counts -->
            <section v-if="lines.length" class="flex flex-col gap-2 rounded-xl border border-border-subtle bg-surface-raised p-2" data-testid="lines">
                <p v-if="audit" class="px-2 text-sm text-text-tertiary">{{ t('scanStation.station.auditProgress', { counted: audit.counted, total: audit.total }) }}</p>
                <TableViewport :label="t('scanStation.station.item')" class="w-full overflow-x-auto">
                    <table class="w-full text-base">
                        <thead>
                            <tr class="text-xs uppercase tracking-wide text-text-tertiary">
                                <th class="px-2 py-2 text-start">{{ t('scanStation.station.item') }}</th>
                                <th v-if="workflow !== 'count'" class="px-2 py-2 text-end">{{ t('scanStation.station.expected') }}</th>
                                <th class="px-2 py-2 text-end">{{ workflow === 'pick' ? t('scanStation.station.picked') : workflow === 'count' ? t('scanStation.station.counted') : t('scanStation.station.scanned') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="line in lines"
                                :key="line.id"
                                :class="[
                                    'border-t border-border-subtle',
                                    workflow !== 'count' && line.quantity > line.expected
                                        ? 'text-status-danger'
                                        : workflow !== 'count' && line.quantity === line.expected && line.expected > 0
                                            ? 'text-status-success'
                                            : 'text-text-primary',
                                ]"
                            >
                                <td class="px-2 py-2 [overflow-wrap:anywhere]">
                                    {{ line.label }}
                                    <span v-if="line.units?.length" class="block font-mono text-sm text-text-tertiary" data-testid="line-units">{{ unitsText(line.units) }}</span>
                                </td>
                                <td v-if="workflow !== 'count'" class="px-2 py-2 text-end font-bold tabular-nums">{{ line.expected }}</td>
                                <td class="px-2 py-2 text-end font-bold tabular-nums">{{ line.quantity }}</td>
                            </tr>
                        </tbody>
                    </table>
                </TableViewport>
            </section>

            <!-- Identify and locate results -->
            <section v-if="result && result.type === 'product'" class="flex flex-col gap-3 rounded-xl border border-border-subtle bg-surface-raised p-4 text-text-primary" data-testid="result">
                <h2 class="text-lg font-bold [overflow-wrap:anywhere]">{{ itemLabel(result.product, result.variant) }}</h2>
                <p class="text-xl">{{ t('scanStation.station.onHand') }}: <strong>{{ result.variant ? result.variant.stock : result.product.stock }}</strong></p>
                <p v-if="result.batch">{{ t('scanStation.station.batch', { batch: result.batch.batch_number }) }} ({{ result.batch.quantity }})</p>
                <p v-if="result.serial">{{ t('scanStation.station.serial', { serial: result.serial.serial_number, status: result.serial.status }) }}</p>
                <template v-if="result.details">
                    <TableViewport v-if="result.details.locations.length || result.details.other_warehouses > 0" :label="t('scanStation.station.location')" class="w-full overflow-x-auto">
                        <table class="w-full text-base">
                            <thead>
                                <tr class="text-xs uppercase tracking-wide text-text-tertiary">
                                    <th class="px-2 py-2 text-start">{{ t('scanStation.station.location') }}</th>
                                    <th class="px-2 py-2 text-end">{{ t('scanStation.station.onHand') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in result.details.locations" :key="row.location_id" class="border-t border-border-subtle">
                                    <td class="px-2 py-2">{{ row.code || row.name }} <span v-if="row.warehouse" class="text-sm text-text-tertiary">{{ row.warehouse }}</span></td>
                                    <td class="px-2 py-2 text-end font-bold tabular-nums">{{ row.quantity }}</td>
                                </tr>
                                <tr v-if="result.details.other_warehouses > 0" class="border-t border-border-subtle">
                                    <td class="px-2 py-2 text-text-tertiary">{{ t('scanStation.station.otherWarehouses') }}</td>
                                    <td class="px-2 py-2 text-end font-bold tabular-nums">{{ result.details.other_warehouses }}</td>
                                </tr>
                                <tr v-if="result.details.unassigned > 0" class="border-t border-border-subtle">
                                    <td class="px-2 py-2 text-text-tertiary">{{ t('scanStation.station.unassigned') }}</td>
                                    <td class="px-2 py-2 text-end font-bold tabular-nums">{{ result.details.unassigned }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </TableViewport>
                    <h3 v-if="result.details.batches.length" class="font-bold">{{ t('scanStation.station.batches') }}</h3>
                    <ul v-if="result.details.batches.length" class="flex flex-col gap-1">
                        <li v-for="batch in result.details.batches" :key="batch.id">
                            {{ batch.batch_number }}: {{ batch.quantity }}
                            <span v-if="batch.expiry_date" class="text-sm text-text-tertiary">{{ t('scanStation.station.expires', { date: batch.expiry_date }) }}</span>
                        </li>
                    </ul>
                    <h3 v-if="result.details.variants.length" class="font-bold">{{ t('scanStation.station.variants') }}</h3>
                    <ul v-if="result.details.variants.length" class="flex flex-col gap-1">
                        <li v-for="variant in result.details.variants" :key="variant.id">{{ variant.sku }} {{ variant.title }}: {{ variant.stock }}</li>
                    </ul>
                </template>
            </section>

            <section v-if="result && result.type === 'location'" class="flex flex-col gap-3 rounded-xl border border-border-subtle bg-surface-raised p-4 text-text-primary" data-testid="result">
                <h2 class="text-lg font-bold">{{ locationLabel(result.location) }} <span class="text-sm font-normal text-text-tertiary">{{ result.location.name }}</span></h2>
                <p v-if="result.location.warehouse" class="text-sm text-text-tertiary">{{ result.location.warehouse }}</p>
                <template v-if="result.contents">
                    <TableViewport v-if="result.contents.items.length" :label="t('scanStation.station.contents')" class="w-full overflow-x-auto">
                        <table class="w-full text-base">
                            <thead>
                                <tr class="text-xs uppercase tracking-wide text-text-tertiary">
                                    <th class="px-2 py-2 text-start">{{ t('scanStation.station.item') }}</th>
                                    <th class="px-2 py-2 text-end">{{ t('scanStation.station.onHand') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in result.contents.items" :key="`${row.product_id}:${row.variant_id ?? ''}`" class="border-t border-border-subtle">
                                    <td class="px-2 py-2 [overflow-wrap:anywhere]"><span class="font-mono font-bold">{{ row.sku }}</span> {{ row.name }}</td>
                                    <td class="px-2 py-2 text-end font-bold tabular-nums">{{ row.quantity }}</td>
                                </tr>
                                <tr class="border-t border-border-subtle">
                                    <td class="px-2 py-2 font-bold">{{ t('scanStation.station.total') }}</td>
                                    <td class="px-2 py-2 text-end font-bold tabular-nums">{{ result.contents.total }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </TableViewport>
                    <p v-else class="text-sm text-text-tertiary">{{ t('scanStation.station.empty') }}</p>
                </template>
            </section>

            <!-- Session history -->
            <section v-if="workflow" class="flex flex-col gap-3 rounded-xl border border-border-subtle bg-surface-raised p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-bold text-text-primary">{{ t('scanStation.station.history') }}</h2>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-if="workflow === 'verify' && offersUnreadable(unreadable, canVerifyWithoutSerial)"
                            variant="secondary"
                            size="sm"
                            :class="tool"
                            tabindex="-1"
                            data-testid="unreadable"
                            @click="enqueue('CMD:UNREADABLE', false)"
                        >
                            <EyeOff :size="16" aria-hidden="true" />
                            {{ t('scanStation.station.unreadable') }}
                        </Button>
                        <Button variant="secondary" size="sm" :class="tool" tabindex="-1" @click="enqueue('CMD:UNDO', false)">
                            <Undo2 :size="16" aria-hidden="true" />
                            {{ t('scanStation.station.undoLast') }}
                        </Button>
                        <Button v-if="session && session.reference" variant="secondary" size="sm" :class="tool" tabindex="-1" @click="enqueue('CMD:DONE', false)">
                            <CheckCircle2 :size="16" aria-hidden="true" />
                            {{ t('scanStation.station.done') }}
                        </Button>
                        <Button
                            v-if="offersRecordSerials(session)"
                            variant="secondary"
                            size="sm"
                            :class="tool"
                            tabindex="-1"
                            data-testid="record-serials"
                            @click="enqueueAction(() => done({ recordSerials: true }))"
                        >
                            <ClipboardCheck :size="16" aria-hidden="true" />
                            {{ t('scanStation.station.recordSerials') }}
                        </Button>
                        <Button v-if="isAbandonable(session, workflow)" variant="secondary" size="sm" :class="tool" tabindex="-1" data-testid="abandon" @click="enqueue('CMD:ABANDON', false)">
                            <Trash2 :size="16" aria-hidden="true" />
                            {{ t('scanStation.station.abandon') }}
                        </Button>
                    </div>
                </div>
                <ol v-if="history.length" class="flex flex-col gap-1.5" data-testid="history">
                    <li v-for="scan in history" :key="scan.id" class="flex flex-wrap items-baseline gap-2 text-[0.9375rem] text-text-primary">
                        <span :class="['rounded-full px-2 py-0.5 text-xs font-bold', outcomeClass(scan.outcome)]">{{ outcomeLabel(scan.outcome) }}</span>
                        <span :class="['[overflow-wrap:anywhere]', { 'line-through': scan.undone }]">{{ scan.message }}</span>
                        <span v-if="scan.undone" class="text-sm text-text-tertiary">({{ t('scanStation.station.undone') }})</span>
                        <span v-else-if="scan.undo_pending" class="text-sm text-text-tertiary">({{ t('scanStation.station.undoPending') }})</span>
                    </li>
                </ol>
                <p v-else class="text-sm text-text-tertiary">{{ t('scanStation.station.noScans') }}</p>
            </section>
        </div>

        <BarcodeScannerModal :show="camera" raw @close="closeCamera" @code-scanned="onCamera" />
    </AppLayout>
</template>
