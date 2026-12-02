<script setup lang="ts">
import type { GitTagData } from '@/types'
import { computed } from 'vue'

const props = defineProps<{
  update: GitTagData
}>()

const description = computed(() =>
  props.update.commit ? `Update to ${props.update.name} (${props.update.commit})` : `Update to ${props.update.name}`,
)
</script>

<template>
  <UBadge
    color="primary"
    variant="subtle"
    size="sm"
    icon="i-lucide-circle-fading-arrow-up"
    label="Update"
    :title="description"
    :aria-label="description"
  />
</template>
