<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(defineProps<{ values: number[]; max?: number; color?: string; height?: number }>(), {
    max: undefined,
    color: 'var(--accent)',
    height: 36,
});

const width = 200;

const path = computed(() => {
    const xs = props.values;

    if (xs.length < 2) {
        return '';
    }

    const top = props.max ?? Math.max(...xs, 1);
    const step = width / (xs.length - 1);

    return xs.map((v, i) => `${i === 0 ? 'M' : 'L'}${(i * step).toFixed(1)},${(props.height - (Math.min(v, top) / top) * (props.height - 2) - 1).toFixed(1)}`).join(' ');
});
</script>

<template>
    <svg :viewBox="`0 0 ${width} ${height}`" preserveAspectRatio="none" :style="{ height: `${height}px` }">
        <path v-if="path" :d="`${path} L${width},${height} L0,${height} Z`" :fill="color" opacity="0.12" />
        <path v-if="path" :d="path" :stroke="color" fill="none" stroke-width="1.5" vector-effect="non-scaling-stroke" />
    </svg>
</template>

<style scoped>
svg {
    width: 100%;
    display: block;
}
</style>
