import { describe, expect, it } from 'vite-plus/test';
import {
    formatDuration,
    MAX_POSITIONS,
    nextRate,
    rememberPosition,
} from './player';
import type { Positions } from './player';

describe('rememberPosition', () => {
    it('stores whole seconds', () => {
        expect(rememberPosition({}, 7, 61.8, 1800, 1000)).toEqual({
            7: { at: 61, saved: 1000 },
        });
    });

    it('forgets episodes heard to the end or barely started', () => {
        const positions: Positions = { 7: { at: 300, saved: 1 } };

        expect(rememberPosition(positions, 7, 1790, 1800)).toEqual({});
        expect(rememberPosition(positions, 7, 2, 1800)).toEqual({});
    });

    it('keeps a position while the duration is unknown', () => {
        expect(rememberPosition({}, 7, 120, null, 1)).toEqual({
            7: { at: 120, saved: 1 },
        });
    });

    it('drops the least recently saved beyond the limit', () => {
        let positions: Positions = {};

        for (let id = 1; id <= MAX_POSITIONS + 1; id++) {
            positions = rememberPosition(positions, id, 60, null, id);
        }

        expect(Object.keys(positions)).toHaveLength(MAX_POSITIONS);
        expect(positions[1]).toBeUndefined();
        expect(positions[MAX_POSITIONS + 1]).toEqual({
            at: 60,
            saved: MAX_POSITIONS + 1,
        });
    });
});

describe('formatDuration', () => {
    it('formats minutes and hours', () => {
        expect(formatDuration(247)).toBe('4:07');
        expect(formatDuration(3729)).toBe('1:02:09');
        expect(formatDuration(null)).toBe('–:––');
        expect(formatDuration(Number.NaN)).toBe('–:––');
    });
});

describe('nextRate', () => {
    it('cycles through the speeds and starts over at unknown ones', () => {
        expect(nextRate(1)).toBe(1.25);
        expect(nextRate(0.75)).toBe(1);
        expect(nextRate(3)).toBe(1);
    });
});
