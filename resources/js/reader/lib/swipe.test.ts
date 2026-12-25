import { describe, expect, it } from 'vite-plus/test';
import { startsAtScreenEdge } from './swipe';

function touchAt(clientX: number): TouchEvent {
    return { touches: [{ clientX }] } as unknown as TouchEvent;
}

describe('startsAtScreenEdge', () => {
    it.each([
        [0, true],
        [23, true],
        [24, false],
        [195, false],
        [366, false],
        [367, true],
        [390, true],
    ])('touch at %i of 390 px → %s', (x, expected) => {
        expect(startsAtScreenEdge(touchAt(x), 390)).toBe(expected);
    });
});
