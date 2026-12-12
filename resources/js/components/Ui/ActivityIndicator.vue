<script setup lang="ts">
import ApplicationTaskModal from '@/components/Applications/ApplicationTaskModal.vue'
import { useApplicationTask } from '@/composables/applicationTasks'
import type { ActivityData, EnvironmentData } from '@/types'
import { router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'

const page = usePage()

const activity = computed(() => page.props.activity ?? [])

const isOpen = ref(false)

/**
 * The host of the task the overlay follows. It stays mounted while the list empties, so the overlay can show how
 * the task ended.
 */
const taskEnvironment = ref<EnvironmentData | null>(null)

const { task, follow, dismiss } = useApplicationTask(() => taskEnvironment.value as EnvironmentData)

const environmentOf = (item: ActivityData): EnvironmentData | undefined =>
  page.props.environments?.find((environment) => environment.id === item.environment)

const showsHost = computed(() => new Set(activity.value.map((item) => item.environment)).size > 1)

const open = (item: ActivityData): void => {
  isOpen.value = false

  const environment = environmentOf(item)

  if (!item.task || !environment) {
    router.visit(item.url)

    return
  }

  taskEnvironment.value = environment
  follow(item.task)
}

const label = computed(() =>
  activity.value.length === 1 ? 'Pods is working on 1 thing' : `Pods is working on ${activity.value.length} things`,
)
</script>

<template>
  <div class="contents">
    <UPopover
      v-if="activity.length > 0"
      v-model:open="isOpen"
      :content="{ align: 'end' }"
    >
      <UChip
        :text="activity.length"
        color="primary"
        size="3xl"
        inset
      >
        <UButton
          icon="i-lucide-loader-circle"
          color="neutral"
          variant="ghost"
          size="lg"
          square
          :aria-label="label"
          :ui="{ leadingIcon: 'animate-spin' }"
        />
      </UChip>

      <template #content>
        <div class="w-80 max-w-[calc(100vw-2rem)]">
          <p class="border-b border-default px-4 py-3 text-sm font-medium text-highlighted">{{ label }}</p>

          <ul class="max-h-80 divide-y divide-default overflow-y-auto">
            <li
              v-for="item in activity"
              :key="item.id"
            >
              <button
                type="button"
                class="flex w-full items-start gap-3 px-4 py-3 text-left hover:bg-elevated/50 focus-visible:bg-elevated/50 focus-visible:outline-none"
                @click="open(item)"
              >
                <UIcon
                  :name="item.running ? 'i-lucide-loader-circle' : 'i-lucide-clock'"
                  class="mt-0.5 size-4 shrink-0"
                  :class="item.running ? 'animate-spin text-primary' : 'text-dimmed'"
                />
                <span class="min-w-0 flex-1">
                  <span class="block truncate text-sm text-highlighted">{{ item.title }}</span>
                  <span class="block truncate text-xs text-muted">
                    {{ item.status }}<template v-if="showsHost"> · {{ item.environment_name }}</template>
                  </span>
                </span>
              </button>
            </li>
          </ul>
        </div>
      </template>
    </UPopover>

    <ApplicationTaskModal
      v-if="taskEnvironment"
      :environment="taskEnvironment"
      :task="task"
      @dismiss="dismiss"
    />
  </div>
</template>
