import { onBeforeUnmount, ref, watch } from 'vue';

type Item = { id: string };
type DragState = { itemId: string; targetId: string; after: boolean };

/** Keep drag feedback local: the graph changes only when a drop is committed. */
export function useFlowContentReorder<T extends Item>(options: {
    items: () => T[] | undefined;
    disabled: () => boolean;
    selection: () => string | null;
    commit: (items: T[]) => void;
}) {
    const drag = ref<DragState | null>(null);
    const announcement = ref('');
    let cleanup: (() => void) | undefined;

    function cancel() {
        cleanup?.();
        cleanup = undefined;
        drag.value = null;
    }

    function announce(itemId: string) {
        const items = options.items() ?? [];
        announcement.value = `Item movido para a posição ${items.findIndex((item) => item.id === itemId) + 1} de ${items.length}.`;
    }

    function start(event: PointerEvent, itemId: string) {
        if (options.disabled() || !event.isPrimary || event.button !== 0) {
            return;
        }

        cancel();
        const handle = event.currentTarget as HTMLElement;
        const list = handle.closest<HTMLElement>('.content-items');

        if (!list || (options.items()?.length ?? 0) < 2) {
            return;
        }

        event.preventDefault();
        handle.focus();
        handle.setPointerCapture(event.pointerId);
        const pointerId = event.pointerId;
        const originX = event.clientX;
        const originY = event.clientY;
        let x = originX;
        let y = originY;
        let frame = 0;
        let lastTime = 0;
        let scroller = list.parentElement;

        while (
            scroller &&
            !/(auto|scroll)/.test(getComputedStyle(scroller).overflowY)
        ) {
            scroller = scroller.parentElement;
        }

        function updateTarget() {
            const entries = [
                ...list!.querySelectorAll<HTMLElement>(
                    '[data-content-item-id]',
                ),
            ];
            const target =
                entries.find(
                    (entry) => y < entry.getBoundingClientRect().bottom,
                ) ?? entries.at(-1);

            if (!target) {
                return;
            }

            const rect = target.getBoundingClientRect();
            drag.value = {
                itemId,
                targetId: target.dataset.contentItemId!,
                after: y > rect.top + rect.height / 2,
            };
        }

        function tick(time: number) {
            const elapsed = Math.min(time - (lastTime || time), 32);
            lastTime = time;

            if (scroller && drag.value) {
                const bounds = scroller.getBoundingClientRect();

                if (
                    x >= bounds.left &&
                    x <= bounds.right &&
                    y >= bounds.top - 30 &&
                    y <= bounds.bottom + 30
                ) {
                    const speed =
                        y < bounds.top + 48
                            ? -1
                            : y > bounds.bottom - 48
                              ? 1
                              : 0;
                    scroller.scrollTop += speed * elapsed * 0.5;
                    updateTarget();
                }
            }

            frame = requestAnimationFrame(tick);
        }

        function move(moveEvent: PointerEvent) {
            if (moveEvent.pointerId !== pointerId) {
                return;
            }

            x = moveEvent.clientX;
            y = moveEvent.clientY;

            if (!drag.value && Math.hypot(x - originX, y - originY) < 5) {
                return;
            }

            moveEvent.preventDefault();
            updateTarget();
        }

        function finish(upEvent: PointerEvent) {
            if (upEvent.pointerId !== pointerId) {
                return;
            }

            x = upEvent.clientX;
            y = upEvent.clientY;
            const bounds = list!.getBoundingClientRect();
            const visibleBounds = scroller?.getBoundingClientRect() ?? bounds;
            const state = drag.value;

            if (
                state &&
                !options.disabled() &&
                x >= Math.max(bounds.left, visibleBounds.left) &&
                x <= Math.min(bounds.right, visibleBounds.right) &&
                y >= Math.max(bounds.top, visibleBounds.top) &&
                y <= Math.min(bounds.bottom, visibleBounds.bottom)
            ) {
                updateTarget();
                const current = options.items() ?? [];
                const { targetId, after } = drag.value!;
                const item = current.find((entry) => entry.id === itemId);

                if (item && targetId !== itemId) {
                    const reordered = current.filter(
                        (entry) => entry.id !== itemId,
                    );
                    const targetIndex = reordered.findIndex(
                        (entry) => entry.id === targetId,
                    );

                    if (targetIndex >= 0) {
                        reordered.splice(targetIndex + Number(after), 0, item);

                        if (
                            reordered.some(
                                (entry, index) =>
                                    entry.id !== current[index]?.id,
                            )
                        ) {
                            options.commit(reordered);
                            announce(itemId);
                        }
                    }
                }
            }

            cancel();
        }

        function pointerCancel(cancelEvent: PointerEvent) {
            if (cancelEvent.pointerId === pointerId) {
                cancel();
            }
        }
        function keydown(keyEvent: KeyboardEvent) {
            if (keyEvent.key === 'Escape') {
                keyEvent.preventDefault();
                keyEvent.stopPropagation();
                cancel();
            }
        }
        window.addEventListener('pointermove', move, { passive: false });
        window.addEventListener('pointerup', finish);
        window.addEventListener('pointercancel', pointerCancel);
        window.addEventListener('keydown', keydown, true);
        window.addEventListener('blur', cancel);
        handle.addEventListener('lostpointercapture', pointerCancel);
        frame = requestAnimationFrame(tick);
        cleanup = () => {
            cancelAnimationFrame(frame);
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', finish);
            window.removeEventListener('pointercancel', pointerCancel);
            window.removeEventListener('keydown', keydown, true);
            window.removeEventListener('blur', cancel);
            handle.removeEventListener('lostpointercapture', pointerCancel);

            if (handle.hasPointerCapture(pointerId)) {
                handle.releasePointerCapture(pointerId);
            }
        };
    }

    watch([options.disabled, options.selection, options.items], cancel, {
        flush: 'sync',
    });
    onBeforeUnmount(cancel);

    return { drag, announcement, start, announce };
}
