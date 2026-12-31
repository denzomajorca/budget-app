<script setup lang="ts">
import type { BreadcrumbItemType } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronLeft, Plus } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import PhoneQuickAdd from './PhoneQuickAdd.vue';

const props = defineProps<{ breadcrumbs: BreadcrumbItemType[] }>();

const page = usePage();
const path = computed(() => page.url.split(/[?#]/)[0]);
const isTab = computed(() => ['/dashboard', '/transactions', '/budgets', '/more'].includes(path.value));
/** Pages inside a section go back to it; the sections themselves go back to More. */
const back = computed(() =>
    path.value === '/update'
        ? { title: 'Home', href: '/dashboard' }
        : path.value.startsWith('/accounts/')
          ? { title: 'Accounts', href: '/accounts' }
          : { title: 'More', href: '/more' },
);
const title = computed(() => {
    if (path.value === '/dashboard') return 'Home';
    if (path.value.startsWith('/accounts/')) return 'Check balance';
    return props.breadcrumbs[props.breadcrumbs.length - 1]?.title ?? 'Budget';
});
const adding = ref(false);
</script>

<template>
    <header class="px-4 pb-1 pt-[calc(0.9rem+env(safe-area-inset-top))] md:hidden print:hidden">
        <Link v-if="!isTab" :href="back.href" class="-ml-1.5 flex h-10 w-fit items-center pr-3 text-primary">
            <ChevronLeft class="size-6" aria-hidden="true" />{{ back.title }}
        </Link>
        <div class="flex min-h-11 items-center justify-between gap-3">
            <h1 data-phone-title class="text-[calc(1.85rem*var(--text-scale))] font-bold leading-tight tracking-tight">{{ title }}</h1>
            <button
                v-if="isTab && path !== '/more'"
                type="button"
                class="grid size-11 shrink-0 place-items-center rounded-full bg-primary text-primary-foreground"
                aria-label="Add a transaction"
                @click="adding = true"
            >
                <Plus class="size-6" />
            </button>
        </div>
        <PhoneQuickAdd v-model:open="adding" />
    </header>
</template>
