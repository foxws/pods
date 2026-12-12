<script setup lang="ts">
import { isTaskFinished } from '@/composables/applicationTasks'
import type { ApplicationTaskData, EnvironmentData, TaskStepStatus } from '@/types'
import { router } from '@inertiajs/vue3'
import { useTimeoutFn } from '@vueuse/core'
import { computed, ref, watch } from 'vue'

const props = defineProps<{
  environment: EnvironmentData
  task: ApplicationTaskData | null
}>()

const emit = defineEmits<{
  dismiss: []
}>()

const open = computed({
  get: () => props.task !== null,
  set: (value: boolean) => {
    if (!value) {
      emit('dismiss')
    }
  },
})

const stepIcons: Record<TaskStepStatus, { name: string; class: string }> = {
  pending: { name: 'i-lucide-circle-dashed', class: 'text-dimmed' },
  running: { name: 'i-lucide-loader-circle', class: 'text-primary animate-spin' },
  done: { name: 'i-lucide-circle-check', class: 'text-success' },
  warning: { name: 'i-lucide-triangle-alert', class: 'text-warning' },
  failed: { name: 'i-lucide-circle-x', class: 'text-error' },
}

const finished = computed(() => (props.task ? isTaskFinished(props.task) : false))

/**
 * Whether the task has waited for a worker long enough that the worker may be paused.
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
  () => props.task?.id,
  () => {
    waitingLong.value = false
    stopWaiting()

    if (props.task?.status === 'pending') {
      startWaiting()
    }
  },
  { immediate: true },
)

const description = computed(() => {
  const task = props.task

  if (!task || finished.value) {
    return undefined
  }

  if (task.status === 'pending') {
    return 'Waiting for the queue worker to pick it up.'
  }

  return task.kind === 'install'
    ? `Pods installs it on ${props.environment.name} in the background.`
    : `Pods removes it from ${props.environment.name} in the background.`
})

const next = computed(() => {
  const task = props.task

  if (task?.status !== 'completed') {
    return null
  }

  return task.kind === 'install' ? 'Open application' : 'Go to applications'
})

const goNext = (): void => {
  const task = props.task

  if (!task) {
    return
  }

  emit('dismiss')
  router.visit(task.url)
}
</script>

<template>
  <UModal
    v-model:open="open"
    :title="task?.title ?? ''"
    :description="description"
    :ui="{ footer: 'justify-end' }"
  >
    <template #body>
      <div
        v-if="task"
        class="flex flex-col gap-4"
      >
        <ol class="flex flex-col gap-3">
          <li
            v-for="step in task.steps"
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
                class="text-sm wrap-break-word text-muted"
              >
                {{ step.message }}
              </span>
            </div>
          </li>
        </ol>

        <UAlert
          v-if="waitingLong && task.status === 'pending'"
          color="warning"
          variant="subtle"
          icon="i-lucide-hourglass"
          title="No worker has picked it up yet"
          description="Pods' queue container may be paused by suspend. A visit to Pods through the Pods proxy wakes it, but not one on 127.0.0.1:9393, through an SSH tunnel, or through a proxy site lpod wrote: then start Pods' application from its page, or save its routes once so the proxy logs visits."
        />

        <UAlert
          v-if="task.status === 'failed' && !task.steps.some((step) => step.status === 'failed')"
          color="error"
          variant="subtle"
          icon="i-lucide-circle-x"
          :description="task.summary ?? undefined"
        />

        <p
          v-if="!finished"
          class="text-sm text-muted"
        >
          You can close this: Pods goes on, and lets you know when it's done.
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
        v-if="next"
        :label="next"
        trailing-icon="i-lucide-arrow-right"
        @click.prevent="goNext"
      />
    </template>
  </UModal>
</template>
