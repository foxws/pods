import type {
  ApplicationTaskData,
  ApplicationTaskKind,
  Locale,
  Logging,
  QuadletType,
  SelinuxLabel,
  UpstreamReach,
  VolumeMode,
  VolumeOwnership,
} from '@/types/generated'
import type { SelectItem } from '@nuxt/ui'

export type FlashType = 'success' | 'error' | 'warning' | 'info' | 'primary'

export type FlashData = {
  readonly title?: string
  readonly description?: string
  readonly type?: FlashType
  /** An install or a removal Pods queued, flashed once so the page can show its steps. */
  readonly task?: ApplicationTaskData
  /** What a setup step printed, flashed once after it ran. */
  readonly setup?: SetupOutput
}

export type SetupOutput = {
  readonly step: string
  readonly exit_code: number
  readonly output: string
}

export type Features = {
  readonly registration: boolean
  readonly resetPasswords: boolean
  readonly twoFactor: boolean
  readonly passkeys: boolean
}

export type EchoConfig = {
  readonly key: string
  readonly host: string
  readonly port: number
  readonly scheme: string
}

export type OptionItem = SelectItem & {
  label: string
  value: string | number | boolean | null
  disabled?: boolean
}

/**
 * A kind of upstream, as UpstreamReach::options() gives it.
 */
export type UpstreamReachOption = {
  label: string
  value: UpstreamReach
  description: string
  example: string | null
  usable: boolean
}

/**
 * A Quadlet unit type, from QuadletType, with the section its unit and drop-ins fill in.
 */
export type QuadletTypeOption = {
  label: string
  value: QuadletType
  section: string
}

/**
 * A label for a host folder a container mounts, as SelinuxLabel::options() gives it.
 */
export type SelinuxLabelOption = {
  label: string
  value: SelinuxLabel
}

/**
 * A mode for a volume a container mounts, as VolumeMode::options() gives it.
 */
export type VolumeModeOption = {
  label: string
  value: VolumeMode
}

/**
 * Who owns a volume a container mounts, as VolumeOwnership::options() gives it.
 */
export type VolumeOwnershipOption = {
  label: string
  value: VolumeOwnership
}

export type { StateData, UserData as User } from '@/types/generated'

export type {
  ActivityData,
  ApplicationData,
  ApplicationDetailData,
  ApplicationSleepData,
  ApplicationTaskData,
  ApplicationTaskKind,
  ApplicationTaskStatus,
  ApplicationOperation,
  ApplicationRoutesData,
  CatalogApplicationData,
  CatalogData,
  ContainerData,
  ContainerSleepData,
  ContainerSuspendData,
  ContainerDetailData,
  ContainerMountData,
  ContainerOperation,
  ContainerStatsData,
  EnvironmentData,
  GitTagData,
  HostContainerData,
  HostEventData,
  HostSettingsData,
  HostStatsData,
  HostVolumeData,
  ImageData,
  TaskStep,
  TaskStepData,
  TaskStepStatus,
  InstallationData,
  JournalEntryData,
  LpodVersionData,
  ManifestData,
  ManifestRouteData,
  ManifestSecretData,
  ManifestSetupInputData,
  ManifestSetupStepData,
  ManifestSourceData,
  ManifestSuspendData,
  ManifestTimerData,
  ManifestVolumeData,
  NetworkData,
  NotificationData,
  NotificationLevel,
  PinData,
  PinType,
  PodData,
  ProxyRoutesData,
  ProxySettingsData,
  QuadletCheckData,
  QuadletFileData,
  QuadletHostAccessData,
  QuadletPathChangeData,
  QuadletType,
  QuadletSourceData,
  ReachableUpstreamData,
  RouteSuggestionData,
  SearchResultData,
  SecretData,
  SelinuxLabel,
  SleepUnitData,
  SuspendContainerData,
  SuspendData,
  SuspendDecisionData,
  SuspendIdleCommandData,
  SuspendSettingsData,
  SuspendSuggestionData,
  TimerData,
  UnitStatus,
  UpstreamReach,
  VolumeExportData,
  VolumeExportStatus,
  VolumeFolderData,
  VolumeMode,
  VolumeOwnership,
} from '@/types/generated'

/**
 * A value read from an environment's host, or why it could not be read.
 */
export type HostProperty<T> = {
  readonly data: T | null
  readonly error: string | null
}

export type ApplicationSettings = {
  site_name: string
  timezone: string
  default_locale: Locale
  allow_registration: boolean
  host_refresh: number
  logging: Logging
}

export type ProxyMode = 'letsencrypt' | 'local' | 'wildcard' | 'http'

/**
 * Foundation\Settings\ProxySettings: what an environment's Proxy section starts from, and the domain
 * hostnames are suggested under.
 */
export type ProxyDefaults = {
  mode: ProxyMode
  email: string | null
  domain: string | null
  dns_provider: string
  resolvers: string | null
  http_port: number
  https_port: number
  image: string | null
}

/**
 * Foundation\Settings\CatalogSettings: the repositories Install application offers applications from.
 */
export type CatalogSettings = {
  repositories: { repository: string; reference: string }[]
}

/**
 * The fields of a Proxy form, as ProxySettingsFields edits them.
 */
export type ProxySettingsFormValues = {
  mode: ProxyMode
  email: string
  domain: string
  dns_provider: string
  dns_token: string
  resolvers: string
  http_port: number
  https_port: number
  image: string
}

export type Passkey = {
  id: number
  name: string
  authenticator: string | null
  last_used_at: string | null
  created_at: string
}
