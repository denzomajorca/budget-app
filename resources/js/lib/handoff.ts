/** Files picked on "Update my accounts", waiting for the Import page to open them. */
let waiting: File[] = [];

export function handOver(files: File[]) {
    waiting = files;
}

export function takeOver(): File[] {
    const files = waiting;
    waiting = [];
    return files;
}
