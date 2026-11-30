<script setup lang="ts">
import { update } from '@/actions/Modules/Web/Applications/Controllers/ApplicationSuspendController'
import FormModal from '@/components/Ui/FormModal.vue'
import type { EnvironmentData, SuspendSettingsData, SuspendSuggestionData } from '@/types'
import { useLiveVisit } from '@/composables/hostActions'
import { useForm } from '@inertiajs/vue3'
import { computed, watch } from 'vue'

const open = defineModel<boolean>('open')

const props = defineProps<{
  environment: EnvironmentData
  application: string
  suggestion: SuspendSuggestionData | null
  current: SuspendSettingsData | null
}>()

const form = useForm({
  containers: [] as string[],
  after: '15min',
  idle_container: '',
  idle_command: '',
})

const containers = computed(() => props.suggestion?.containers ?? [])

/**
 * Reka UI refuses a select item with an empty value, so None is null here and an empty string in the form.
 */
const idleContainerItems = computed(() => [
  { label: 'None', value: null },
  ...containers.value.map((name) => ({ label: name, value: name })),
])

const idleContainer = computed({
  get: (): string | null => (form.idle_container === '' ? null : form.idle_container),
  set: (container: string | null) => {
    form.idle_container = container ?? ''
  },
})

watch(open, (isOpen) => {
  if (!isOpen) {
    return
  }

  const settings = props.current ?? props.suggestion?.settings ?? null

  form.defaults({
    containers: [...(settings?.containers ?? [])],
    after: settings?.after ?? '15min',
    idle_container: settings?.idle_command?.container ?? '',
    idle_command: settings?.idle_command?.command ?? '',
  })
  form.reset()
  form.clearErrors()
})

const firstError = (prefix: string): string | undefined =>
  Object.entries(form.errors).find(([key]) => key === prefix || key.startsWith(`${prefix}.`))?.[1]

const liveVisit = useLiveVisit()

const onSubmit = (close: () => void): void => {
  form
    .transform((data) => {
      const hasIdleCommand = data.idle_container !== '' && data.idle_command.trim() !== ''

      return {
        ...data,
        idle_container: hasIdleCommand ? data.idle_container : '',
        idle_command: hasIdleCommand ? data.idle_command : '',
      }
    })
    .put(update.url([props.environment.id, props.application]), {
      ...liveVisit(),
      onSuccess: () => close(),
    })
}
</script>

<template>
  <FormModal
    v-model:open="open"
    :title="`Suspend ${application}`"
    description="The containers you pick stop while nobody visits the application, and start again within seconds of a visit through the proxy. The website, its database and cache keep running."
    :submit-label="current ? 'Save' : 'Turn on'"
    :processing="form.processing"
    @submit="onSubmit"
  >
    <template #body>
      <div class="flex flex-col gap-4">
        <UAlert
          v-if="!current && suggestion?.from_manifest"
          color="neutral"
          variant="subtle"
          icon="i-lucide-file-cog"
          title="Filled in from the application's pods.yml"
          description="Change anything before turning it on, such as a longer quiet time while you develop."
        />

        <UFormField
          label="Containers"
          description="Background work, such as a queue worker or Horizon. Leave out the scheduler, which skips its tasks while paused, and a Vite dev server, without which the first page after a pause fails."
          required
          :error="firstError('containers')"
        >
          <USelectMenu
            v-model="form.containers"
            :items="containers"
            multiple
            placeholder="Pick containers"
            class="w-full font-mono"
          />
        </UFormField>

        <UFormField
          label="Quiet for"
          description="Without a visit, such as 15min or 1h 30min, from 1min to 30d."
          required
          :error="form.errors.after"
        >
          <UInput
            v-model="form.after"
            :model-modifiers="{ trim: true }"
            class="w-full font-mono"
          />
        </UFormField>

        <UFormField
          label="Idle command"
          description="Optional. Runs in a container once it's quiet, and only lets the containers pause when it succeeds, such as php artisan podman:idle."
          :error="form.errors.idle_container"
        >
          <USelect
            v-model="idleContainer"
            :items="idleContainerItems"
            class="w-full font-mono"
          />
        </UFormField>

        <UFormField
          v-if="form.idle_container"
          label="Command"
          :error="form.errors.idle_command"
        >
          <UInput
            v-model="form.idle_command"
            placeholder="php artisan podman:idle"
            class="w-full font-mono"
          />
        </UFormField>
      </div>
    </template>
  </FormModal>
</template>
