// Times travel as ISO strings in UTC and are shown in the browser's own time zone.

const pad = (n) => String(n).padStart(2, '0');

// Dates are written in the language of the Control Panel, as Statamic's own are.
const locale = () => document.documentElement.lang || undefined;

/** An ISO time as the value of an <input type="datetime-local">, in local time. */
export function toLocalInput(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    if (isNaN(d)) return '';
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

/** The value of an <input type="datetime-local"> as an ISO time in UTC. */
export function fromLocalInput(value) {
    if (!value) return null;
    const d = new Date(value);
    return isNaN(d) ? null : d.toISOString();
}

/** The current minute, as the earliest value a datetime-local input accepts. */
export function nowLocalInput() {
    return toLocalInput(new Date().toISOString());
}

export function formatTime(iso) {
    return new Date(iso).toLocaleString(locale(), {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    });
}

export function timeZone() {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone;
    } catch {
        return null;
    }
}

/** "in 3 hours", "2 minutes ago" */
export function relativeTime(iso) {
    const seconds = Math.round((new Date(iso) - new Date()) / 1000);
    const units = [
        ['year', 31536000],
        ['month', 2592000],
        ['week', 604800],
        ['day', 86400],
        ['hour', 3600],
        ['minute', 60],
    ];
    const rtf = new Intl.RelativeTimeFormat(locale(), { numeric: 'auto' });
    for (const [unit, size] of units) {
        if (Math.abs(seconds) >= size) return rtf.format(Math.round(seconds / size), unit);
    }
    return rtf.format(0, 'minute');
}
