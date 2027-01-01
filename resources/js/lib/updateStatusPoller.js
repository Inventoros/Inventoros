// Follows an update, restore or recovery on the Updates page.
//
// The long POST that runs it can be cut off by a proxy (Cloudflare gives up
// after 100 s, nginx after 60 s) or the browser while the server keeps
// working. So from the moment the POST is sent the page also polls
// GET admin/update/status, and a POST that ends without an answer is not a
// failure: the outcome is read from the status instead.

export const POLL_INTERVAL_MS = 3000;

// After this long without an outcome the page says the connection was lost
// and points at the bypass link.
export const GIVE_UP_MS = 30 * 60 * 1000;

// 503s in a row after which the bypass link is opened again.
const BYPASS_RETRY_AFTER = 3;

// Polls in a row that must find this run's process gone before the page
// says it stopped. One is not enough: right after the run takes the lock,
// or as it ends, a single poll can see a free lock.
export const INTERRUPTED_POLLS = 2;

// How long an update handed to the scheduler may wait to be picked up
// before the page withdraws it and runs it in its own request.
export const PICKUP_MS = 3 * 60 * 1000;

// Answers a proxy gives while the server is busy or in maintenance mode.
const CUT_OFF_STATUSES = [502, 503, 504];

/**
 * Whether a failed request may have been cut off while the server goes on:
 * no response at all, an axios timeout, or a proxy's 502/503/504.
 */
export function requestWasCutOff(error) {
    if (!error) {
        return false;
    }
    if (error.code === 'ECONNABORTED' || !error.response) {
        return true;
    }

    return CUT_OFF_STATUSES.includes(error.response.status);
}

/**
 * Whether the status shows the run this page started has ended: nothing
 * holds the run lock and the last result began no earlier than the server
 * time prepare() reported just before the POST. An older result belongs to
 * an earlier run.
 */
export function runFinished(status, serverTime) {
    if (!status || status.running) {
        return false;
    }

    const startedAt = Date.parse(status.last_result?.started_at ?? '');
    const since = Date.parse(serverTime ?? '');

    return Number.isFinite(startedAt) && Number.isFinite(since) && startedAt >= since;
}

/**
 * Whether the status shows that the run this page started has lost its
 * process: the server found its record but nobody holding the run lock
 * (status.interrupted, never set where locking does not work), and the
 * record is not one an earlier run left behind.
 */
export function runInterrupted(status, serverTime) {
    if (!status?.interrupted || status.running) {
        return false;
    }

    const startedAt = Date.parse(status.record?.started_at ?? '');
    const since = Date.parse(serverTime ?? '');

    return Number.isFinite(startedAt) && Number.isFinite(since) && startedAt >= since;
}

/**
 * Send the POST and follow the run until it ends.
 *
 * @param {object} options
 * @param {() => Promise<{data: object}>} options.send          The POST.
 * @param {() => Promise<{data: object}>} options.getStatus     GET admin/update/status.
 * @param {() => Promise<unknown>} options.openBypass           GET the bypass link (sets the bypass cookie).
 * @param {(ms: number) => Promise<void>} options.sleep
 * @param {() => number} options.now                            Milliseconds.
 * @param {string} options.serverTime                           prepare()'s server_time.
 * @param {(lines: Array<{at: string|null, message: string}>) => void} [options.onProgress]
 * @param {((status: object, elapsedMs: number) => boolean)|null} [options.stopWhen]  Stop following when true.
 * @returns {Promise<{outcome: 'response'|'status'|'interrupted'|'timeout'|'stopped', result: object|null}>}
 *          'response': the POST answered (result is its body);
 *          'status': the POST was cut off and the status had the result;
 *          'interrupted': the run's process is gone without a result (result is the status);
 *          'timeout': no outcome within GIVE_UP_MS;
 *          'stopped': stopWhen said so (result is the status).
 * @throws The POST's error when it failed with a real answer (a 422, a 500).
 */
export async function followRun({
    send,
    getStatus,
    openBypass,
    sleep,
    now,
    serverTime,
    onProgress = () => {},
    intervalMs = POLL_INTERVAL_MS,
    giveUpMs = GIVE_UP_MS,
    stopWhen = null,
}) {
    const startedAt = now();
    let post = { settled: false };
    // 503s in a row. The bypass link is opened on the first, and again
    // after every BYPASS_RETRY_AFTER more: a proxy's 503 before maintenance
    // mode began would otherwise use up the only attempt.
    let unavailable = 0;
    // Polls in a row that found this run's process gone.
    let gone = 0;
    const since = Date.parse(serverTime);

    const posted = send().then(
        (response) => {
            post = { settled: true, response };
        },
        (error) => {
            post = { settled: true, error };
        },
    );

    for (;;) {
        // Woken early by the POST's answer; once it has ended, by the timer only.
        await (post.settled ? sleep(intervalMs) : Promise.race([posted, sleep(intervalMs)]));

        if (post.settled && post.response) {
            return { outcome: 'response', result: post.response.data };
        }
        if (post.settled && post.error && !requestWasCutOff(post.error)) {
            throw post.error;
        }

        if (now() - startedAt >= giveUpMs) {
            return { outcome: 'timeout', result: null };
        }

        let status;
        try {
            status = (await getStatus()).data;
        } catch (error) {
            // Maintenance mode answers 503 until the bypass cookie is set.
            if (error?.response?.status === 503 && unavailable++ % (BYPASS_RETRY_AFTER + 1) === 0) {
                try {
                    await openBypass();
                } catch {
                    // The next poll tells whether it worked.
                }
            }
            // Anything else (the code being swapped, a proxy hiccup): poll again.
            continue;
        }

        unavailable = 0;

        // Lines older than this run belong to an earlier one.
        if (Array.isArray(status?.progress)) {
            onProgress(Number.isNaN(since)
                ? status.progress
                : status.progress.filter((line) => !line.at || Date.parse(line.at) >= since));
        }

        if (runFinished(status, serverTime)) {
            return { outcome: 'status', result: status.last_result };
        }

        gone = runInterrupted(status, serverTime) ? gone + 1 : 0;
        if (gone >= INTERRUPTED_POLLS) {
            return { outcome: 'interrupted', result: status };
        }

        if (stopWhen && stopWhen(status, now() - startedAt)) {
            return { outcome: 'stopped', result: status };
        }
    }
}

/**
 * Follow an update the server handed to the scheduler. If it is still
 * waiting to be picked up after PICKUP_MS (a fresh heartbeat does not prove
 * the cron entry runs commands), withdraw it; the caller then runs it in its
 * own request. A withdrawal the server refuses means the scheduler started
 * it meanwhile, so following goes on.
 *
 * @param {object} options  As followRun(), without send, plus:
 * @param {() => Promise<{withdrawn: boolean}>} options.withdraw  POST admin/update/withdraw (its body).
 * @returns {Promise<{outcome: 'status'|'interrupted'|'timeout'|'withdrawn', result: object|null}>}
 */
export async function followHandOff({ withdraw, pickupMs = PICKUP_MS, ...options }) {
    const follow = (extra = {}) => followRun({ ...options, ...extra, send: () => new Promise(() => {}) });

    // The scheduler could not start it (it cannot read the bypass secret):
    // nothing ran, so the caller runs it as if withdrawn.
    const notStarted = (outcome) => (outcome.outcome === 'status' && outcome.result?.error === 'request_secret_missing'
        ? { outcome: 'withdrawn', result: null }
        : outcome);

    const waiting = await follow({
        stopWhen: (status, elapsed) => elapsed >= pickupMs && status?.record?.phase === 'requested',
    });
    if (waiting.outcome !== 'stopped') {
        return notStarted(waiting);
    }

    let answer = null;
    try {
        answer = await withdraw();
    } catch {
        // Not withdrawn: keep following.
    }
    if (answer?.withdrawn) {
        return { outcome: 'withdrawn', result: null };
    }

    return notStarted(await follow());
}

/**
 * Whether the Updates page offers Withdraw for an update waiting for the
 * scheduler: once it has waited the pickup window (pickup_seconds), as the
 * page that asked for it would withdraw it then too.
 *
 * @param {{age_seconds: number|null, pickup_seconds: number}|null} waiting  The waitingUpdate prop.
 * @param {number} [elapsedMs]  Time since the page was loaded.
 */
export function canWithdrawRequest(waiting, elapsedMs = 0) {
    if (!waiting) {
        return false;
    }

    return (waiting.age_seconds ?? Infinity) * 1000 + elapsedMs >= waiting.pickup_seconds * 1000;
}
