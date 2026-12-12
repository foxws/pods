<script setup lang="ts">
import { show as applicationShow } from '@/actions/Modules/Web/Applications/Controllers/ApplicationController'
import { hasInstallWarnings, isInstallFinished } from '@/composables/applicationInstalls'
import type { ApplicationInstallData, EnvironmentData, InstallStepStatus } from '@/types'
import { router } from '@inertiajs/vue3'
import { useTimeoutFn } from '@vueuse/core'
import { computed, ref, watch } from 'vue'

const props = defineProps<{
  environment: EnvironmentData
  install: ApplicationInstallData | null
}>()

const emit = defineEmits<{
  dismiss: []
}>()

const open = computed({
  get: () => props.install !== null,
  set: (value: boolean) => {
    if (!value) {
      emit('dismiss')
    }
  },
})

const stepIcons: Record<InstallStepStatus, { name: string; class: string }> = {
  pending: { name: 'i-lucide-circle-dashed', class: 'text-dimmed' },
  running: { name: 'i-lucide-loader-circle', class: 'text-primary animate-spin' },
  done: { name: 'i-lucide-circle-check', class: 'text-success' },
  warning: { name: 'i-lucide-triangle-alert', class: 'text-warning' },
  failed: { name: 'i-lucide-circle-x', class: 'text-error' },
}

const finished = computed(() => (props.install ? isInstallFinished(props.install) : false))

/**
 * Whether the install has waited for a worker long enough that the worker may be paused.
 */
const waitingLong = ref(false)

const { start: startWaiting, stop: stopWaiting } = useTimeoutFn(
  () => {
    waitingLong.value = true
  },
  15_000,
  { immediate: false },
)

watch(
  () => props.install?.id,
  () => {
    waitingLong.value = false
    stopWaiting()

    if (props.install?.status === 'pending') {
      startWaiting()
    }
  },
  { immediate: true },
)

const title = computed(() => {
  const install = props.install

  if (!install) {
    return ''
  }

  if (install.status === 'failed') {
    return `${install.application} wasn't installed`
  }

  if (install.status === 'completed') {
    return hasInstallWarnings(install)
      ? `${install.application} is installed, but not all of it is set up`
      : `${install.application} is installed`
  }

  return `Installing ${install.application}`
})

const description = computed(() => {
  const install = props.install

  if (!install || finished.value) {
    return undefined
  }

  return install.status === 'pending'
    ? 'Waiting for the queue worker to pick the install up.'
    : `Pods installs it on ${props.environment.name} in the background.`
})

const openApplication = (): void => {
  const install = props.install

  if (!install) {
    return
  }

  emit('dismiss')
  router.visit(applicationShow.url([props.environment.id, install.application]))
}
</script>

<template>
  <UModal
    v-model:open="open"
    :title="title"
    :description="description"
    :ui="{ footer: 'justify-end' }"
  >
    <template #body>
      <div
        v-if="install"
        class="flex flex-col gap-4"
      >
        <ol class="flex flex-col gap-3">
          <li
            v-for="step in install.steps"
            :key="step.step"
            class="flex items-start gap-3"
          >
            <UIcon
              :name="stepIcons[step.status].name"
              :class="['mt-0.5 size-5 shrink-0', stepIcons[step.status].class]"
            />
            <div class="flex min-w-0 flex-col">
              <span :class="step.status === 'pending' ? 'text-muted' : 'text-highlighted'">{{ step.label }}</span>
              <span
                v-if="step.message"
                class="text-sm break-words text-muted"
              >
                {{ step.message }}
              </span>
            </div>
          </li>
        </ol>

        <UAlert
          v-if="waitingLong && install.status === 'pending'"
          color="warning"
          variant="subtle"
          icon="i-lucide-hourglass"
          title="No worker has picked the install up yet"
          description="Pods' queue container may be paused by suspend. A visit to Pods through the Pods proxy wakes it, but not one on 127.0.0.1:9393, through an SSH tunnel, or through a proxy site lpod wrote: then start Pods' application from its page, or save its routes once so the proxy logs visits."
        />

        <UAlert
          v-if="install.status === 'failed' && !install.steps.some((step) => step.status === 'failed')"
          color="error"
          variant="subtle"
          icon="i-lucide-circle-x"
          :description="install.error ?? 'The install stopped before it finished.'"
        />

        <p
          v-if="!finished"
          class="text-sm text-muted"
        >
          You can close this: the install goes on, and Pods lets you know when it's done.
        </p>
      </div>
    </template>

    <template #footer="{ close }">
      <UButton
        :label="finished ? 'Close' : 'Continue in the background'"
        color="neutral"
        variant="soft"
        @click.prevent="close"
      />

      <UButton
        v-if="install?.status === 'completed'"
        label="Open application"
        trailing-icon="i-lucide-arrow-right"
        @click.prevent="openApplication"
      />
    </template>
  </UModal>
</template>
