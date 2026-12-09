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
  <UButton
    v-if="url"
    :to="url"
    target="_blank"
    variant="link"
    color="neutral"
    size="xs"
    trailing-icon="i-lucide-external-link"
    label="Podman's docs"
    class="p-0"
    :ui="{ trailingIcon: 'size-3' }"
  />
</template>
