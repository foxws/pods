<script setup lang="ts">
import CardHeader from '@/components/Ui/CardHeader.vue'
import { index as applicationsIndex } from '@/actions/Modules/Web/Applications/Controllers/ApplicationController'
import { show as containerShow } from '@/actions/Modules/Web/Containers/Controllers/ContainerController'
import { destroy as disableSuspend } from '@/actions/Modules/Web/Applications/Controllers/ApplicationSuspendController'
import ApplicationFilesTab from '@/components/Applications/ApplicationFilesTab.vue'
import ApplicationRoutesCard from '@/components/Applications/ApplicationRoutesCard.vue'
import ApplicationSetupCard from '@/components/Applications/ApplicationSetupCard.vue'
import ApplicationSourceCard from '@/components/Applications/ApplicationSourceCard.vue'
import ApplicationSleepCard from '@/components/Applications/ApplicationSleepCard.vue'
import ApplicationTimersCard from '@/components/Applications/ApplicationTimersCard.vue'
import ApplicationVolumesTab from '@/components/Applications/ApplicationVolumesTab.vue'
import ApplicationForceStopModal from '@/components/Applications/ApplicationForceStopModal.vue'
import ApplicationRemoveModal from '@/components/Applications/ApplicationRemoveModal.vue'
import ApplicationTaskModal from '@/components/Applications/ApplicationTaskModal.vue'
import ApplicationSuspendModal from '@/components/Applications/ApplicationSuspendModal.vue'
import { index as secretsIndex } from '@/actions/Modules/Web/Secrets/Controllers/SecretController'
import JournalLog from '@/components/Applications/JournalLog.vue'
import UnitStatusBadge from '@/components/Applications/UnitStatusBadge.vue'
import HostError from '@/components/Environments/HostError.vue'
import SecretCreateModal from '@/components/Secrets/SecretCreateModal.vue'
import ConfirmModal from '@/components/Ui/ConfirmModal.vue'
import StateBadge from '@/components/Ui/StateBadge.vue'
import AppNavbar from '@/components/Ui/AppNavbar.vue'
import { useApplicationOperations, useHostPolling } from '@/composables/applications'
import { useApplicationTask } from '@/composables/applicationTasks'
import { usePins } from '@/composables/pins'
import type {
  ApplicationDetailData,
  ApplicationSleepData,
  ApplicationRoutesData,
  ContainerData,
  EnvironmentData,
  GitTagData,
  HostProperty,
  HostVolumeData,
  InstallationData,
  JournalEntryData,
  PinData,
  UpstreamReachOption,
  QuadletFileData,
  SecretData,
  SuspendData,
  SuspendSuggestionData,
  TimerData,
  VolumeExportData,
  VolumeFolderData,
} from '@/types'
import { containerState, shortImage } from '@/utils/containers'
import { formatBytes, formatPercent, formatPort, formatRelative } from '@/utils/format'
import { isTransitioning } from '@/utils/status'
import { useLiveVisit } from '@/composables/hostActions'
import { useQueryParameter } from '@/composables/query'
import { Head, Link, router } from '@inertiajs/vue3'
import type { BreadcrumbItem, TableColumn, TabsItem } from '@nuxt/ui'
import { computed, ref } from 'vue'

const props = defineProps<{
  environment: EnvironmentData
  name: string
  pinned: PinData | null
  upstreamReaches: UpstreamReachOption[]
  application?: HostProperty<ApplicationDetailData>
  suspend?: HostProperty<SuspendData>
  sleep?: HostProperty<ApplicationSleepData>
  suspendSuggestion?: HostProperty<SuspendSuggestionData>
  files?: HostProperty<QuadletFileData[]>
  installation?: HostProperty<InstallationData | null>
  updates?: HostProperty<GitTagData[]>
  routes?: HostProperty<ApplicationRoutesData>
  timers?: HostProperty<TimerData[]>
  folders?: HostProperty<VolumeFolderData[]>
  logs?: HostProperty<JournalEntryData[]>
  secrets?: HostProperty<SecretData[]>
  volumes?: HostProperty<HostVolumeData[]>
  sizes?: HostProperty<Record<string, number | null>>
  exports?: VolumeExportData[]
}>()

const detail = computed(() => props.application?.data ?? null)
const summary = computed(() => detail.value?.application ?? null)
const manifest = computed(() => props.installation?.data?.manifest ?? null)

const tabs: TabsItem[] = [
  { label: 'Overview', value: 'overview', icon: 'i-lucide-layout-dashboard' },
  { label: 'Containers', value: 'containers', icon: 'i-lucide-box' },
  { label: 'Volumes', value: 'volumes', icon: 'i-lucide-hard-drive' },
  { label: 'Quadlet files', value: 'files', icon: 'i-lucide-file-code' },
  { label: 'Logs', value: 'logs', icon: 'i-lucide-scroll-text' },
  { label: 'Secrets', value: 'secrets', icon: 'i-lucide-key-round' },
]

/**
 * The tab a link asked for (?tab=files from a container's Quadlet), or the overview.
 */
const requestedTab = useQueryParameter('tab')

const tab = ref(tabs.find((item) => item.value === requestedTab)?.value ?? 'overview')

const containerColumns: TableColumn<ContainerData>[] = [
  { accessorKey: 'name', header: 'Container' },
  { accessorKey: 'state', header: 'Status' },
  { accessorKey: 'image', header: 'Image' },
  { accessorKey: 'cpu', header: 'CPU', meta: { class: { th: 'text-right', td: 'text-right' } } },
  { accessorKey: 'memory', header: 'Memory', meta: { class: { th: 'text-right', td: 'text-right' } } },
]

type ApplicationSecret = { name: string; driver: string | null; updated_at: string | null; missing: boolean }

/**
 * The secrets the application references, with what the host knows about each one.
 */
const applicationSecrets = computed<ApplicationSecret[]>(() =>
  (detail.value?.secrets ?? []).map((secretName) => {
    const hostSecret = props.secrets?.data?.find((secret) => secret.name === secretName)

    return {
      name: secretName,
      driver: hostSecret?.driver ?? null,
      updated_at: hostSecret?.updated_at ?? null,
      missing: props.secrets?.data ? !hostSecret || hostSecret.missing : false,
    }
  }),
)

const secretColumns: TableColumn<ApplicationSecret>[] = [
  { accessorKey: 'name', header: 'Name' },
  { accessorKey: 'driver', header: 'Driver' },
  { accessorKey: 'updated_at', header: 'Updated' },
  { id: 'actions', meta: { class: { td: 'text-right' } } },
]

const missingSecretCount = computed(() => applicationSecrets.value.filter((secret) => secret.missing).length)

const creatingSecret = ref<string | null>(null)

const isCreatingSecret = computed({
  get: () => creatingSecret.value !== null,
  set: (isOpen: boolean) => {
    if (!isOpen) {
      creatingSecret.value = null
    }
  },
})

const breadcrumb = computed<BreadcrumbItem[]>(() => [
  { label: 'Applications', to: applicationsIndex.url(props.environment.id) },
  { label: props.name },
])

const subtitle = computed(() =>
  [
    summary.value?.description ?? manifest.value?.description,
    summary.value?.status === 'running' && summary.value.since
      ? `up ${formatRelative(summary.value.since).replace(/ ago$/, '')}`
      : null,
    summary.value?.url?.replace(/^https?:\/\//, ''),
  ]
    .filter(Boolean)
    .join(' · '),
)

const suspension = computed(() => props.suspend?.data ?? null)

/**
 * The units that sleep with Sablier. While a Sablier runs, the stopped application is asleep, not stopped.
 */
const sleepUnits = computed(() => props.sleep?.data?.units ?? [])
const isSleeping = computed(
  () => sleepUnits.value.length > 0 && !!props.sleep?.data?.sablier && summary.value?.status === 'inactive',
)

// Suspend only changes outside Pods while it's on, when its timer pauses and resumes containers.
useHostPolling(
  () => (suspension.value?.enabled ? ['application', 'suspend'] : ['application']),
  () => !!summary.value && isTransitioning(summary.value.status),
  ['logs'],
)

/**
 * Turning it on needs the file the proxy writes visits to, which Pods can only name once it knows the host user's home.
 */
const canSuspend = computed(() => !!props.suspendSuggestion?.data?.visits)

const isConfiguringSuspend = ref(false)

const isDisablingSuspend = ref(false)

const isTurningOffSuspend = ref(false)

const onToggleSuspend = (enabled: boolean): void => {
  if (enabled) {
    isConfiguringSuspend.value = true
  } else {
    isDisablingSuspend.value = true
  }
}

const liveVisit = useLiveVisit()

const onDisableSuspend = (close: () => void): void => {
  router.delete(disableSuspend.url([props.environment.id, props.name]), {
    ...liveVisit(),
    onStart: () => (isTurningOffSuspend.value = true),
    onFinish: () => (isTurningOffSuspend.value = false),
    onSuccess: () => close(),
  })
}

const isRunning = computed(() => summary.value?.status === 'running')

/**
 * An application in a restart loop shows as activating, so it can be stopped too.
 */
const canStop = computed(() => ['running', 'activating', 'reloading'].includes(summary.value?.status ?? ''))

const canForceStop = computed(() => !!summary.value && !['inactive', 'unknown'].includes(summary.value.status))

const isForceStopping = ref(false)

const { run } = useApplicationOperations(() => props.environment)

const { pin, unpin } = usePins(() => props.environment)

/** The pin lives in the `pinned` prop, which pinning and unpinning update right away. */
const isPinned = computed({
  get: () => props.pinned !== null,
  set: (shouldPin) => {
    if (shouldPin && !props.pinned) {
      pin('application', props.name)
    }

    if (!shouldPin && props.pinned) {
      unpin(props.pinned)
    }
  },
})

const isRemoving = ref(false)
const { task: removal, follow: followRemoval, dismiss: dismissRemoval } = useApplicationTask(() => props.environment)

/**
 * The page of an application that's gone has nothing left to show, so closing the overlay leaves it.
 */
const onRemovalDismissed = (): void => {
  const removed = removal.value?.status === 'completed' ? removal.value : null

  dismissRemoval()

  if (removed) {
    router.visit(removed.url)
  }
}
</script>

<template>
  <Head :title="name" />

  <UDashboardPanel id="application">
    <template #header>
      <AppNavbar
        :breadcrumb="breadcrumb"
        :back="{ label: 'Applications', to: applicationsIndex.url(environment.id) }"
      />
    </template>

    <template #body>
      <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="flex min-w-0 flex-col gap-1">
          <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <UIcon
              v-if="manifest?.icon"
              :name="manifest.icon"
              class="size-7 shrink-0 text-primary"
            />
            <h1 class="min-w-0 text-2xl font-semibold wrap-anywhere text-highlighted">{{ manifest?.label ?? name }}</h1>
            <span
              v-if="manifest?.label && manifest.label !== name"
              class="min-w-0 font-mono text-sm wrap-anywhere text-muted"
              >{{ name }}</span
            >
            <UnitStatusBadge
              v-if="summary"
              :status="isSleeping ? 'sleeping' : summary.status"
            />
          </div>

          <p
            v-if="subtitle"
            class="wrap-anywhere text-muted"
          >
            {{ subtitle }}
          </p>
          <USkeleton
            v-else-if="!application"
            class="h-5 w-72"
          />
        </div>

        <div class="grid w-full grid-cols-2 gap-2 sm:flex sm:w-auto sm:flex-wrap">
          <UToggle
            v-model="isPinned"
            :label="isPinned ? 'Pinned' : 'Pin'"
            :icon="isPinned ? 'i-lucide-pin' : 'i-lucide-pin-off'"
            class="col-span-2 justify-center sm:col-span-1"
            variant="outline"
            active-color="primary"
            title="Pinned applications show first on the overview, with Start, Stop and Restart."
          />
          <UButton
            v-if="canStop"
            label="Stop"
            class="justify-center"
            icon="i-lucide-square"
            color="neutral"
            variant="outline"
            @click="run(name, 'down')"
          />
          <UButton
            v-else
            label="Start"
            class="justify-center"
            icon="i-lucide-play"
            color="neutral"
            variant="outline"
            :disabled="!summary"
            @click="run(name, 'up')"
          />
          <UButton
            v-if="canForceStop"
            label="Force stop"
            class="justify-center"
            icon="i-lucide-octagon-x"
            color="error"
            variant="outline"
            @click="isForceStopping = true"
          />
          <UButton
            label="Restart"
            class="justify-center"
            icon="i-lucide-rotate-cw"
            color="neutral"
            variant="outline"
            :disabled="!isRunning"
            @click="run(name, 'restart')"
          />
          <UButton
            label="Pull and redeploy"
            icon="i-lucide-download"
            class="col-span-2 justify-center sm:col-span-1"
            :disabled="!summary || isTransitioning(summary.status)"
            @click="run(name, 'redeploy')"
          />
          <UButton
            label="Remove"
            icon="i-lucide-trash-2"
            color="error"
            variant="ghost"
            class="col-span-2 justify-center sm:col-span-1"
            @click="isRemoving = true"
          />
        </div>
      </div>

      <HostError
        v-if="application?.error"
        :error="application.error"
      />

      <UTabs
        v-model="tab"
        :items="tabs"
        :content="false"
        variant="link"
        color="neutral"
        :ui="{ list: 'overflow-x-auto', trigger: 'shrink-0' }"
      />

      <div
        v-if="tab === 'overview'"
        class="grid grid-cols-1 gap-4 lg:grid-cols-3"
      >
        <div class="flex min-w-0 flex-col gap-4 lg:col-span-2">
          <UCard :ui="{ body: 'p-0 sm:p-0' }">
            <template #header>
              <CardHeader title="Containers">
                <template #actions>
                  <span
                    v-if="summary?.kind === 'pod'"
                    class="text-sm text-muted"
                    >in pod {{ name }}</span
                  >
                </template>
              </CardHeader>
            </template>

            <ul
              v-if="detail"
              class="divide-y divide-default"
            >
              <li
                v-for="container in detail.items"
                :key="container.name"
                class="flex items-center gap-3 px-4 py-3"
              >
                <span
                  class="size-2 shrink-0 rounded-full"
                  :class="container.state === 'running' ? 'bg-success' : 'bg-muted'"
                  aria-hidden="true"
                />
                <div class="flex min-w-0 flex-1 flex-col">
                  <Link
                    :href="containerShow.url([environment.id, container.name])"
                    class="truncate font-medium text-highlighted hover:text-primary"
                    >{{ container.name }}</Link
                  >
                  <span class="truncate font-mono text-xs text-muted">{{ container.image }}</span>
                </div>
                <span class="w-14 text-right text-sm text-muted">{{ formatPercent(container.cpu) }}</span>
                <span class="w-20 text-right text-sm text-muted">{{ formatBytes(container.memory) }}</span>
              </li>
            </ul>
            <div
              v-else-if="!application"
              class="flex flex-col gap-3 p-4"
            >
              <USkeleton
                v-for="index in 3"
                :key="index"
                class="h-10"
              />
            </div>
          </UCard>

          <UCard :ui="{ body: 'p-0 sm:p-0' }">
            <template #header>
              <CardHeader title="Journal">
                <template #actions>
                  <UButton
                    label="All logs"
                    color="neutral"
                    variant="link"
                    size="sm"
                    @click="tab = 'logs'"
                  />
                </template>
              </CardHeader>
            </template>

            <HostError
              v-if="logs?.error"
              :error="logs.error"
              class="m-4"
            />
            <JournalLog
              v-else-if="logs?.data"
              :entries="logs.data.slice(-8)"
            />
            <USkeleton
              v-else
              class="m-4 h-32"
            />
          </UCard>
        </div>

        <div class="flex min-w-0 flex-col gap-4">
          <ApplicationSetupCard
            v-if="
              installation?.data &&
              (manifest?.after_install.length || (installation.data.updated_from && manifest?.after_update.length))
            "
            :environment="environment"
            :application="name"
            :installation="installation.data"
          />

          <ApplicationSourceCard
            :environment="environment"
            :application="name"
            :installation="installation"
            :updates="updates"
          />

          <ApplicationRoutesCard
            :environment="environment"
            :application="name"
            :routes="routes"
            :reaches="upstreamReaches"
          />

          <ApplicationTimersCard
            v-if="manifest?.timers.length"
            :environment="environment"
            :application="name"
            :timers="timers"
            :manifest-timers="manifest.timers"
          />

          <UCard>
            <template #header>
              <CardHeader title="Details" />
            </template>

            <dl
              v-if="detail && summary"
              class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-3 text-sm"
            >
              <dt class="text-muted">Systemd unit</dt>
              <dd class="font-mono text-xs break-all">{{ summary.unit }}</dd>

              <template v-if="detail.path">
                <dt class="text-muted">Installed from</dt>
                <dd class="font-mono text-xs break-all">{{ detail.path }}</dd>
              </template>

              <dt class="text-muted">Auto-update</dt>
              <dd>{{ summary.auto_update ?? 'Off' }}</dd>

              <dt class="text-muted">Ports</dt>
              <dd>{{ summary.ports.map(formatPort).join(', ') || 'host network' }}</dd>

              <template v-if="detail.volumes.length">
                <dt class="text-muted">Volumes</dt>
                <dd class="flex flex-col">
                  <span
                    v-for="volume in detail.volumes"
                    :key="volume.name"
                    >{{ volume.name }} · {{ formatBytes(volume.size) }}</span
                  >
                </dd>
              </template>
            </dl>
            <USkeleton
              v-else-if="!application"
              class="h-32"
            />
          </UCard>

          <ApplicationSleepCard
            v-if="sleepUnits.length"
            :environment="environment"
            :application="name"
            :sleep="sleep"
          />
          <UCard>
            <template #header>
              <CardHeader
                title="Suspend"
                description="Pauses background work while nobody visits."
              >
                <template #actions>
                  <USwitch
                    v-if="suspension"
                    :model-value="suspension.enabled"
                    aria-label="Suspend background work while nobody visits"
                    :disabled="!canSuspend && !suspension.enabled"
                    @update:model-value="onToggleSuspend"
                  />
                </template>
              </CardHeader>
            </template>

            <HostError
              v-if="suspend?.error"
              :error="suspend.error"
            />
            <div
              v-else-if="suspension?.enabled && suspension.settings"
              class="flex flex-col gap-3 text-sm"
            >
              <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                <dt class="text-muted">Now</dt>
                <dd>
                  <template v-if="suspension.paused.length">
                    <span class="font-mono text-xs break-all">{{ suspension.paused.join(', ') }}</span>
                    paused
                    <span v-if="suspension.paused_at">{{ formatRelative(suspension.paused_at) }}</span>
                  </template>
                  <template v-else>Running</template>
                </dd>

                <dt class="text-muted">Containers</dt>
                <dd class="font-mono text-xs break-all">{{ suspension.settings.containers.join(', ') }}</dd>

                <dt class="text-muted">Quiet for</dt>
                <dd class="font-mono text-xs">{{ suspension.settings.after }}</dd>

                <template v-if="suspension.settings.idle_command">
                  <dt class="text-muted">Idle command</dt>
                  <dd class="font-mono text-xs break-all">
                    {{ suspension.settings.idle_command.command }} in {{ suspension.settings.idle_command.container }}
                  </dd>
                </template>

                <template v-if="suspension.last">
                  <dt class="text-muted">Last check</dt>
                  <dd>
                    {{ suspension.last.reason }}
                    <span
                      v-if="suspension.last.at"
                      class="text-muted"
                      >· {{ formatRelative(suspension.last.at) }}</span
                    >
                  </dd>
                </template>
              </dl>

              <UButton
                label="Edit"
                icon="i-lucide-pencil"
                color="neutral"
                variant="outline"
                size="sm"
                class="self-start"
                :disabled="!canSuspend"
                @click="isConfiguringSuspend = true"
              />
            </div>
            <p
              v-else-if="suspension && suspendSuggestion?.data && !canSuspend"
              class="text-sm text-muted"
            >
              Pods doesn't know this host user's home directory yet, where the proxy writes the visits that wake paused
              containers. Update lpod in the host's settings, then Check again.
            </p>
            <p
              v-else-if="suspension"
              class="text-sm text-muted"
            >
              Everything runs all the time. Turn this on to stop its background containers, such as a queue worker,
              while nobody visits it.
            </p>
            <USkeleton
              v-else
              class="h-12"
            />
          </UCard>

          <UCard>
            <template #header>
              <CardHeader title="Secrets">
                <template #actions>
                  <UButton
                    label="Manage"
                    color="neutral"
                    variant="link"
                    size="sm"
                    :to="secretsIndex.url(environment.id)"
                  />
                </template>
              </CardHeader>
            </template>

            <ul
              v-if="detail?.secrets.length"
              class="flex flex-col gap-2"
            >
              <li
                v-for="secret in detail.secrets"
                :key="secret"
                class="flex items-center gap-2 font-mono text-sm"
              >
                <UIcon
                  name="i-lucide-key-round"
                  class="size-4 text-muted"
                />
                {{ secret }}
              </li>
            </ul>
            <p
              v-else-if="detail"
              class="text-sm text-muted"
            >
              This application uses no secrets.
            </p>
          </UCard>
        </div>
      </div>

      <UCard
        v-else-if="tab === 'containers'"
        :ui="{ body: 'p-0 sm:p-0' }"
      >
        <UTable
          :data="detail?.items ?? []"
          :columns="containerColumns"
          :loading="!application"
          empty="This application has no containers."
        >
          <template #name-cell="{ row }">
            <Link
              :href="containerShow.url([environment.id, row.original.name])"
              class="font-medium text-highlighted hover:text-primary"
              >{{ row.original.name }}</Link
            >
          </template>
          <template #state-cell="{ row }">
            <StateBadge v-bind="containerState({ state: row.original.state, exit_code: null })" />
          </template>
          <template #image-cell="{ row }">
            <span
              class="font-mono text-xs text-muted"
              :title="row.original.image ?? undefined"
              >{{ shortImage(row.original.image) }}</span
            >
          </template>
          <template #cpu-cell="{ row }">
            {{ formatPercent(row.original.cpu) }}
          </template>
          <template #memory-cell="{ row }">
            {{ formatBytes(row.original.memory) }}
          </template>
        </UTable>
      </UCard>

      <ApplicationVolumesTab
        v-else-if="tab === 'volumes'"
        :environment="environment"
        :application="name"
        :volumes="volumes"
        :sizes="sizes"
        :exports="exports"
        :folders="folders"
        :has-folders="!!manifest?.volumes.length"
      />

      <div
        v-else-if="tab === 'secrets'"
        class="flex flex-col gap-4"
      >
        <HostError
          v-if="secrets?.error"
          :error="secrets.error"
        />

        <UAlert
          v-if="missingSecretCount"
          color="error"
          variant="subtle"
          icon="i-lucide-key-round"
          :title="missingSecretCount === 1 ? '1 secret is missing' : `${missingSecretCount} secrets are missing`"
          description="The application references them with Secret=, but they don't exist on the host, so its units can't start."
        />

        <UCard :ui="{ body: 'p-0 sm:p-0' }">
          <template #header>
            <CardHeader title="Secrets">
              <template #actions>
                <UButton
                  label="Manage"
                  color="neutral"
                  variant="link"
                  size="sm"
                  :to="secretsIndex.url(environment.id)"
                />
              </template>
            </CardHeader>
          </template>

          <UTable
            :data="applicationSecrets"
            :columns="secretColumns"
            :loading="!application || !secrets"
            empty="This application uses no secrets."
          >
            <template #name-cell="{ row }">
              <span class="font-mono text-sm text-highlighted">{{ row.original.name }}</span>
            </template>
            <template #driver-cell="{ row }">
              <StateBadge
                v-if="row.original.missing"
                label="Missing"
                color="error"
              />
              <span
                v-else
                class="text-muted"
                >{{ row.original.driver ?? '–' }}</span
              >
            </template>
            <template #updated_at-cell="{ row }">
              <span class="text-muted">{{
                row.original.updated_at ? formatRelative(row.original.updated_at) : '–'
              }}</span>
            </template>
            <template #actions-cell="{ row }">
              <UButton
                v-if="row.original.missing"
                label="Create secret"
                size="sm"
                @click="creatingSecret = row.original.name"
              />
            </template>
          </UTable>
        </UCard>

        <p class="text-sm text-muted">Secret values stay on the host. Pods only shows where they are used.</p>
      </div>

      <ApplicationFilesTab
        v-else-if="tab === 'files'"
        :environment="environment"
        :application="name"
        :files="files"
      />

      <UCard
        v-else
        :ui="{ body: 'p-0 sm:p-0' }"
      >
        <HostError
          v-if="logs?.error"
          :error="logs.error"
          class="m-4"
        />
        <JournalLog
          v-else-if="logs?.data"
          :entries="logs.data"
        />
        <USkeleton
          v-else
          class="m-4 h-64"
        />
      </UCard>

      <p class="text-sm text-muted">
        <Link :href="applicationsIndex.url(environment.id)">Back to applications</Link>
      </p>

      <SecretCreateModal
        v-if="summary"
        v-model:open="isCreatingSecret"
        :environment="environment"
        :applications="[summary]"
        :prefill="{ name: creatingSecret, application: name }"
      />

      <ApplicationSuspendModal
        v-model:open="isConfiguringSuspend"
        :environment="environment"
        :application="name"
        :suggestion="suspendSuggestion?.data ?? null"
        :current="suspension?.settings ?? null"
      />

      <ConfirmModal
        v-model:open="isDisablingSuspend"
        :title="`Keep ${name}'s background work running?`"
        description="Starts what's paused now, and removes suspend's timer and units."
        confirm-label="Stop pausing"
        :processing="isTurningOffSuspend"
        @confirm="onDisableSuspend"
      />

      <ApplicationForceStopModal
        v-model:open="isForceStopping"
        :environment="environment"
        :application="name"
      />

      <ApplicationRemoveModal
        v-model:open="isRemoving"
        :environment="environment"
        :application="name"
        @queued="followRemoval"
      />

      <ApplicationTaskModal
        :environment="environment"
        :task="removal"
        @dismiss="onRemovalDismissed"
      />
    </template>
  </UDashboardPanel>
</template>
