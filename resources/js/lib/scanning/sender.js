// Sends scans so a lost response can never apply a scan twice.
//
// A pending scan keeps one client id for as long as it is unresolved: every
// retry and every operator resend of the same scan carries it, so the server's
// per-session dedupe recognises a repeat. The id is released on a 2xx, or on a
// 422 that carries a scan. After a network failure the session is refetched
// before anything is sent again, so the history shows whether the first
// attempt landed.
import { newClientId } from './commands.js';

// Waits before each retry of a request that got no response.
export const BACKOFF_MS = [400, 1200, 3000];

const defaultSleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const isNetworkError = (error) => !error?.response;

export function createSender({ post = null, refresh = async () => {}, sleep = defaultSleep, newId = newClientId, delays = BACKOFF_MS }) {
    let current = null;
    let needsRefresh = false;

    const settle = () => {
        current = null;
    };

    async function refetch() {
        await refresh();
        needsRefresh = false;
    }

    // `key` identifies the pending scan (same key: same scan, same id).
    // `post(clientId)` performs the request.
    async function send(key, perform = post) {
        if (needsRefresh) {
            await refetch();
        }

        if (!current || current.key !== key) {
            current = { key, id: newId() };
        }
        const id = current.id;

        for (let attempt = 0; ; attempt++) {
            try {
                const data = await perform(id);
                settle();
                return data;
            } catch (error) {
                const response = error?.response;
                if (response && response.status === 422 && response.data?.scan) {
                    settle();
                    return response.data;
                }
                if (!isNetworkError(error)) {
                    throw error;
                }
                if (attempt >= delays.length) {
                    needsRefresh = true;
                    try {
                        await refetch();
                    } catch {
                        // Still offline: the next send tries the refetch first.
                    }
                    throw error;
                }
                await sleep(delays[attempt]);
            }
        }
    }

    return { send };
}
