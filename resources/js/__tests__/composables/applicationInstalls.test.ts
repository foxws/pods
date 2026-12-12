import { useApplicationInstall, useApplicationInstallNotifications } from '@/composables/applicationInstalls'
import type { ApplicationInstallData, EnvironmentData } from '@/types'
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

vi.mock('@/actions/Modules/Web/Applications/Controllers/ApplicationInstallController', () => ({
  show: { url: ([environment, install]: [string, string]) => `/installs/${environment}/${install}` },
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

const installOf = (id: string, status: ApplicationInstallData['status']): ApplicationInstallData => ({
  id,
  application: 'uptime-kuma',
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

describe('useApplicationInstall', () => {
  afterEach(() => {
    vi.clearAllMocks()
  })

  it('polls an install until it finishes', async () => {
    const { install, follow } = useApplicationInstall(environment)

    follow(installOf('a', 'running'))
    await nextTick()
    expect(poll.resume).toHaveBeenCalledOnce()

    http.get.mockResolvedValueOnce(installOf('a', 'completed'))
    await poll.refresh?.()
    await nextTick()

    expect(http.get).toHaveBeenCalledExactlyOnceWith('/installs/env/a')
    expect(install.value?.status).toBe('completed')
    expect(poll.pause).toHaveBeenCalledOnce()
  })
})

describe('useApplicationInstallNotifications', () => {
  afterEach(() => {
    vi.clearAllMocks()
  })

  const finished = (install: ApplicationInstallData) => ({
    type: 'application-install.finished',
    environment: 'homelab',
    url: '/environments/env/applications/uptime-kuma',
    install,
  })

  it('is a toast for an install no overlay shows', () => {
    useApplicationInstallNotifications('1')

    echo.listener?.(finished(installOf('b', 'completed')))

    expect(toast.add).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ title: 'uptime-kuma is installed' }))
  })

  it('leaves an install an overlay shows to the overlay, until it is closed', async () => {
    const { follow, dismiss } = useApplicationInstall(environment)
    useApplicationInstallNotifications('1')

    follow(installOf('c', 'running'))
    await nextTick()
    echo.listener?.(finished(installOf('c', 'completed')))
    expect(toast.add).not.toHaveBeenCalled()

    dismiss()
    await nextTick()
    echo.listener?.(finished(installOf('c', 'completed')))
    expect(toast.add).toHaveBeenCalledOnce()
  })
})
