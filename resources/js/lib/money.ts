const fmt = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' });

/** Formats cents as "$1,234.56" or "−$1,234.56". */
export function money(cents: number): string {
    const s = fmt.format(Math.abs(cents) / 100);
    return cents < 0 ? '−' + s : s;
}

/** Cents to a plain typed value, without sign: 123456 -> "1234.56". */
export function centsToInput(cents: number): string {
    return (Math.abs(cents) / 100).toFixed(2);
}

/** A typed amount to cents, ignoring its sign: "$1,234.5" -> 123450. Nothing usable gives 0. */
export function toCents(typed: string): number {
    const n = Number(String(typed).replace(/[^\d.]/g, ''));
    return Number.isFinite(n) ? Math.round(n * 100) : 0;
}

/** "2026-11-26" -> "Nov 26, 2026" without time zone shifts. */
export function shortDate(iso: string): string {
    const [y, m, d] = iso.split('-').map(Number);
    return new Date(y, m - 1, d).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
}

/** The day of a saved moment, on this device's clock: "Dec 28", with the year when it isn't this one. */
export function dayOf(moment: string): string {
    const d = new Date(moment);
    const now = new Date();
    if (d.toDateString() === now.toDateString()) return 'today';
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', ...(d.getFullYear() === now.getFullYear() ? {} : { year: 'numeric' }) });
}

export function today(): string {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** "Today", "Yesterday", "Mon, Dec 14", or "Dec 14, 2025" for another year. */
export function dayLabel(iso: string): string {
    const [y, m, d] = iso.split('-').map(Number);
    const date = new Date(y, m - 1, d);
    const now = new Date();
    const days = Math.round((new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime() - date.getTime()) / 86_400_000);
    if (days === 0) return 'Today';
    if (days === 1) return 'Yesterday';
    return y === now.getFullYear() ? date.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }) : shortDate(iso);
}
