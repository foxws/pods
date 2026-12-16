<script setup lang="ts">
defineProps<{
  title: string
  description?: string
}>()
</script>

<template>
  <div class="flex flex-wrap items-start justify-between gap-4">
    <div class="flex min-w-0 flex-col gap-1">
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <h1 class="min-w-0 text-2xl font-semibold tracking-tight wrap-anywhere text-highlighted">{{ title }}</h1>
        <slot name="badge" />
      </div>

      <p
        v-if="description || $slots.description"
        class="wrap-anywhere text-muted"
      >
        <slot name="description">{{ description }}</slot>
      </p>
    </div>

    <div
      v-if="$slots.actions"
      class="flex flex-wrap gap-2"
    >
      <slot name="actions" />
    </div>
  </div>
</template>
