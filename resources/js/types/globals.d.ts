import type {
  ActivityData,
  EchoConfig,
  EnvironmentData,
  Features,
  FlashData,
  OptionItem,
  QuadletTypeOption,
  User,
} from '@/types'
import type Pusher from 'pusher-js'

declare global {
  interface Window {
    Pusher: typeof Pusher
  }
}

declare module '@inertiajs/core' {
  export interface InertiaConfig {
    readonly flashDataType: FlashData
  }

  export interface PageProps {
    readonly app: string
    readonly nonce: string
    readonly locale: string
    readonly locales: OptionItem[] | undefined
    readonly languages: OptionItem[] | undefined
    /** The choices of how often an idle environment page reloads, from HostRefresh. */
    readonly hostRefreshes: OptionItem[] | undefined
    /** The choices of what Pods writes to its log, from Logging. */
    readonly loggingLevels: OptionItem[] | undefined
    /** The labels of the unit statuses, from UnitStatus. */
    readonly unitStatuses: OptionItem[] | undefined
    /** The labels of the volume export statuses, from VolumeExportStatus. */
    readonly volumeExportStatuses: OptionItem[] | undefined
    /** The Quadlet unit types Pods installs, with their sections, from QuadletType. */
    readonly quadletTypes: QuadletTypeOption[] | undefined
    /** The image a proxy runs when its settings name none: PODS_PROXY_IMAGE, or Pods' own. */
    readonly proxyImage: string | undefined
    readonly features: Features | undefined
    readonly auth: User | null | undefined
    readonly environments: EnvironmentData[] | undefined
    readonly environment?: EnvironmentData
    readonly echo: EchoConfig | undefined
    /** The number of unread notifications. */
    readonly notifications: number | undefined
    /** Seconds between reloads of an idle environment page; 0 turns them off. */
    readonly refresher: number | undefined
    /** What Pods works on in the background on any host: installs, removals and volume exports. */
    readonly activity: ActivityData[] | undefined
  }
}
