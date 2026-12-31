<script setup lang="ts">
import NativeSelect from '@/components/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { guessAccount, type MatchAccount, type MatchCounts } from '@/lib/batch';
import {
    guessDateFormat,
    guessMapping,
    headerRowIndex,
    parseAmount,
    readFile,
    toRows,
    type ParsedRow,
    type Settings,
    type Table,
} from '@/lib/importer';
import { money, shortDate } from '@/lib/money';
import { router } from '@inertiajs/vue3';
import { FileText } from 'lucide-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';

const props = defineProps<{ accounts: MatchAccount[]; files: File[] }>();
const emit = defineEmits<{ single: [file: File, accountId: number | null]; cancel: []; saved: [] }>();

interface Item {
    file: File;
    headers: string[];
    body: Table;
    firstLine: number;
    readError: string;
    accountId: number | null;
    reason: string;
    settings: Settings | null;
    usedSaved: boolean;
    rows: ParsedRow[];
    counts: MatchCounts | null;
    countedSign: string;
    include: boolean;
    /** Your answer for each possible repeat, by row position: true = same one, skip it. */
    answers: Record<number, boolean>;
}
const items = reactive<Item[]>([]);
const loading = ref(true);
const error = ref('');
const newCategories = ref<string[]>([]);
const includeDuplicates = ref(false);
const saving = ref(false);

const sameHeaders = (s: Settings | null | undefined, h: string[]) => !!s && JSON.stringify(s.headers) === JSON.stringify(h);

function settingsFor(it: Item, accountId: number | null): { settings: Settings; saved: boolean } {
    const acct = props.accounts.find((a) => a.id === accountId);
    const saved = acct?.import_settings;
    if (saved && sameHeaders(saved, it.headers)) return { settings: JSON.parse(JSON.stringify(saved)), saved: true };
    // Before an account is picked, borrow the settings of any account that used these same columns.
    const twin = accountId === null ? props.accounts.find((a) => sameHeaders(a.import_settings, it.headers))?.import_settings : null;
    if (twin) return { settings: JSON.parse(JSON.stringify(twin)), saved: false };
    const mapping = guessMapping(it.headers);
    // Some card files, American Express for one, list charges as positive amounts.
    const flipped = !!acct?.is_debt && mostlyPositive(it, mapping);
    return {
        settings: {
            mapping,
            headers: [...it.headers],
            dateFormat: guessDateFormat(it.body.slice(0, 200).map((r) => r[mapping.date] ?? null)),
            sign: flipped ? 'pos-out' : (saved?.sign ?? 'neg-out'),
        },
        saved: false,
    };
}

function mostlyPositive(it: Item, mapping: Settings['mapping']): boolean {
    if (mapping.amount < 0) return false;
    const amounts = it.body.map((r) => parseAmount(r[mapping.amount])).filter((n) => !!n);
    return amounts.length > 0 && amounts.filter((n) => n! > 0).length > amounts.length * 0.6;
}

function columnsProblem(s: Settings | null): string {
    if (!s) return 'Could not read it';
    const m = s.mapping;
    if (m.date < 0 || m.payee < 0 || (m.amount < 0 && m.debit < 0 && m.credit < 0)) return 'The columns need checking';
    return '';
}

function apply(it: Item, accountId: number | null) {
    it.accountId = accountId;
    it.answers = {};
    const { settings, saved } = settingsFor(it, accountId);
    it.settings = settings;
    it.usedSaved = saved;
    it.rows = toRows(it.body, it.firstLine, settings);
    // A file with nothing new is kept: it marks the account as checked.
    it.include = accountId !== null && !problem(it);
}

const good = (it: Item) => it.rows.filter((r) => !r.error);
function problem(it: Item): string {
    if (it.readError) return it.readError;
    const c = columnsProblem(it.settings);
    if (c) return c;
    const ok = good(it).length;
    if (!ok) return 'No rows could be read';
    if (ok < it.rows.length / 2) return 'Many rows could not be read';
    return '';
}
const range = (it: Item) => {
    const d = good(it)
        .map((r) => r.date!)
        .sort();
    return d.length ? `${shortDate(d[0])} to ${shortDate(d[d.length - 1])}` : '';
};
const already = (it: Item) => (it.accountId && it.counts ? (it.counts.exact[it.accountId] ?? 0) : 0);
const maybe = (it: Item) => (it.accountId && it.counts?.maybe ? (it.counts.maybe[it.accountId] ?? {}) : {});
const maybeList = (it: Item) => Object.entries(maybe(it)).map(([i, m]) => ({ i: Number(i), row: good(it)[Number(i)], saved: m }));
const skips = (it: Item) =>
    maybeList(it)
        .filter((m) => it.answers[m.i] === true)
        .map((m) => m.i);
const unanswered = (it: Item) => maybeList(it).filter((m) => it.answers[m.i] === undefined).length;
const fresh = (it: Item) => (includeDuplicates.value ? good(it).length : Math.max(0, good(it).length - already(it))) - skips(it).length;

function xsrf(): string {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

/** Asks the server which rows each account already has. */
async function count(list: Item[]) {
    const res = await fetch(route('imports.match'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify({
            files: list.map((it) => ({
                rows: good(it).map((r) => ({ date: r.date, amount: r.amount, payee: r.payee, category: r.category || null })),
            })),
        }),
    });
    const json = await res.json();
    if (!res.ok) throw new Error(json.message ?? 'The server could not check these files.');
    list.forEach((it, i) => {
        it.counts = json.files[i];
        it.countedSign = it.settings!.sign;
    });
    return json.new_categories as string[];
}
/** The account decides how amounts are read, so a file whose signs flipped is counted again. */
async function recount(list: Item[]) {
    const stale = list.filter((it) => it.accountId !== null && !problem(it) && it.settings!.sign !== it.countedSign);
    if (!stale.length) return;
    try {
        await count(stale);
    } catch (e) {
        error.value = (e as Error).message;
    }
}

onMounted(async () => {
    for (const file of props.files) {
        const it: Item = {
            file,
            headers: [],
            body: [],
            firstLine: 2,
            readError: '',
            accountId: null,
            reason: '',
            settings: null,
            usedSaved: false,
            rows: [],
            counts: null,
            countedSign: '',
            include: false,
            answers: {},
        };
        try {
            const table = await readFile(file);
            if (table.length < 2) throw new Error('it has no rows');
            const h = headerRowIndex(table);
            it.headers = table[h].map((c, i) => String(c ?? '').trim() || `Column ${i + 1}`);
            it.body = table.slice(h + 1);
            it.firstLine = h + 2;
            apply(it, null);
        } catch (e) {
            it.readError = `Could not read it: ${(e as Error).message}`;
        }
        items.push(it);
    }
    const readable = items.filter((it) => !it.readError && !columnsProblem(it.settings) && good(it).length);
    try {
        if (readable.length) {
            newCategories.value = await count(readable);
        }
    } catch (e) {
        error.value = (e as Error).message;
    }
    for (const it of items) {
        if (it.readError) continue;
        const g = guessAccount(it.file.name, it.headers, good(it).length, it.counts, props.accounts);
        it.reason = g.reason;
        apply(it, g.accountId);
    }
    await recount(items);
    loading.value = false;
});

function choose(it: Item, v: string | number | null) {
    const id = v === '' || v === null ? null : Number(v);
    apply(it, id);
    it.reason = id === null ? 'Pick the account for this file' : 'You picked this';
    recount([it]);
}

const chosen = computed(() => items.filter((it) => it.include && it.accountId && !problem(it)));
/**
 * Another account that this file plainly looks more like: it already has some
 * of these rows, or pays far more of these payees than the one picked.
 */
function looksLike(it: Item): { name: string; id: number; why: string } | null {
    if (!it.accountId || !it.counts) return null;
    const n = good(it).length;
    const mine = { exact: it.counts.exact[it.accountId] ?? 0, familiar: it.counts.familiar[it.accountId] ?? 0 };
    let best: { name: string; id: number; why: string; score: number } | null = null;
    for (const a of props.accounts) {
        if (a.id === it.accountId) continue;
        const exact = it.counts.exact[a.id] ?? 0;
        const familiar = it.counts.familiar[a.id] ?? 0;
        if (exact >= 3 && exact > 2 * mine.exact) {
            const score = 1000 + exact;
            if (!best || score > best.score) best = { name: a.name, id: a.id, score, why: `${exact} of its rows are already in ${a.name}` };
        } else if (familiar >= Math.max(3, n * 0.3) && familiar >= 2 * mine.familiar + 2) {
            if (!best || familiar > best.score)
                best = {
                    name: a.name,
                    id: a.id,
                    score: familiar,
                    why: `${familiar} of its ${n} payees are ones ${a.name} pays, against ${mine.familiar} for the account picked`,
                };
        }
    }
    return best;
}
const waiting = computed(() => chosen.value.reduce((s, it) => s + unanswered(it), 0));
const total = computed(() => chosen.value.reduce((s, it) => s + fresh(it), 0));
const shared = computed(() => {
    const seen = new Map<number, number>();
    chosen.value.forEach((it) => seen.set(it.accountId!, (seen.get(it.accountId!) ?? 0) + 1));
    return [...seen.entries()].filter(([, n]) => n > 1).map(([id]) => props.accounts.find((a) => a.id === id)?.name ?? '');
});

function commit() {
    if (!chosen.value.length) return;
    saving.value = true;
    error.value = '';
    router.post(
        route('imports.batch'),
        {
            include_duplicates: includeDuplicates.value,
            files: chosen.value.map((it) => ({
                account_id: it.accountId,
                file_name: it.file.name,
                skipped: it.rows.length - good(it).length,
                settings: JSON.parse(JSON.stringify(it.settings)),
                skip: skips(it),
                rows: good(it).map((r) => ({ date: r.date, amount: r.amount, payee: r.payee, category: r.category || null, memo: r.memo || null })),
            })),
        },
        {
            onSuccess: () => {
                emit('saved');
                window.scrollTo(0, 0);
            },
            onError: (errors) => (error.value = Object.values(errors)[0] ?? 'The import did not go through.'),
            onFinish: () => (saving.value = false),
        },
    );
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle class="text-base">{{ files.length }} {{ files.length === 1 ? 'file' : 'files' }}</CardTitle>
            <CardDescription>
                <template v-if="loading">Reading the files and matching each one to an account…</template>
                <template v-else>Each file is matched to an account. Check the matches, change any that are wrong, then import.</template>
            </CardDescription>
        </CardHeader>
        <CardContent v-if="!loading" class="grid gap-4">
            <ul class="grid grid-cols-1 gap-3">
                <li v-for="(it, i) in items" :key="i" class="grid gap-3 rounded-lg border p-3 sm:grid-cols-[1fr_16rem] sm:items-start">
                    <div class="flex min-w-0 gap-3">
                        <input
                            v-model="it.include"
                            type="checkbox"
                            class="mt-1 size-4 shrink-0"
                            :disabled="!it.accountId || !!problem(it)"
                            :aria-label="`Import ${it.file.name}`"
                        />
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5 font-medium">
                                <FileText class="size-4 shrink-0 text-muted-foreground" /><span class="truncate">{{ it.file.name }}</span>
                            </div>
                            <template v-if="problem(it)">
                                <p class="text-sm text-red-600 dark:text-red-400">{{ problem(it) }}.</p>
                                <Button v-if="!it.readError" variant="link" class="h-auto p-0 text-sm" @click="emit('single', it.file, it.accountId)"
                                    >Set up this file on its own</Button
                                >
                            </template>
                            <template v-else>
                                <p class="text-sm text-muted-foreground">{{ good(it).length }} transactions, {{ range(it) }}</p>
                                <p v-if="it.accountId && it.settings?.sign === 'pos-out'" class="text-sm text-muted-foreground">
                                    This file lists charges as positive amounts. They are added as money out.
                                </p>
                                <p v-if="it.accountId" class="text-sm">
                                    <span class="font-medium">{{ fresh(it) }} new</span
                                    ><template v-if="already(it) && !includeDuplicates">, {{ already(it) }} already there and skipped</template>
                                </p>
                                <div
                                    v-if="looksLike(it)"
                                    class="mt-2 grid gap-2 rounded-md bg-red-50 p-3 text-sm text-red-950 dark:bg-red-950 dark:text-red-100"
                                >
                                    <p>
                                        <span class="font-medium">Is this the right account?</span> This file looks like it's from
                                        <span class="font-medium">{{ looksLike(it)!.name }}</span
                                        >: {{ looksLike(it)!.why }}.
                                    </p>
                                    <div>
                                        <Button size="sm" variant="outline" @click="choose(it, looksLike(it)!.id)"
                                            >Use {{ looksLike(it)!.name }}</Button
                                        >
                                    </div>
                                </div>
                                <div
                                    v-if="it.accountId && maybeList(it).length"
                                    class="mt-2 grid gap-2 rounded-md bg-amber-50 p-3 text-sm text-amber-950 dark:bg-amber-950 dark:text-amber-100"
                                >
                                    <p>
                                        {{ maybeList(it).length === 1 ? 'This row' : `These ${maybeList(it).length} rows` }} may already be in the
                                        account under a different name. {{ maybeList.length === 1 ? 'Is it' : 'Is each one' }} the same payment?
                                    </p>
                                    <div
                                        v-for="m in maybeList(it)"
                                        :key="m.i"
                                        class="grid gap-1.5 rounded border border-amber-200 bg-background/60 p-2 dark:border-amber-800"
                                    >
                                        <div class="flex justify-between gap-2">
                                            <span class="min-w-0"
                                                ><span class="text-muted-foreground">In the file:</span> {{ shortDate(m.row.date!) }} ·
                                                {{ m.row.payee }}</span
                                            ><span class="whitespace-nowrap tabular-nums">{{ money(m.row.amount!) }}</span>
                                        </div>
                                        <div class="flex justify-between gap-2">
                                            <span class="min-w-0"
                                                ><span class="text-muted-foreground">Already there:</span> {{ shortDate(m.saved.date) }} ·
                                                {{ m.saved.payee }}</span
                                            ><span class="whitespace-nowrap tabular-nums">{{ money(m.row.amount!) }}</span>
                                        </div>
                                        <div class="flex flex-wrap gap-2">
                                            <Button
                                                size="sm"
                                                :variant="it.answers[m.i] === true ? 'default' : 'outline'"
                                                @click="it.answers[m.i] = true"
                                                >Same one, skip it</Button
                                            >
                                            <Button
                                                size="sm"
                                                :variant="it.answers[m.i] === false ? 'default' : 'outline'"
                                                @click="it.answers[m.i] = false"
                                                >Different, add it</Button
                                            >
                                        </div>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                    <div v-if="!it.readError" class="grid gap-1">
                        <NativeSelect
                            :model-value="it.accountId ?? ''"
                            :aria-label="`Account for ${it.file.name}`"
                            @update:model-value="(v: string | number | null) => choose(it, v)"
                        >
                            <option value="">Pick an account</option>
                            <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                        </NativeSelect>
                        <span class="text-xs" :class="it.accountId ? 'text-muted-foreground' : 'text-amber-700 dark:text-amber-400'">{{
                            it.reason
                        }}</span>
                    </div>
                </li>
            </ul>

            <ul class="grid gap-2 text-sm">
                <li v-if="shared.length" class="rounded-md bg-muted p-3">
                    More than one file goes into {{ shared.join(' and ') }}. That's fine: a transaction in two files is only added once.
                </li>
                <li v-if="newCategories.length" class="rounded-md bg-muted p-3">
                    {{ newCategories.length }} new {{ newCategories.length === 1 ? 'category' : 'categories' }} will be added:
                    {{ newCategories.slice(0, 12).join(', ')
                    }}<template v-if="newCategories.length > 12">, and {{ newCategories.length - 12 }} more</template>.
                </li>
                <li>
                    <label class="flex items-center gap-2"
                        ><input v-model="includeDuplicates" type="checkbox" class="size-4" /> Also import transactions that are already there</label
                    >
                </li>
            </ul>
            <p v-if="error" class="text-sm text-red-600 dark:text-red-400">{{ error }}</p>
            <div class="flex flex-wrap gap-2">
                <Button variant="outline" @click="emit('cancel')">Back</Button>
                <Button :disabled="saving || !chosen.length || waiting > 0" @click="commit">
                    {{
                        saving
                            ? 'Importing…'
                            : total === 0
                              ? 'Nothing new, mark as checked'
                              : `Import ${total} ${total === 1 ? 'transaction' : 'transactions'} from ${chosen.length} ${chosen.length === 1 ? 'file' : 'files'}`
                    }}
                </Button>
            </div>
            <p v-if="waiting" class="text-sm text-amber-700 dark:text-amber-400">
                Answer the {{ waiting }} possible {{ waiting === 1 ? 'repeat' : 'repeats' }} above to import.
            </p>
            <p class="text-xs text-muted-foreground">You can undo each file afterwards.</p>
        </CardContent>
    </Card>
</template>
