<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { dayOf } from '@/lib/money';
import { DEFAULT_TEXT_SIZE, savedTextSize, saveTextSize, TEXT_SIZES } from '@/lib/textSize';
import { Head, Link } from '@inertiajs/vue3';
import {
    BarChart3,
    CalendarClock,
    ChevronRight,
    FileText,
    FileUp,
    Landmark,
    LineChart,
    ListChecks,
    LogOut,
    RefreshCw,
    Settings,
    Sunset,
    Tags,
    type LucideIcon,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';

const props = defineProps<{ to_review: number; last_updated: string | null }>();

const size = ref(savedTextSize());
function resize(i: number) {
    size.value = i;
    saveTextSize(i);
}

const groups = computed<{ title: string; href: string; icon: LucideIcon; note?: string }[][]>(() => [
    ...(props.to_review
        ? [
              [
                  {
                      title: `Review ${props.to_review} ${props.to_review === 1 ? 'transaction' : 'transactions'}`,
                      href: '/transactions?review=1',
                      icon: ListChecks,
                  },
              ],
          ]
        : []),
    [
        {
            title: 'Update my accounts',
            href: '/update',
            icon: RefreshCw,
            note: props.last_updated ? 'Last updated ' + dayOf(props.last_updated) : undefined,
        },
    ],
    [
        { title: 'Accounts', href: '/accounts', icon: Landmark },
        { title: 'Spending', href: '/spending', icon: BarChart3 },
        { title: 'Expense plan', href: '/plan', icon: CalendarClock },
        { title: 'Investments', href: '/investments', icon: LineChart },
        { title: 'Retirement', href: '/retirement', icon: Sunset },
        { title: 'Reports', href: '/reports', icon: FileText },
    ],
    [
        { title: 'Import bank files', href: '/import', icon: FileUp },
        { title: 'Categories', href: '/categories', icon: Tags },
        { title: 'Settings', href: '/settings/profile', icon: Settings },
    ],
]);
</script>

<template>
    <Head title="More" />
    <AppLayout :breadcrumbs="[{ title: 'More', href: '/more' }]">
        <div class="mx-auto flex w-full max-w-xl flex-col gap-5 px-4 pt-2">
            <div class="rounded-2xl bg-card px-3.5 py-3 md:hidden">
                <div class="flex min-h-[1.75rem] items-center justify-between">
                    <label for="text-size" class="font-semibold">Text size</label>
                    <button v-if="size !== DEFAULT_TEXT_SIZE" type="button" class="-my-2 py-2 text-primary" @click="resize(DEFAULT_TEXT_SIZE)">
                        Reset
                    </button>
                </div>
                <div class="flex items-center gap-3">
                    <span class="text-[13px] font-semibold text-muted-foreground" aria-hidden="true">A</span>
                    <input
                        id="text-size"
                        type="range"
                        min="0"
                        :max="TEXT_SIZES.length - 1"
                        step="1"
                        :value="size"
                        :aria-valuetext="`Size ${size + 1} of ${TEXT_SIZES.length}`"
                        class="h-11 min-w-0 flex-1 touch-manipulation accent-primary"
                        @input="resize(Number(($event.target as HTMLInputElement).value))"
                    />
                    <span class="text-[22px] font-semibold text-muted-foreground" aria-hidden="true">A</span>
                </div>
            </div>
            <ul v-for="(items, i) in groups" :key="i" class="divide-y overflow-hidden rounded-2xl bg-card">
                <li v-for="m in items" :key="m.href">
                    <Link :href="m.href" class="flex min-h-[3.1rem] items-center gap-3 px-3.5 py-2 active:bg-muted">
                        <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-primary/15 text-primary"
                            ><component :is="m.icon" class="size-5" aria-hidden="true"
                        /></span>
                        <span class="flex-1"
                            ><span class="block font-semibold leading-snug">{{ m.title }}</span
                            ><span v-if="m.note" class="block text-sm text-muted-foreground">{{ m.note }}</span></span
                        >
                        <ChevronRight class="size-5 text-muted-foreground" aria-hidden="true" />
                    </Link>
                </li>
            </ul>
            <Link
                method="post"
                :href="route('logout')"
                as="button"
                class="flex min-h-[3.1rem] items-center justify-center gap-2 rounded-2xl bg-card font-semibold text-red-600 active:bg-muted dark:text-red-400"
            >
                <LogOut class="size-5" aria-hidden="true" />Log out
            </Link>
        </div>
    </AppLayout>
</template>
