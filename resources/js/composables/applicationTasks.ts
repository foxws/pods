import { show } from '@/actions/Modules/Web/Applications/Controllers/ApplicationTaskController'
import type { ApplicationTaskData, EnvironmentData } from '@/types'
import { router, useHttp } from '@inertiajs/vue3'
import { useToast } from '@nuxt/ui/composables'
import { useConnectionStatus, useEchoNotification } from '@laravel/echo-vue'
import { useIntervalFn } from '@vueuse/core'
import { computed, onScopeDispose, reactive, ref, toValue, watch, type MaybeRefOrGetter } from 'vue'

type ApplicationTaskFinished = {
  type: string
  environment: string
  task: ApplicationTaskData
}

/**
 * The payload of `ActivityChanged`, which names the task or export that changed.
 */
type ActivityChanged = {
  kind: 'application-task' | 'volume-export'
  id: string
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
 * Follows an install or a removal in the background until it finishes, reading it from the database each time
 * `ActivityChanged` names it. That broadcast already refreshes the shared `activity` prop, so this listens through
 * Inertia's `live` event rather than a channel of its own, which echo-vue would leave when the overlay unmounts, taking
 * the prop's listener with it. A poll stays as a fallback: every second and a half while Reverb is unreachable, and
 * every 15 seconds for a broadcast that was missed. The notification that it finished is only a toast for tasks no
 * overlay shows.
 */
export function useApplicationTask(environment: MaybeRefOrGetter<EnvironmentData>) {
  const task = ref<ApplicationTaskData | null>(null)
  const http = useHttp<Record<string, never>, ApplicationTaskData>({})

  /**
   * Whether the task changed while it was being read, so it's read again once that finishes.
   */
  let isStale = false

  const refresh = async (): Promise<void> => {
    const current = task.value

    if (!current) {
      return
    }

    if (http.processing) {
      isStale = true

      return
    }

    try {
      task.value = await http.get(show.url([toValue(environment).id, current.id]))
    } catch {
      // The next poll tries again.
    }

    if (isStale) {
      isStale = false
      await refresh()
    }
  }

  const connection = useConnectionStatus()

  const interval = computed(() => (connection.value === 'connected' ? 15_000 : 1_500))

  const { pause, resume } = useIntervalFn(refresh, interval, { immediate: false })

  const stopListening = router.on('live', (event) => {
    const changed = event.detail.payload as Partial<ActivityChanged> | null
    const current = task.value

    if (current && changed?.kind === 'application-task' && changed.id === current.id && !isTaskFinished(current)) {
      void refresh()
    }
  })

  onScopeDispose(stopListening)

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
