<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { Ellipsis, House, List, PieChart } from 'lucide-vue-next';
import { computed } from 'vue';

const page = usePage();
const path = computed(() => page.url.split(/[?#]/)[0]);
const tabs = [
    { title: 'Home', href: '/dashboard', icon: House },
    { title: 'Activity', href: '/transactions', icon: List },
    { title: 'Budgets', href: '/budgets', icon: PieChart },
    { title: 'More', href: '/more', icon: Ellipsis },
];
const current = computed(() => tabs.find((t) => t.href === path.value)?.href ?? '/more');

// A Home Screen app stays open for days. Coming back after a while reloads the
// page's data, which also renews the sign-in before anything is saved.
let hiddenAt = 0;
useEventListener(document, 'visibilitychange', () => {
    if (document.hidden) hiddenAt = Date.now();
    else if (hiddenAt && Date.now() - hiddenAt > 30 * 60_000 && window.matchMedia('(max-width: 767px)').matches) router.reload();
});
</script>

<template>
    <!-- Keeps the end of each page clear of the bar -->
    <div class="h-[calc(5.5rem+env(safe-area-inset-bottom))] shrink-0 md:hidden print:hidden" aria-hidden="true" />
    <nav
        class="fixed inset-x-0 bottom-0 z-40 flex border-t bg-card/95 px-1 pb-[calc(0.35rem+env(safe-area-inset-bottom))] pt-1.5 backdrop-blur md:hidden print:hidden"
        aria-label="Main"
    >
        <Link
            v-for="t in tabs"
            :key="t.href"
            :href="t.href"
            class="flex min-h-[3.1rem] flex-1 flex-col items-center justify-center gap-0.5 text-[calc(0.78rem*var(--text-scale))] font-semibold"
            :class="current === t.href ? 'text-primary' : 'text-muted-foreground'"
            :aria-current="current === t.href ? 'page' : undefined"
        >
            <component :is="t.icon" class="size-[1.55rem]" aria-hidden="true" />{{ t.title }}
        </Link>
    </nav>
</template>
