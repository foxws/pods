<script setup lang="ts">
import CardHeader from '@/components/Ui/CardHeader.vue'
import HostError from '@/components/Environments/HostError.vue'
import type { HostProperty, PodsSleepData } from '@/types'
import { formatRelative } from '@/utils/format'
import { computed } from 'vue'

const props = defineProps<{
  sleep?: HostProperty<PodsSleepData | null>
}>()

const data = computed(() => props.sleep?.data ?? null)
</script>

<template>
  <USkeleton
    v-if="!sleep"
    class="h-40"
  />

  <HostError
    v-else-if="sleep.error"
    :error="sleep.error"
  />

  <UCard v-else-if="data">
    <template #header>
      <CardHeader title="Sleep">
        <template #description>
          Pods can sleep while nobody has it open, like Cockpit, and start on the next connection to its port. Its
          scheduler and queue worker keep running.
        </template>
      </CardHeader>
    </template>

    <div class="flex flex-col gap-4">
      <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
        <dt class="text-muted">Status</dt>
        <dd>
          <UBadge
            :label="data.sleeps ? 'Sleeps' : 'Runs all the time'"
            :color="data.sleeps ? 'success' : 'neutral'"
            variant="subtle"
          />
        </dd>

        <template v-if="data.sleeps">
          <dt class="text-muted">After</dt>
          <dd>
            <span class="font-mono">{{ data.after ?? 'unknown' }}</span> without a connection to
            <span class="font-mono">127.0.0.1:{{ data.port ?? '?' }}</span>
          </dd>

          <dt class="text-muted">Since</dt>
          <dd>{{ data.since ? formatRelative(data.since) : 'unknown' }}</dd>
        </template>
      </dl>

      <UAlert
        v-if="data.sleeps && data.routed"
        color="warning"
        variant="subtle"
        icon="i-lucide-triangle-alert"
        title="The proxy can't wake Pods yet"
        description="Pods has a route through the proxy, which answers 502 while Pods sleeps. The next pods-update runs Pods all the time again, unless you remove the route."
      />

      <p class="text-sm text-muted">
        <template v-if="data.sleeps">
          To run it all the time again, run <code class="font-mono">pods-update --no-sleep</code> on the host.
        </template>
        <template v-else>
          To let it sleep, run <code class="font-mono">pods-update --sleep</code> on the host, or
          <code class="font-mono">--sleep=30min</code> for another time. Not while it has a route through the proxy.
        </template>
      </p>
    </div>
  </UCard>
</template>
