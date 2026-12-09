<script setup lang="ts">
import { useQuadletTypes } from '@/composables/quadlets'
import type { EnvironmentData } from '@/types'
import { quadletDocsUrl } from '@/utils/quadlet'
import { computed } from 'vue'

const props = defineProps<{
  environment: EnvironmentData
  /** The Quadlet or drop-in whose keys the page describes. */
  name: string
}>()

const quadletTypes = useQuadletTypes()

const url = computed(() => quadletDocsUrl(props.name, quadletTypes.value, props.environment.podman))
</script>

<template>
  <ULink
    v-if="url"
    :to="url"
    target="_blank"
    class="inline-flex items-center gap-1 text-xs hover:underline"
  >
    Keys in Podman's docs
    <UIcon
      name="i-lucide-external-link"
      class="size-3"
    />
  </ULink>
</template>
