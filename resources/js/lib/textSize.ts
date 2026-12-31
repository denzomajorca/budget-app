/**
 * Text size on phones, kept on this device. app.blade.php applies the same value before the first paint.
 * Computers ignore it: only the phone styles in app.css read --phone-text.
 */
export const TEXT_SIZES = [0.75, 0.8125, 0.9, 1, 1.1, 1.2];
export const DEFAULT_TEXT_SIZE = 2;
const KEY = 'phone-text';

export function savedTextSize(): number {
    try {
        const i = TEXT_SIZES.indexOf(Number(localStorage.getItem(KEY)));
        return i < 0 ? DEFAULT_TEXT_SIZE : i;
    } catch {
        return DEFAULT_TEXT_SIZE;
    }
}

export function applyTextSize(i = savedTextSize()) {
    document.documentElement.style.setProperty('--phone-text', String(TEXT_SIZES[i]));
}

export function saveTextSize(i: number) {
    applyTextSize(i);
    try {
        localStorage.setItem(KEY, String(TEXT_SIZES[i]));
    } catch {
        // Private browsing can refuse storage; the size still applies until the app is closed.
    }
}
