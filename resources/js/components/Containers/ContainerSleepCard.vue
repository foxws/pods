<script setup lang="ts">
import { show as showApplication } from '@/actions/Modules/Web/Applications/Controllers/ApplicationController'
import HostError from '@/components/Environments/HostError.vue'
import CardHeader from '@/components/Ui/CardHeader.vue'
import { useSleep } from '@/composables/sleep'
import type { ContainerSleepData, EnvironmentData, HostProperty } from '@/types'
import { computed } from 'vue'

const props = defineProps<{
  environment: EnvironmentData
  sleep?: HostProperty<ContainerSleepData | null>
  /** Whether the Suspend card next to it can pause the container. */
  canSuspend?: boolean
}>()

const data = computed(() => props.sleep?.data ?? null)

const { processing, start, stop } = useSleep(
  () => props.environment.id,
  () => data.value?.application ?? '',
)

const isPod = computed(() => data.value?.quadlet.endsWith('.pod') ?? false)

/**
 * The switch turns sleep on with Pods' drop-in, and off only when that one local drop-in is what turned it on.
 */
const canSwitch = computed(() => data.value !== null && (data.value.unit === null || data.value.unit.drop_in !== null))

const onSwitch = (isOn: boolean): void => {
  if (!data.value) {
    return
  }

  if (isOn) {
    start(data.value.quadlet)
  } else if (data.value.unit?.drop_in) {
    stop(data.value.unit.drop_in)
  }
}
</script>

<template>
  <UCard>
    <template #header>
      <CardHeader
        title="Sleep"
        :description="
          isPod
            ? `Sablier stops its pod, ${data?.quadlet}, while nobody visits, and starts it on the next visit.`
            : 'Sablier stops it while nobody visits, and starts it on the next visit.'
        "
      >
        <template #actions>
          <USwitch
            v-if="data"
            :model-value="data.unit !== null"
            aria-label="Sleep with Sablier while nobody visits"
            :disabled="!canSwitch || processing"
            :loading="processing"
            @update:model-value="onSwitch"
          />
        </template>
      </CardHeader>
    </template>

    <HostError
      v-if="sleep?.error"
      :error="sleep.error"
    />
    <div
      v-else-if="data"
      class="flex flex-col gap-3 text-sm"
    >
      <p
        v-if="data.unit?.woken_by.length"
        class="text-muted"
      >
        Wakes on a visit to
        <span class="font-mono text-xs break-all text-default">{{ data.unit.woken_by.join(', ') }}</span>
      </p>
      <p
        v-else-if="!data.unit"
        class="text-muted"
      >
        Runs all the time.
      </p>

      <UAlert
        v-if="!data.has_route"
        color="warning"
        variant="subtle"
        icon="i-lucide-route-off"
        title="No route of its own reaches it"
        :description="
          canSuspend
            ? 'It would wake with the application\'s main route. For background work, Suspend below fits better: it keeps the website running and pauses only this.'
            : 'It would wake with the application\'s main route. For background work, Suspend fits better: it keeps the website running and pauses only this.'
        "
        :actions="
          canSuspend
            ? []
            : [
                {
                  label: 'Open the application',
                  color: 'warning',
                  variant: 'outline',
                  size: 'xs',
                  to: showApplication.url([environment.id, data.application]),
                },
              ]
        "
      />
      <UAlert
        v-if="data.unit && !data.sablier"
        color="warning"
        variant="subtle"
        icon="i-lucide-triangle-alert"
        title="Sablier isn't running"
        description="Start the Sablier application. Until then, this doesn't sleep."
      />
      <p
        v-if="data.unit && !data.unit.drop_in"
        class="text-muted"
      >
        Its Quadlet or one of its drop-ins turns sleep on. Change it on the application's Quadlet files tab.
      </p>
    </div>
    <USkeleton
      v-else
      class="h-12"
    />
  </UCard>
</template>
