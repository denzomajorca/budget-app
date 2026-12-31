<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import PhoneHeader from '@/components/phone/PhoneHeader.vue';
import PhoneTabBar from '@/components/phone/PhoneTabBar.vue';
import type { BreadcrumbItemType } from '@/types';

interface Props {
    breadcrumbs?: BreadcrumbItemType[];
}

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});
</script>

<template>
    <AppShell variant="sidebar">
        <AppSidebar />
        <AppContent variant="sidebar">
            <AppSidebarHeader class="max-md:hidden" :breadcrumbs="breadcrumbs" />
            <PhoneHeader :breadcrumbs="breadcrumbs" />
            <slot />
            <PhoneTabBar />
        </AppContent>
    </AppShell>
</template>
