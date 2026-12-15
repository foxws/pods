<script setup lang="ts">
import { destroy as disableSuspend } from '@/actions/Modules/Web/Applications/Controllers/ApplicationSuspendController'
import ApplicationSuspendModal from '@/components/Applications/ApplicationSuspendModal.vue'
import HostError from '@/components/Environments/HostError.vue'
import CardHeader from '@/components/Ui/CardHeader.vue'
import ConfirmModal from '@/components/Ui/ConfirmModal.vue'
import { useLiveVisit } from '@/composables/hostActions'
import type { ContainerSuspendData, EnvironmentData, HostProperty, ManifestSuspendData } from '@/types'
import { router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'

const props = defineProps<{
  environment: EnvironmentData
  suspend?: HostProperty<ContainerSuspendData | null>
}>()

const data = computed(() => props.suspend?.data ?? null)

const settings = computed(() => (data.value?.suspend.enabled ? data.value.suspend.settings : null))

const isPausing = computed(() => !!data.value && !!settings.value?.containers.includes(data.value.container))

const isPaused = computed(() => !!data.value && data.value.suspend.paused.includes(data.value.container))

/**
 * Turning it on needs the file the proxy writes visits to, which Pods can only name once it knows the host user's home.
 */
const canSuspend = computed(() => !!data.value?.suggestion.visits)

const defaults = ref<ManifestSuspendData | null>(null)

const isConfiguring = ref(false)

const isDisabling = ref(false)

const isTurningOff = ref(false)

/**
 * On adds the container to what suspend pauses now, or to what pods.yml suggests. Off takes it out again,
 * and turns suspend off when it's the only container.
 */
const onSwitch = (isOn: boolean): void => {
  if (!data.value) {
    return
  }

  const { container } = data.value
  const base = settings.value ?? data.value.suggestion.settings

  if (isOn) {
    defaults.value = {
      containers: [...new Set([...base.containers, container])],
      after: base.after,
      idle_command: base.idle_command,
    }
    isConfiguring.value = true

    return
  }

  const containers = base.containers.filter((name) => name !== container)

  if (containers.length === 0) {
    isDisabling.value = true

    return
  }

  defaults.value = {
    containers,
    after: base.after,
    idle_command: base.idle_command?.container === container ? null : base.idle_command,
  }
  isConfiguring.value = true
}

const liveVisit = useLiveVisit()

const onDisable = (close: () => void): void => {
  if (!data.value) {
    return
  }

  router.delete(disableSuspend.url([props.environment.id, data.value.application]), {
    ...liveVisit(),
    onStart: () => (isTurningOff.value = true),
    onFinish: () => (isTurningOff.value = false),
    onSuccess: () => close(),
  })
}
</script>

<template>
  <UCard>
    <template #header>
      <CardHeader
        title="Suspend"
        description="Pauses it while nobody visits the application, and starts it again on the next visit."
      >
        <template #actions>
          <USwitch
            v-if="data"
            :model-value="isPausing"
            aria-label="Pause while nobody visits"
            :disabled="!canSuspend && !isPausing"
            @update:model-value="onSwitch"
          />
        </template>
      </CardHeader>
    </template>

    <HostError
      v-if="suspend?.error"
      :error="suspend.error"
    />
    <div
      v-else-if="data && settings && isPausing"
      class="flex flex-col gap-3 text-sm"
    >
      <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
        <dt class="text-muted">Now</dt>
        <dd>{{ isPaused ? 'Paused' : 'Running' }}</dd>

        <dt class="text-muted">Quiet for</dt>
        <dd class="font-mono text-xs">{{ settings.after }}</dd>

        <template v-if="settings.idle_command">
          <dt class="text-muted">Idle command</dt>
          <dd class="font-mono text-xs break-all">
            {{ settings.idle_command.command }} in {{ settings.idle_command.container }}
          </dd>
        </template>
      </dl>

      <UButton
        label="Edit"
        icon="i-lucide-pencil"
        color="neutral"
        variant="outline"
        size="sm"
        class="self-start"
        :disabled="!canSuspend"
        @click="
          () => {
            defaults = null
            isConfiguring = true
          }
        "
      />
    </div>
    <p
      v-else-if="data && !canSuspend"
      class="text-sm text-muted"
    >
      Pods doesn't know this host user's home directory yet. Update lpod in the host's settings, then Check again.
    </p>
    <p
      v-else-if="data"
      class="text-sm text-muted"
    >
      Runs all the time.
      <template v-if="data.suggestion.from_manifest && data.suggestion.settings.containers.includes(data.container)">
        The application's pods.yml suggests pausing it.
      </template>
    </p>
    <USkeleton
      v-else
      class="h-12"
    />

    <ApplicationSuspendModal
      v-if="data"
      v-model:open="isConfiguring"
      :environment="environment"
      :application="data.application"
      :suggestion="data.suggestion"
      :current="settings"
      :defaults="defaults"
    />

    <ConfirmModal
      v-if="data"
      v-model:open="isDisabling"
      :title="`Keep ${data.application}'s background work running?`"
      description="Starts what's paused now, and removes suspend's timer and units."
      confirm-label="Stop pausing"
      :processing="isTurningOff"
      @confirm="onDisable"
    />
  </UCard>
</template>
