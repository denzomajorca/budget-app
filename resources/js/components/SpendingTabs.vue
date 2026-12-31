<script setup lang="ts">
import Segmented from '@/components/Segmented.vue';

defineProps<{ current: 'compare' | 'monthly' }>();
const tabs = [
    { value: 'compare', label: 'Compare periods', href: route('spending') },
    { value: 'monthly', label: 'By month', href: route('spending.monthly') },
];
</script>

<template>
    <Segmented tabs label="Spending view" :value="current" :options="tabs" />
</template>
