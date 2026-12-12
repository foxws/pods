import { show } from '@/actions/Modules/Web/Applications/Controllers/ApplicationInstallController'
import type { ApplicationInstallData, EnvironmentData } from '@/types'
import { router, useHttp } from '@inertiajs/vue3'
import { useToast } from '@nuxt/ui/composables'
import { useEchoNotification } from '@laravel/echo-vue'
import { useIntervalFn } from '@vueuse/core'
import { reactive, ref, toValue, watch, type MaybeRefOrGetter } from 'vue'

type ApplicationInstallFinished = {
  type: string
  environment: string
  url: string
  install: ApplicationInstallData
}

/**
 * The installs an open overlay shows, which tell their own outcome, so their notification isn't a toast as well.
 */
const shownInstalls = reactive(new Set<string>())

export const isInstallFinished = (install: ApplicationInstallData): boolean =>
  install.status === 'completed' || install.status === 'failed'

export const hasInstallWarnings = (install: ApplicationInstallData): boolean =>
  install.steps.some((step) => step.status === 'warning')

/**
 * Follows an install in the background by polling it from the database every second and a half until it finishes.
 * The notification that it finished is only a toast for installs no overlay shows.
 */
export function useApplicationInstall(environment: MaybeRefOrGetter<EnvironmentData>) {
  const install = ref<ApplicationInstallData | null>(null)
  const http = useHttp<Record<string, never>, ApplicationInstallData>({})

  const refresh = async (): Promise<void> => {
    const current = install.value

    if (!current || http.processing) {
      return
    }

    try {
      install.value = await http.get(show.url([toValue(environment).id, current.id]))
    } catch {
      // The next poll tries again.
    }
  }

  const { pause, resume } = useIntervalFn(refresh, 1500, { immediate: false })

  watch(install, (current, previous) => {
    if (previous && previous.id !== current?.id) {
      shownInstalls.delete(previous.id)
    }

    if (!current) {
      pause()

      return
    }

    shownInstalls.add(current.id)

    if (isInstallFinished(current)) {
      pause()

      return
    }

    resume()
  })

  const follow = (queued: ApplicationInstallData): void => {
    install.value = queued
  }

  /**
   * Stops showing the install. It goes on, and its notification is a toast again.
   */
  const dismiss = (): void => {
    install.value = null
  }

  return { install, follow, dismiss }
}

/**
 * Tells the user when one of their installs in the background finished, on whichever page they're on, unless an overlay
 * shows it already.
 */
export function useApplicationInstallNotifications(userId: string): void {
  const toast = useToast()

  useEchoNotification<ApplicationInstallFinished>(`users.${userId}`, (notification) => {
    if (notification.type !== 'application-install.finished' || shownInstalls.has(notification.install.id)) {
      return
    }

    const { install, environment, url } = notification

    if (install.status === 'failed') {
      toast.add({
        title: `${install.application} wasn't installed`,
        description: install.error ?? `The install on ${environment} failed.`,
        color: 'error',
        icon: 'i-lucide-circle-x',
      })

      return
    }

    const warnings = hasInstallWarnings(install)

    toast.add({
      title: warnings
        ? `${install.application} is installed, but not all of it is set up`
        : `${install.application} is installed`,
      description: warnings
        ? install.steps
            .filter((step) => step.status === 'warning')
            .map((step) => `${step.label} didn't work: ${step.message ?? ''}`.trim())
            .join(' ')
        : `Pods installed it on ${environment}.`,
      color: warnings ? 'warning' : 'success',
      icon: warnings ? 'i-lucide-triangle-alert' : 'i-lucide-circle-check',
      actions: [{ label: 'Open', icon: 'i-lucide-arrow-right', onClick: () => router.visit(url) }],
    })
  })
}
