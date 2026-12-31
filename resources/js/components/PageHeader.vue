<script setup lang="ts">
/** The page's name, one line about it, and its main buttons on the right. */
withDefaults(defineProps<{ title: string; phoneText?: boolean }>(), { phoneText: true });
</script>

<template>
    <header class="flex flex-wrap items-start justify-between gap-3 md:flex-nowrap print:hidden">
        <!-- On phones the bar above already shows the name -->
        <div class="min-w-0" :class="$slots.default && phoneText ? '' : 'max-md:hidden'">
            <h1 class="text-xl font-semibold">{{ title }}</h1>
            <p v-if="$slots.default" class="text-sm text-muted-foreground"><slot /></p>
        </div>
        <div v-if="$slots.actions" class="flex shrink-0 flex-wrap items-center gap-2 max-md:w-full md:justify-end"><slot name="actions" /></div>
    </header>
</template>
