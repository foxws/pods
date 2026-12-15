<script setup lang="ts">
import { create as createApplication } from '@/actions/Modules/Web/Applications/Controllers/ApplicationController'
import HostError from '@/components/Environments/HostError.vue'
import CardHeader from '@/components/Ui/CardHeader.vue'
import ConfirmModal from '@/components/Ui/ConfirmModal.vue'
import { useSleep } from '@/composables/sleep'
import type { ApplicationSleepData, EnvironmentData, HostProperty, SleepUnitData } from '@/types'
import { computed, ref } from 'vue'

const props = defineProps<{
  environment: EnvironmentData
  application: string
  sleep?: HostProperty<ApplicationSleepData>
}>()

const data = computed(() => props.sleep?.data ?? null)

const { processing, stop } = useSleep(
  () => props.environment.id,
  () => props.application,
)

const stopping = ref<SleepUnitData | null>(null)

const isStopping = computed({
  get: () => stopping.value !== null,
  set: (isOpen: boolean) => {
    if (!isOpen) {
      stopping.value = null
    }
  },
})

const onStop = (close: () => void): void => {
  if (stopping.value?.drop_in) {
    stop(stopping.value.drop_in, close)
  }
}
</script>

<template>
  <UCard>
    <template #header>
      <CardHeader
        title="Sleep"
        description="Sablier stops these while nobody visits, and starts them on the next visit."
      />
    </template>

    <HostError
      v-if="sleep?.error"
      :error="sleep.error"
    />
    <div
      v-else-if="data"
      class="flex flex-col gap-4 text-sm"
    >
      <UAlert
        v-if="!data.sablier"
        color="warning"
        variant="subtle"
        icon="i-lucide-triangle-alert"
        title="Sablier isn't running"
        description="Install the Sablier application from the catalog and start it. Until then, nothing sleeps."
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

      <ul class="flex flex-col divide-y divide-default">
        <li
          v-for="unit in data.units"
          :key="unit.quadlet"
          class="flex flex-col gap-2 py-3 first:pt-0 last:pb-0"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
              <span class="font-mono text-xs break-all">{{ unit.quadlet }}</span>
              <UBadge
                :label="unit.awake ? 'Awake' : 'Asleep'"
                :color="unit.awake ? 'success' : 'info'"
                :icon="unit.awake ? 'i-lucide-sun' : 'i-lucide-moon'"
                variant="subtle"
                size="sm"
              />
            </div>
            <UButton
              v-if="unit.drop_in"
              label="Stop sleeping"
              color="neutral"
              variant="outline"
              size="xs"
              @click="stopping = unit"
            />
          </div>

          <p
            v-if="unit.woken_by.length"
            class="text-muted"
          >
            Wakes on a visit to
            <span class="font-mono text-xs break-all text-default">{{ unit.woken_by.join(', ') }}</span>
          </p>
          <p
            v-else
            class="text-muted"
          >
            No route wakes it yet. Add one on the Routes card.
          </p>

          <p
            v-if="!unit.has_route && unit.woken_by.length"
            class="text-muted"
          >
            No route of its own reaches it, so it wakes with the main route. Suspend fits background work better: it
            keeps the website running and pauses only this.
          </p>
          <p
            v-if="!unit.drop_in"
            class="text-muted"
          >
            Its Quadlet or one of its drop-ins turns sleep on. Change it on the Quadlet files tab.
          </p>
        </li>
      </ul>
    </div>
    <USkeleton
      v-else
      class="h-12"
    />

    <ConfirmModal
      v-model:open="isStopping"
      :title="`Keep ${stopping?.quadlet ?? ''} running?`"
      :description="`Removes ${stopping?.drop_in ?? ''} and restarts ${application}, so it runs all the time again.`"
      confirm-label="Stop sleeping"
      :processing="processing"
      @confirm="onStop"
    />
  </UCard>
</template>
