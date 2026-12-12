import { useApplicationTask, useApplicationTaskNotifications } from '@/composables/applicationTasks'
import type { ApplicationTaskData, EnvironmentData } from '@/types'
import { afterEach, describe, expect, it, vi } from 'vite-plus/test'
import { nextTick, ref } from 'vue'

const http = vi.hoisted(() => ({ processing: false, get: vi.fn<(url: string) => Promise<unknown>>() }))
const toast = vi.hoisted(() => ({ add: vi.fn<(toast: { title: string }) => void>() }))
const echo = vi.hoisted(() => ({ listener: undefined as ((notification: unknown) => void) | undefined }))

vi.mock('@inertiajs/vue3', () => ({
  router: { visit: vi.fn<(url: string) => void>() },
  useHttp: () => http,
}))

vi.mock('@nuxt/ui/composables', () => ({ useToast: () => toast }))

vi.mock('@laravel/echo-vue', () => ({
  useEchoNotification: (_channel: string, listener: (notification: unknown) => void) => {
    echo.listener = listener
  },
}))

vi.mock('@/actions/Modules/Web/Applications/Controllers/ApplicationTaskController', () => ({
  show: { url: ([environment, task]: [string, string]) => `/tasks/${environment}/${task}` },
}))

// The tests run without a DOM, where VueUse never starts an interval, so they take the poll and its controls.
const poll = vi.hoisted(() => ({
  refresh: undefined as (() => Promise<void>) | undefined,
  pause: vi.fn<() => void>(),
  resume: vi.fn<() => void>(),
}))

vi.mock('@vueuse/core', () => ({
  useIntervalFn: (refresh: () => Promise<void>) => {
    poll.refresh = refresh

    return { isActive: ref(false), pause: poll.pause, resume: poll.resume }
  },
}))

const environment = { id: 'env', name: 'homelab' } as EnvironmentData

const taskOf = (id: string, status: ApplicationTaskData['status']): ApplicationTaskData => ({
  id,
  application: 'uptime-kuma',
  kind: 'install',
  title: status === 'completed' ? 'uptime-kuma is installed' : 'Installing uptime-kuma',
  summary: status === 'completed' ? 'Pods installed it on homelab.' : null,
  url: '/environments/env/applications/uptime-kuma',
  status,
  steps: [
    {
      step: 'files',
      label: 'Install the Quadlet files',
      status: status === 'completed' ? 'done' : 'running',
      message: null,
    },
  ],
  error: null,
  created_at: '2026-12-12 10:00:00',
  finished_at: null,
})

describe('useApplicationTask', () => {
  afterEach(() => {
    vi.clearAllMocks()
  })

  it('polls a task until it finishes', async () => {
    const { task, follow } = useApplicationTask(environment)

    follow(taskOf('a', 'running'))
    await nextTick()
    expect(poll.resume).toHaveBeenCalledOnce()

    http.get.mockResolvedValueOnce(taskOf('a', 'completed'))
    await poll.refresh?.()
    await nextTick()

    expect(http.get).toHaveBeenCalledExactlyOnceWith('/tasks/env/a')
    expect(task.value?.status).toBe('completed')
    expect(poll.pause).toHaveBeenCalledOnce()
  })
})

describe('useApplicationTaskNotifications', () => {
  afterEach(() => {
    vi.clearAllMocks()
  })

  const finished = (task: ApplicationTaskData) => ({
    type: 'application-task.finished',
    environment: 'homelab',
    task,
  })

  it('is a toast for a task no overlay shows', () => {
    useApplicationTaskNotifications('1')

    echo.listener?.(finished(taskOf('b', 'completed')))

    expect(toast.add).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ title: 'uptime-kuma is installed' }))
  })

  it('leaves a task an overlay shows to the overlay, until it is closed', async () => {
    const { follow, dismiss } = useApplicationTask(environment)
    useApplicationTaskNotifications('1')

    follow(taskOf('c', 'running'))
    await nextTick()
    echo.listener?.(finished(taskOf('c', 'completed')))
    expect(toast.add).not.toHaveBeenCalled()

    dismiss()
    await nextTick()
    echo.listener?.(finished(taskOf('c', 'completed')))
    expect(toast.add).toHaveBeenCalledOnce()
  })
})
