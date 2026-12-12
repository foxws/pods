import { show } from '@/actions/Modules/Web/Applications/Controllers/ApplicationTaskController'
import type { ApplicationTaskData, EnvironmentData } from '@/types'
import { router, useHttp } from '@inertiajs/vue3'
import { useToast } from '@nuxt/ui/composables'
import { useEchoNotification } from '@laravel/echo-vue'
import { useIntervalFn } from '@vueuse/core'
import { reactive, ref, toValue, watch, type MaybeRefOrGetter } from 'vue'

type ApplicationTaskFinished = {
  type: string
  environment: string
  task: ApplicationTaskData
}

/**
 * The tasks an open overlay shows, which tell their own outcome, so their notification isn't a toast as well.
 */
const shownTasks = reactive(new Set<string>())

export const isTaskFinished = (task: ApplicationTaskData): boolean =>
  task.status === 'completed' || task.status === 'failed'

export const hasTaskWarnings = (task: ApplicationTaskData): boolean =>
  task.steps.some((step) => step.status === 'warning')

/**
 * Follows an install or a removal in the background by polling it from the database every second and a half until
 * it finishes. The notification that it finished is only a toast for tasks no overlay shows.
 */
export function useApplicationTask(environment: MaybeRefOrGetter<EnvironmentData>) {
  const task = ref<ApplicationTaskData | null>(null)
  const http = useHttp<Record<string, never>, ApplicationTaskData>({})

  const refresh = async (): Promise<void> => {
    const current = task.value

    if (!current || http.processing) {
      return
    }

    try {
      task.value = await http.get(show.url([toValue(environment).id, current.id]))
    } catch {
      // The next poll tries again.
    }
  }

  const { pause, resume } = useIntervalFn(refresh, 1500, { immediate: false })

  watch(task, (current, previous) => {
    if (previous && previous.id !== current?.id) {
      shownTasks.delete(previous.id)
    }

    if (!current) {
      pause()

      return
    }

    shownTasks.add(current.id)

    if (isTaskFinished(current)) {
      pause()

      return
    }

    resume()
  })

  const follow = (queued: ApplicationTaskData): void => {
    task.value = queued
  }

  /**
   * Stops showing the task. It goes on, and its notification is a toast again.
   */
  const dismiss = (): void => {
    task.value = null
  }

  return { task, follow, dismiss }
}

/**
 * Tells the user when one of their tasks in the background finished, on whichever page they're on, unless an overlay
 * shows it already.
 */
export function useApplicationTaskNotifications(userId: string): void {
  const toast = useToast()

  useEchoNotification<ApplicationTaskFinished>(`users.${userId}`, (notification) => {
    if (notification.type !== 'application-task.finished' || shownTasks.has(notification.task.id)) {
      return
    }

    const { task } = notification
    const failed = task.status === 'failed'
    const warnings = hasTaskWarnings(task)

    toast.add({
      title: task.title,
      description: task.summary ?? undefined,
      color: failed ? 'error' : warnings ? 'warning' : 'success',
      icon: failed ? 'i-lucide-circle-x' : warnings ? 'i-lucide-triangle-alert' : 'i-lucide-circle-check',
      actions: failed ? [] : [{ label: 'Open', icon: 'i-lucide-arrow-right', onClick: () => router.visit(task.url) }],
    })
  })
}
