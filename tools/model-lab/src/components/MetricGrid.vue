<script setup lang="ts">
defineProps<{
    items: { label: string; value: string; hint?: string; strong?: boolean }[];
}>();
</script>

<template>
    <div class="grid">
        <div v-for="item in items" :key="item.label" class="tile" :class="{ strong: item.strong }" :title="item.hint">
            <div class="value mono">{{ item.value }}</div>
            <div class="label">{{ item.label }}</div>
        </div>
    </div>
</template>

<style scoped>
.grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
    gap: 8px;
}

.tile {
    background: var(--panel-2);
    border: 1px solid var(--line);
    border-radius: 8px;
    padding: 8px 10px;
}

.tile.strong {
    border-color: color-mix(in srgb, var(--accent) 55%, var(--line));
}

.value {
    font-size: 17px;
    font-weight: 600;
    white-space: nowrap;
}

.label {
    color: var(--muted);
    font-size: 11px;
}
</style>
