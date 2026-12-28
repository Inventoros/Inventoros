import { watch } from 'vue';

/**
 * Run `onOpen` whenever a modal is open and `onClose` whenever it is not,
 * including the state it is created in: a modal mounted already open has no
 * change to react to.
 */
export function watchModalOpen(isOpen, { onOpen, onClose }) {
    return watch(isOpen, (open) => (open ? onOpen() : onClose()), { immediate: true });
}
