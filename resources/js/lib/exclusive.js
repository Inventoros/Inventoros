// Runs a request at most once at a time. A second click while the first
// request is still in flight is ignored, so a double click on "Duplicate"
// makes one copy, not two.
//
//   const duplicating = ref(false);
//   const duplicate = () => runExclusive(duplicating, (done) =>
//       router.post(url, {}, { onFinish: done }));

/**
 * @param {{ value: boolean }} busy a ref that is true while the request runs
 * @param {(done: () => void) => void} start sends the request; calls done when it finishes
 * @returns {boolean} whether the request was sent
 */
export function runExclusive(busy, start) {
    if (busy.value) return false;
    busy.value = true;
    let finished = false;
    const done = () => {
        if (finished) return;
        finished = true;
        busy.value = false;
    };
    try {
        start(done);
    } catch (error) {
        done();
        throw error;
    }
    return true;
}
