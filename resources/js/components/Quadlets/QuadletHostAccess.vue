<script setup lang="ts">
import type { QuadletHostAccessData } from '@/types'
import { hostAccessLabel, isUnlabelledBind } from '@/utils/quadlet'

defineProps<{
  access: QuadletHostAccessData[]
}>()
</script>

<template>
  <UAlert
    color="warning"
    variant="subtle"
    icon="i-lucide-hard-drive"
    title="Reaches the host"
  >
    <template #description>
      <p>
        These lines give the containers more than their own storage and network. Check them before you install or save
        the files.
      </p>
      <ul class="mt-2 flex max-h-64 flex-col gap-1.5 overflow-y-auto">
        <li
          v-for="line in access"
          :key="`${line.file}:${line.key}=${line.value}`"
          class="flex flex-col"
        >
          <span class="text-xs font-medium">{{ hostAccessLabel(line.kind) }} · {{ line.file }}</span>
          <code class="font-mono text-xs break-all">{{ line.key }}={{ line.value }}</code>
          <span
            v-if="isUnlabelledBind(line)"
            class="text-xs"
          >
            No SELinux label: on a host with SELinux enforcing, the container can't read this folder. Add Z, or z when
            other applications share the folder. Hosts without SELinux ignore it.
          </span>
        </li>
      </ul>
    </template>
  </UAlert>
</template>
