<script setup lang="ts">
import HostError from '@/components/Environments/HostError.vue'
import CardHeader from '@/components/Ui/CardHeader.vue'
import type { ApplicationSleepData, HostProperty } from '@/types'
import { computed } from 'vue'

const props = defineProps<{
  sleep?: HostProperty<ApplicationSleepData>
  sleeping: boolean
}>()

const data = computed(() => props.sleep?.data ?? null)
</script>

<template>
  <UCard>
    <template #header>
      <CardHeader
        title="Sleep"
        description="Sablier stops it while nobody visits, and starts it on the next visit."
      />
    </template>

    <HostError
      v-if="sleep?.error"
      :error="sleep.error"
    />
    <div
      v-else-if="data"
      class="flex flex-col gap-3 text-sm"
    >
      <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
        <dt class="text-muted">Now</dt>
        <dd>{{ sleeping ? 'Asleep until the next visit' : 'Awake' }}</dd>

        <dt class="text-muted">Units</dt>
        <dd class="font-mono text-xs break-all">{{ data.units.join(', ') }}</dd>
      </dl>

      <UAlert
        v-if="!data.sablier"
        color="warning"
        variant="subtle"
        icon="i-lucide-triangle-alert"
        title="Sablier isn't running on this host"
        description="Its routes go straight to its containers until Sablier runs. Start it, then save its drop-in again, so the proxy sends them through Sablier."
      />
      <p
        v-else
        class="text-muted"
      >
        Suspend is off while it sleeps with Sablier. Remove its [X-Sablier] drop-in on the Quadlet files tab to stop
        sleeping.
      </p>
    </div>
    <USkeleton
      v-else
      class="h-12"
    />
  </UCard>
</template>
