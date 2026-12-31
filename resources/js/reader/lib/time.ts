const relative = new Intl.RelativeTimeFormat('de', { numeric: 'auto' });
const shortDate = new Intl.DateTimeFormat('de-DE', {
    day: '2-digit',
    month: '2-digit',
    year: '2-digit',
});
const longDate = new Intl.DateTimeFormat('de-DE', {
    dateStyle: 'full',
    timeStyle: 'short',
});

/** "vor 5 Minuten", "gestern", … and a plain date after a week. */
export function formatRelative(iso: string, now: Date = new Date()): string {
    const seconds = Math.round(
        (new Date(iso).getTime() - now.getTime()) / 1000,
    );
    const abs = Math.abs(seconds);

    if (abs < 60) {
        return relative.format(0, 'minute');
    }

    if (abs < 3600) {
        return relative.format(Math.round(seconds / 60), 'minute');
    }

    if (abs < 86400) {
        return relative.format(Math.round(seconds / 3600), 'hour');
    }

    if (abs < 7 * 86400) {
        return relative.format(Math.round(seconds / 86400), 'day');
    }

    return shortDate.format(new Date(iso));
}

const time = new Intl.DateTimeFormat('de-DE', { timeStyle: 'short' });

/** "07:02" in the device's time zone. */
export function formatTime(iso: string): string {
    return time.format(new Date(iso));
}

/** "24.12.26" in the device's time zone. */
export function formatDate(iso: string): string {
    return shortDate.format(new Date(iso));
}

export function formatLong(iso: string): string {
    return longDate.format(new Date(iso));
}
