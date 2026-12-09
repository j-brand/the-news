/** Helpers of the podcast player (stores/player.ts). */

/** Where listening stopped, per entry id; kept on this device only. */
export type Positions = Record<string, { at: number; saved: number }>;

/** Episodes remembered at most; the oldest are dropped. */
export const MAX_POSITIONS = 50;

/** Closer to the end than this counts as heard: the next play starts over. */
const FINISHED_MARGIN_S = 15;

/** Less than this is not worth resuming. */
const MIN_RESUME_S = 5;

/**
 * Remembers (or forgets) the position of an episode and drops the oldest
 * ones beyond MAX_POSITIONS. Returns a new object.
 */
export function rememberPosition(
    positions: Positions,
    entryId: number,
    seconds: number,
    duration: number | null,
    now: number = Date.now(),
): Positions {
    const { [entryId]: _previous, ...rest } = positions;
    const finished =
        duration !== null &&
        Number.isFinite(duration) &&
        seconds >= duration - FINISHED_MARGIN_S;

    if (finished || seconds < MIN_RESUME_S) {
        return rest;
    }

    const kept = Object.entries(rest)
        .sort(([, a], [, b]) => b.saved - a.saved)
        .slice(0, MAX_POSITIONS - 1);

    return {
        ...Object.fromEntries(kept),
        [entryId]: { at: Math.floor(seconds), saved: now },
    };
}

/** "4:07" or "1:02:09". */
export function formatDuration(seconds: number | null): string {
    if (seconds === null || !Number.isFinite(seconds) || seconds < 0) {
        return '–:––';
    }

    const total = Math.floor(seconds);
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = String(total % 60).padStart(2, '0');

    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${s}` : `${m}:${s}`;
}

/** Playback speeds the speed button cycles through. */
export const RATES = [1, 1.25, 1.5, 1.75, 2, 0.75] as const;

export function nextRate(rate: number): number {
    const index = RATES.indexOf(rate as (typeof RATES)[number]);

    return RATES[(index + 1) % RATES.length];
}
