import {
  destroy as removeDropIn,
  update as writeDropIn,
} from '@/actions/Modules/Web/Applications/Controllers/ApplicationDropInController'
import { useHostAction } from '@/composables/hostActions'
import sleepTemplate from '@/drop-ins/sleep.conf?raw'
import { localDropInName } from '@/utils/quadlet'

/**
 * Turns sleeping with Sablier on or off for one of an application's Quadlets, through the same drop-in
 * routes as the Quadlet files tab, which refuse a container suspend pauses and give the proxy the routes
 * again. Turning it on writes the Sleep with Sablier template as QUADLET.d/sleep.local.conf, without a
 * restart, since Sablier stops the unit itself once it's idle. Turning it off removes the drop-in and
 * restarts the application, so a unit that sleeps now runs again.
 */
export function useSleep(environment: () => string, application: () => string) {
  const { processing, send } = useHostAction()

  const start = (quadlet: string): void => {
    send('put', writeDropIn.url([environment(), application()]), {
      name: localDropInName(quadlet, 'sleep'),
      content: sleepTemplate,
      restart: false,
    })
  }

  const stop = (dropIn: string, onSuccess?: () => void): void => {
    send('delete', removeDropIn.url([environment(), application()]), { name: dropIn, restart: true }, onSuccess)
  }

  return { processing, start, stop }
}
