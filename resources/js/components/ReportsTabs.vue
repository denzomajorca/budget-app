<script setup lang="ts">
import Segmented from '@/components/Segmented.vue';

defineProps<{ current: 'cashflow' | 'networth' | 'budget' | 'payees' | 'year' }>();
const tabs = [
    { value: 'cashflow', label: 'Cash flow', href: route('reports.cashflow') },
    { value: 'networth', label: 'Net worth', href: route('reports.networth') },
    { value: 'budget', label: 'Budget vs actual', href: route('reports.budget') },
    { value: 'payees', label: 'Payees', href: route('reports.payees') },
    { value: 'year', label: 'Year in review', href: route('reports.year') },
];
</script>

<template>
    <Segmented tabs label="Reports" :value="current" :options="tabs" />
</template>
