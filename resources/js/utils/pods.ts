import type { PodData } from '@/types'
import type { BadgeProps } from '@nuxt/ui'

export function isStoppedPod(pod: PodData): boolean {
  return ['exited', 'stopped', 'created', 'dead', 'inactive', 'sleeping', 'failed'].includes(pod.status)
}

const statuses: Record<string, { label: string; color: BadgeProps['color'] }> = {
  running: { label: 'Running', color: 'success' },
  degraded: { label: 'Degraded', color: 'warning' },
  paused: { label: 'Paused', color: 'warning' },
  dead: { label: 'Dead', color: 'error' },
  exited: { label: 'Exited', color: 'neutral' },
  stopped: { label: 'Stopped', color: 'neutral' },
  created: { label: 'Created', color: 'neutral' },
  // The unit of a pod Quadlet that has no pod, as lpod's --units reports it.
  activating: { label: 'Starting', color: 'info' },
  deactivating: { label: 'Stopping', color: 'info' },
  inactive: { label: 'Stopped', color: 'neutral' },
  failed: { label: 'Failed', color: 'error' },
  // Pods' own: a stopped unit Sablier starts again on a visit.
  sleeping: { label: 'Sleeping', color: 'info' },
}

export function podStatus(pod: PodData): { label: string; color: BadgeProps['color'] } {
  return statuses[pod.status] ?? { label: 'Unknown', color: 'warning' }
}

/**
 * "2 of 3" while the pod runs, so a degraded pod shows how many of its containers are up.
 */
export function podContainerCount(pod: PodData): string {
  return pod.status === 'running' || pod.status === 'degraded'
    ? `${pod.running} of ${pod.containers}`
    : String(pod.containers)
}
