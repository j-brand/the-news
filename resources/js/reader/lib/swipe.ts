/**
 * Android's back gesture starts at either screen edge and first looks like a
 * swipe on the page. Touches starting this close to an edge belong to it.
 */
const EDGE_PX = 24;

export function startsAtScreenEdge(
    event: TouchEvent,
    screenWidth: number = window.innerWidth,
): boolean {
    const x = event.touches[0]?.clientX;

    return x !== undefined && (x < EDGE_PX || x > screenWidth - EDGE_PX);
}

/** The system took the touch over (back gesture, notification shade): not a swipe. */
export function isCancelled(event: TouchEvent): boolean {
    return event.type === 'touchcancel';
}
