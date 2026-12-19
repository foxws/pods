<script setup lang="ts">
import { show as containerShow } from '@/actions/Modules/Web/Containers/Controllers/ContainerController'
import { index as volumesIndex } from '@/actions/Modules/Web/Volumes/Controllers/VolumeController'
import ApplicationFoldersCard from '@/components/Applications/ApplicationFoldersCard.vue'
import HostError from '@/components/Environments/HostError.vue'
import CardHeader from '@/components/Ui/CardHeader.vue'
import StateBadge from '@/components/Ui/StateBadge.vue'
import VolumeExportModal from '@/components/Volumes/VolumeExportModal.vue'
import VolumeExportsCard from '@/components/Volumes/VolumeExportsCard.vue'
import { useVolumeSizes } from '@/composables/volumeSizes'
import type { EnvironmentData, HostProperty, HostVolumeData, VolumeExportData, VolumeFolderData } from '@/types'
import { formatBytes } from '@/utils/format'
import { displayName, isInPodmanStorage, volumeBadge } from '@/utils/volumes'
import { Link, router } from '@inertiajs/vue3'
import type { TableColumn } from '@nuxt/ui'
import { computed, onMounted, ref } from 'vue'

const props = defineProps<{
  environment: EnvironmentData
  application: string
  volumes?: HostProperty<HostVolumeData[]>
  /** Bytes by volume name, which lpod measures by walking every file. */
  sizes?: HostProperty<Record<string, number | null>>
  exports?: VolumeExportData[]
  folders?: HostProperty<VolumeFolderData[]>
  /** Whether the stored pods.yml names bind volumes whose folder can be moved. */
  hasFolders: boolean
}>()

// The tab's props are optional, so they're only read once it opens; the slow sizes in a request of their own.
onMounted(() => {
  router.reload({ only: ['volumes', 'exports'], async: true })
  router.reload({ only: ['sizes'], async: true })
})

const { sizeOf, isSizing } = useVolumeSizes(() => props.sizes)

const exportable = computed(() => (props.volumes?.data ?? []).filter(isInPodmanStorage))

const columns: TableColumn<HostVolumeData>[] = [
  { accessorKey: 'name', header: 'Volume' },
  { accessorKey: 'type', header: 'Type' },
  { accessorKey: 'size', header: 'Size' },
  { accessorKey: 'containers', header: 'Containers' },
  { id: 'actions', meta: { class: { td: 'text-right' } } },
]

const exporting = ref<{ volume: string | null } | null>(null)
const isExporting = computed({
  get: () => exporting.value !== null,
  set: (open) => {
    if (!open) {
      exporting.value = null
    }
  },
})
</script>

<template>
  <div class="flex flex-col gap-4">
    <HostError
      v-if="volumes?.error"
      :error="volumes.error"
    />

    <UCard :ui="{ body: 'p-0 sm:p-0' }">
      <template #header>
        <CardHeader title="Volumes">
          <template #description>
            The volumes its containers use. Export one to download a copy, or set up scheduled backups with the restic
            application from the catalog.
          </template>
          <template #actions>
            <UButton
              label="Export all"
              icon="i-lucide-archive"
              color="neutral"
              variant="outline"
              size="sm"
              :disabled="!exportable.length"
              @click="exporting = { volume: null }"
            />
          </template>
        </CardHeader>
      </template>

      <UTable
        :data="volumes?.data ?? []"
        :columns="columns"
        :loading="!volumes"
        empty="This application uses no volumes."
      >
        <template #name-cell="{ row }">
          <span class="flex flex-col">
            <span class="font-mono text-sm text-highlighted">{{ displayName(row.original) }}</span>
            <span class="font-mono text-xs text-muted">{{ row.original.quadlet ?? row.original.mountpoint }}</span>
          </span>
        </template>

        <template #type-cell="{ row }">
          <StateBadge v-bind="volumeBadge(row.original)" />
        </template>

        <template #size-cell="{ row }">
          <USkeleton
            v-if="isSizing(row.original)"
            class="h-4 w-14"
          />
          <span
            v-else
            class="text-muted"
            :title="
              isInPodmanStorage(row.original) ? undefined : 'Not measured: it can be a whole folder, device or share'
            "
          >
            {{ formatBytes(sizeOf(row.original)) }}
          </span>
        </template>

        <template #containers-cell="{ row }">
          <span class="flex flex-wrap gap-x-2">
            <Link
              v-for="container in row.original.containers"
              :key="container"
              :href="containerShow.url([environment.id, container])"
              class="font-mono text-xs text-highlighted"
              >{{ container }}</Link
            >
          </span>
        </template>

        <template #actions-cell="{ row }">
          <UButton
            v-if="isInPodmanStorage(row.original)"
            label="Export"
            icon="i-lucide-archive"
            color="neutral"
            variant="ghost"
            size="xs"
            @click="exporting = { volume: row.original.name }"
          />
          <span
            v-else
            class="text-xs text-muted"
            >Copy with your own tools</span
          >
        </template>
      </UTable>

      <template #footer>
        <p class="flex items-start gap-2 text-sm text-muted">
          <UIcon
            name="i-lucide-info"
            class="mt-0.5 size-4 shrink-0"
          />
          <span>
            Only volumes in Podman's own storage can be exported. Every volume of the host is on the
            <Link
              :href="volumesIndex.url(environment.id)"
              class="text-primary"
              >Volumes</Link
            >
            page.
          </span>
        </p>
      </template>
    </UCard>

    <ApplicationFoldersCard
      v-if="hasFolders"
      :environment="environment"
      :application="application"
      :folders="folders"
    />

    <USkeleton
      v-if="!exports"
      class="h-32 w-full"
    />
    <VolumeExportsCard
      v-else
      :environment="environment"
      :exports="exports"
      empty="No exports of these volumes yet."
    />

    <VolumeExportModal
      v-model:open="isExporting"
      :environment="environment"
      :volume="exporting?.volume"
      :application="exporting?.volume ? null : application"
      :applications="[application]"
    />
  </div>
</template>
