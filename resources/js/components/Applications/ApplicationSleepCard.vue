<script setup lang="ts">
import { create as createApplication } from '@/actions/Modules/Web/Applications/Controllers/ApplicationController'
import HostError from '@/components/Environments/HostError.vue'
import CardHeader from '@/components/Ui/CardHeader.vue'
import type { ApplicationSleepData, EnvironmentData, HostProperty } from '@/types'
import { computed } from 'vue'

const props = defineProps<{
  environment: EnvironmentData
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
        title="Sablier isn't running"
        description="Install the Sablier application from the catalog and start it. Until then, this application doesn't sleep."
        :actions="[
          {
            label: 'Open the catalog',
            color: 'warning',
            variant: 'outline',
            size: 'xs',
            to: createApplication.url(environment.id),
          },
        ]"
      />
      <p
        v-else
        class="text-muted"
      >
        Suspend can still pause its other containers, such as a queue worker. To stop sleeping, remove the [X-Sablier]
        drop-in on the Quadlet files tab.
      </p>
    </div>
    <USkeleton
      v-else
      class="h-12"
    />
  </UCard>
</template>
