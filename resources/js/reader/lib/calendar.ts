import { addDays } from './cinema';

export type CalendarEvent = {
    /** Stable, so that adding it twice updates the first one. */
    uid: string;
    title: string;
    location?: string;
    url?: string | null;
} & (
    | { start: string; end: string }
    /** A whole day (Y-m-d). */
    | { day: string }
);

/** An iCalendar file (RFC 5545) with one event. */
export function icsFile(event: CalendarEvent, now: Date = new Date()): string {
    const lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//the-news//reader//DE',
        'BEGIN:VEVENT',
        `UID:${event.uid}@the-news`,
        `DTSTAMP:${utcStamp(now)}`,
        ...('day' in event
            ? [
                  `DTSTART;VALUE=DATE:${compact(event.day)}`,
                  `DTEND;VALUE=DATE:${compact(addDays(event.day, 1))}`,
              ]
            : [
                  `DTSTART:${utcStamp(new Date(event.start))}`,
                  `DTEND:${utcStamp(new Date(event.end))}`,
              ]),
        `SUMMARY:${escapeText(event.title)}`,
        ...(event.location ? [`LOCATION:${escapeText(event.location)}`] : []),
        ...(event.url ? [`URL:${event.url.replace(/\s/g, '')}`] : []),
        'END:VEVENT',
        'END:VCALENDAR',
    ];

    return lines.map((line) => `${fold(line)}\r\n`).join('');
}

/** Hands the event to the device as a file, which offers to open its calendar. */
export function addToCalendar(event: CalendarEvent): void {
    const url = URL.createObjectURL(
        new Blob([icsFile(event)], { type: 'text/calendar;charset=utf-8' }),
    );
    const link = document.createElement('a');
    link.href = url;
    link.download = `${event.title.replace(/[^\p{L}\p{N}]+/gu, '-').replace(/^-|-$/g, '') || 'film'}.ics`;
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

/** "20270107T191500Z" */
function utcStamp(date: Date): string {
    return date.toISOString().replace(/[-:]|\.\d{3}/g, '');
}

function compact(day: string): string {
    return day.replaceAll('-', '');
}

function escapeText(text: string): string {
    return text.replace(/[\\;,]/g, '\\$&').replace(/\r?\n/g, '\\n');
}

/** Lines have at most 75 bytes; the rest goes on after a space. */
function fold(line: string): string {
    const encoder = new TextEncoder();
    let folded = '';
    let bytes = 0;

    for (const character of line) {
        const size = encoder.encode(character).length;

        if (bytes + size > 75) {
            folded += '\r\n ';
            bytes = 1;
        }

        folded += character;
        bytes += size;
    }

    return folded;
}
