import { useLocalStorage } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { defineStore } from 'pinia';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { rememberPosition } from '../lib/player';
import type { Positions } from '../lib/player';

/** What the player bar needs of an entry; kept so the bar survives a reload. */
export type Episode = {
    entry_id: number;
    feed_id: number;
    title: string;
    feed_title: string;
    url: string;
    artwork: string | null;
};

/** How often the position is written to localStorage while playing. */
const SAVE_EVERY_MS = 5000;

/**
 * Podcast player: one audio element for the whole reader, so playback goes
 * on while browsing. Streams from the episode's host (never offline). The
 * position per episode and the speed are kept on this device.
 */
export const usePlayerStore = defineStore('player', () => {
    const episode = useLocalStorage<Episode | null>(
        'reader.player.episode',
        null,
        { serializer: { read: JSON.parse, write: JSON.stringify } },
    );
    const positions = useLocalStorage<Positions>('reader.player.positions', {});
    const rate = useLocalStorage('reader.player.rate', 1);

    const playing = ref(false);
    const loading = ref(false);
    const currentTime = ref(0);
    const duration = ref<number | null>(null);

    let audio: HTMLAudioElement | null = null;
    let loadedUrl: string | null = null;
    let lastSave = 0;

    /** Seconds to continue from, for the "continue" hint in the article. */
    function resumeAt(entryId: number): number | null {
        return positions.value[entryId]?.at ?? null;
    }

    const isActive = computed(() => episode.value !== null);

    function savePosition(force = false): void {
        const current = episode.value;

        if (
            !current ||
            !audio ||
            (!force && Date.now() - lastSave < SAVE_EVERY_MS)
        ) {
            return;
        }

        lastSave = Date.now();
        positions.value = rememberPosition(
            positions.value,
            current.entry_id,
            audio.currentTime,
            duration.value,
        );
    }

    function element(): HTMLAudioElement {
        if (audio) {
            return audio;
        }

        audio = new Audio();
        audio.preload = 'metadata';

        audio.addEventListener('play', () => (playing.value = true));
        audio.addEventListener('pause', () => {
            playing.value = false;
            savePosition(true);
        });
        audio.addEventListener('waiting', () => (loading.value = true));
        audio.addEventListener('playing', () => (loading.value = false));
        audio.addEventListener('canplay', () => (loading.value = false));
        audio.addEventListener('timeupdate', () => {
            currentTime.value = audio?.currentTime ?? 0;
            savePosition();
            updatePositionState();
        });
        audio.addEventListener('durationchange', () => {
            const value = audio?.duration ?? Number.NaN;
            duration.value = Number.isFinite(value) ? value : null;
        });
        audio.addEventListener('ended', () => {
            playing.value = false;
            savePosition(true);
        });
        audio.addEventListener('error', () => {
            if (!audio?.getAttribute('src')) {
                return;
            }

            playing.value = false;
            loading.value = false;
            toast.error(trans('The episode could not be played.'), {
                id: 'player-error',
            });
        });

        setupMediaSession();

        return audio;
    }

    /** Loads the episode's file once; the saved position is the start. */
    function load(current: Episode): HTMLAudioElement {
        const el = element();

        if (loadedUrl !== current.url) {
            loadedUrl = current.url;
            el.src = current.url;
            el.playbackRate = rate.value;
            currentTime.value = resumeAt(current.entry_id) ?? 0;
            el.currentTime = currentTime.value;
            duration.value = null;
            updateMetadata(current);
        }

        return el;
    }

    async function play(next?: Episode): Promise<void> {
        if (next && next.entry_id !== episode.value?.entry_id) {
            savePosition(true);
            episode.value = next;
        }

        const current = episode.value;

        if (!current) {
            return;
        }

        const el = load(current);
        loading.value = true;

        try {
            await el.play();
        } catch (error) {
            loading.value = false;

            // Interrupted by pause() or a new source: nothing went wrong.
            if (
                !(error instanceof DOMException && error.name === 'AbortError')
            ) {
                toast.error(trans('The episode could not be played.'), {
                    id: 'player-error',
                });
            }
        }
    }

    function pause(): void {
        audio?.pause();
    }

    function toggle(): void {
        if (playing.value) {
            pause();
        } else {
            void play();
        }
    }

    function seekTo(seconds: number): void {
        const current = episode.value;

        if (!current) {
            return;
        }

        const el = load(current);
        const end = duration.value ?? Number.POSITIVE_INFINITY;
        el.currentTime = Math.min(Math.max(0, seconds), end);
        currentTime.value = el.currentTime;
        savePosition(true);
    }

    function seekBy(delta: number): void {
        seekTo(
            (audio && loadedUrl ? audio.currentTime : currentTime.value) +
                delta,
        );
    }

    /** Stops and hides the bar; the position stays for next time. */
    function close(): void {
        savePosition(true);
        audio?.pause();
        audio?.removeAttribute('src');
        audio?.load();
        loadedUrl = null;
        episode.value = null;
        playing.value = false;
        loading.value = false;
        duration.value = null;

        if ('mediaSession' in navigator) {
            navigator.mediaSession.metadata = null;
        }
    }

    watch(rate, (value) => {
        if (audio) {
            audio.playbackRate = value;
        }
    });

    // After a reload the bar shows where listening stopped.
    if (episode.value) {
        currentTime.value = resumeAt(episode.value.entry_id) ?? 0;
    }

    /** Lock screen, headphones and media keys. */
    function setupMediaSession(): void {
        if (!('mediaSession' in navigator)) {
            return;
        }

        const session = navigator.mediaSession;
        const handlers: [MediaSessionAction, MediaSessionActionHandler][] = [
            ['play', () => void play()],
            ['pause', pause],
            ['seekbackward', (d) => seekBy(-(d.seekOffset ?? 15))],
            ['seekforward', (d) => seekBy(d.seekOffset ?? 30)],
            ['seekto', (d) => d.seekTime !== undefined && seekTo(d.seekTime)],
            ['stop', close],
        ];

        for (const [action, handler] of handlers) {
            try {
                session.setActionHandler(action, handler);
            } catch {
                // Not supported by this browser.
            }
        }
    }

    function updateMetadata(current: Episode): void {
        if (
            !('mediaSession' in navigator) ||
            typeof MediaMetadata === 'undefined'
        ) {
            return;
        }

        navigator.mediaSession.metadata = new MediaMetadata({
            title: current.title,
            artist: current.feed_title,
            artwork: current.artwork ? [{ src: current.artwork }] : [],
        });
    }

    function updatePositionState(): void {
        if (
            !audio ||
            duration.value === null ||
            !('mediaSession' in navigator) ||
            !navigator.mediaSession.setPositionState
        ) {
            return;
        }

        try {
            navigator.mediaSession.setPositionState({
                duration: duration.value,
                playbackRate: audio.playbackRate,
                position: Math.min(audio.currentTime, duration.value),
            });
        } catch {
            // Inconsistent values while seeking; the next update fixes it.
        }
    }

    return {
        episode,
        rate,
        playing,
        loading,
        currentTime,
        duration,
        isActive,
        resumeAt,
        play,
        pause,
        toggle,
        seekTo,
        seekBy,
        close,
    };
});
