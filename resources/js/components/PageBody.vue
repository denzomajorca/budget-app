<script setup lang="ts">
/** Every page's content sits in one of these, so all pages share one width and spacing. */
</script>

<template>
    <div class="mx-auto flex w-full min-w-0 max-w-6xl flex-1 flex-col gap-4 p-4 print:max-w-none print:p-0">
        <slot />
    </div>
</template>
