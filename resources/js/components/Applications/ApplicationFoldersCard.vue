<script setup lang="ts">
import CardHeader from '@/components/Ui/CardHeader.vue'
import { update as moveFolder } from '@/actions/Modules/Web/Applications/Controllers/ApplicationFolderController'
import HostError from '@/components/Environments/HostError.vue'
import FormModal from '@/components/Ui/FormModal.vue'
import type { EnvironmentData, HostProperty, VolumeFolderData } from '@/types'
import { useLiveVisit } from '@/composables/hostActions'
import { useForm } from '@inertiajs/vue3'
import { computed, ref } from 'vue'

const props = defineProps<{
  environment: EnvironmentData
  application: string
  folders?: HostProperty<VolumeFolderData[]>
}>()

/**
 * Quadlet reads %h/ as the user's home, which reads better as ~/.
 */
const homeFolder = (folder: string): string => folder.replace(/^%h\//, '~/')

const open = ref(false)
const moving = ref<VolumeFolderData | null>(null)

const currentFolder = (folder: VolumeFolderData): string => folder.current ?? folder.folder

/**
 * The folders that follow the one being moved and are inside it, which move along.
 */
const followers = computed(() => {
  const leader = moving.value

  if (!leader) {
    return []
  }

  return (props.folders?.data ?? []).filter(
    (folder) => folder.follows === leader.volume && currentFolder(folder).startsWith(`${currentFolder(leader)}/`),
  )
})
const form = useForm({ volume: '', folder: '' })

const edit = (folder: VolumeFolderData): void => {
  moving.value = folder
  form.volume = folder.volume
  form.folder = homeFolder(folder.current ?? folder.folder)
  form.clearErrors()
  open.value = true
}

const liveVisit = useLiveVisit()

const submit = (close: () => void): void => {
  form.put(moveFolder.url([props.environment.id, props.application]), {
    ...liveVisit(),
    onSuccess: () => close(),
  })
}
</script>

<template>
  <UCard>
    <template #header>
      <CardHeader title="Folders" />
    </template>

    <HostError
      v-if="folders?.error"
      :error="folders.error"
    />
    <ul
      v-else-if="folders?.data?.length"
      class="flex flex-col gap-4 text-sm"
    >
      <li
        v-for="folder in folders.data"
        :key="folder.volume"
        class="flex flex-col gap-1.5"
      >
        <div class="flex items-center justify-between gap-2">
          <span class="font-medium text-highlighted">{{ folder.label }}</span>
          <UButton
            label="Move"
            icon="i-lucide-folder-input"
            color="neutral"
            variant="outline"
            size="xs"
            :disabled="!!folder.overridden_by"
            @click="edit(folder)"
          />
        </div>
        <p
          v-if="folder.description"
          class="text-muted"
        >
          {{ folder.description }}
        </p>
        <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-xs">
          <dt class="text-muted">Folder</dt>
          <dd class="font-mono break-all">{{ homeFolder(folder.current ?? folder.folder) }}</dd>

          <template v-if="folder.current">
            <dt class="text-muted">Default</dt>
            <dd class="font-mono break-all">{{ homeFolder(folder.folder) }}</dd>
          </template>
        </dl>
        <p
          v-if="folder.overridden_by"
          class="text-xs text-warning"
        >
          {{ folder.overridden_by }} sets this folder, so Pods leaves it alone.
        </p>
      </li>
    </ul>
    <USkeleton
      v-else-if="!folders"
      class="h-16"
    />
    <p
      v-else
      class="text-sm text-muted"
    >
      pods.yml names bind volumes, but none of the installed ones is a bind volume with a Device=.
    </p>

    <FormModal
      v-model:open="open"
      :title="`Move ${moving?.label ?? 'folder'}`"
      description="Pods stops the application, points the volume at the new folder and removes the volume, so Podman creates it again there. Then the application starts again if it was running. The folders themselves aren't touched."
      submit-label="Move"
      :processing="form.processing"
      @submit="submit"
    >
      <template #body>
        <UFormField
          label="Folder"
          :description="moving ? `On the host, such as ${homeFolder(moving.folder)}, the default.` : undefined"
          :error="form.errors.folder ?? form.errors.volume"
          required
        >
          <UInput
            v-model="form.folder"
            :model-modifiers="{ trim: true }"
            autocomplete="off"
            class="w-full font-mono"
          />
        </UFormField>
        <p
          v-if="followers.length"
          class="mt-3 text-sm text-muted"
        >
          {{ followers.map((folder) => folder.label).join(', ') }}
          {{ followers.length === 1 ? 'is' : 'are' }} inside it, and
          {{ followers.length === 1 ? 'moves' : 'move' }} along.
        </p>
      </template>
    </FormModal>
  </UCard>
</template>
