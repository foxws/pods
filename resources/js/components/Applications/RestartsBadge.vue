<script setup lang="ts">
defineProps<{
  /** The times systemd restarted the units by itself since they were last started by hand. */
  restarts: number | null
}>()
</script>

<template>
  <UTooltip
    v-if="restarts"
    :text="`systemd restarted it ${restarts} ${restarts === 1 ? 'time' : 'times'} by itself since it was last started by hand. Its logs say why.`"
  >
    <UBadge
      color="warning"
      variant="subtle"
      icon="i-lucide-rotate-ccw"
      :label="`${restarts}×`"
      :aria-label="`Restarted ${restarts} ${restarts === 1 ? 'time' : 'times'}`"
    />
  </UTooltip>
</template>
