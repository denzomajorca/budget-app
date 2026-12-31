<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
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
    Settings,
    Sunset,
    Tags,
} from 'lucide-vue-next';
import { computed } from 'vue';

const props = defineProps<{ to_review: number }>();

const groups = computed(() => [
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
            <ul v-for="(items, i) in groups" :key="i" class="divide-y overflow-hidden rounded-2xl bg-card">
                <li v-for="m in items" :key="m.href">
                    <Link :href="m.href" class="flex min-h-[3.4rem] items-center gap-3 px-3.5 py-2 active:bg-muted">
                        <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-primary/15 text-primary"
                            ><component :is="m.icon" class="size-5" aria-hidden="true"
                        /></span>
                        <span class="flex-1 font-semibold">{{ m.title }}</span>
                        <ChevronRight class="size-5 text-muted-foreground" aria-hidden="true" />
                    </Link>
                </li>
            </ul>
            <Link
                method="post"
                :href="route('logout')"
                as="button"
                class="flex min-h-[3.4rem] items-center justify-center gap-2 rounded-2xl bg-card font-semibold text-red-600 active:bg-muted dark:text-red-400"
            >
                <LogOut class="size-5" aria-hidden="true" />Log out
            </Link>
        </div>
    </AppLayout>
</template>
