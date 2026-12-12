<script setup lang="ts">
import EnvironmentSwitcher from '@/components/Environments/EnvironmentSwitcher.vue'
import AppLogo from '@/components/Ui/AppLogo.vue'
import MobileTabBar from '@/components/Ui/MobileTabBar.vue'
import { useAppearance } from '@/composables/appearance'
import { useApplicationInstallNotifications } from '@/composables/applicationInstalls'
import { useAuth } from '@/composables/auth'
import { useFlash } from '@/composables/flash'
import { useNotificationUpdates } from '@/composables/notifications'
import { useNavigation } from '@/composables/navigation'
import { useHostSearch } from '@/composables/search'
import { useVolumeExportNotifications } from '@/composables/volumeExports'
import type { NavigationMenuItem } from '@nuxt/ui'
import { usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'

const { nonce } = useAppearance()
useFlash()

const { environment, tabBarLinks, journalLink, settingsUrl, sidebarItems, searchGroups } = useNavigation()

const isSidebarOpen = ref(false)

const isSearchOpen = ref(false)
const searchTerm = ref('')

const {
  searchGroups: hostSearchGroups,
  loading: isSearching,
  error: searchError,
} = useHostSearch(environment, isSearchOpen)

/**
 * Host results only show once something is typed, so the palette opens on the page links.
 */
const paletteGroups = computed(() => {
  const [navigation, ...rest] = searchGroups.value

  return searchTerm.value.trim() ? [navigation, ...hostSearchGroups.value, ...rest] : searchGroups.value
})

const { logOut, user } = useAuth()

if (user.value) {
  useVolumeExportNotifications(user.value.id)
  useApplicationInstallNotifications(user.value.id)
  useNotificationUpdates(user.value.id)
}

const page = usePage()

/**
 * Settings covers the account pages, the environments list and the settings of each environment.
 */
const isSettingsPage = computed(() =>
  /^\/(settings(\/|$|\?)|environments\/?($|\?)|environments\/[^/]+\/settings)/.test(page.url),
)

const footerItems = computed<NavigationMenuItem[]>(() => [
  journalLink.value,
  { label: 'Settings', icon: 'i-lucide-settings', to: settingsUrl(), active: isSettingsPage.value },
  { label: 'Log out', icon: 'i-lucide-log-out', class: 'lg:hidden', onSelect: logOut },
])
</script>

<template>
  <UApp :nonce="nonce">
    <UDashboardGroup unit="rem">
      <UDashboardSidebar
        v-model:open="isSidebarOpen"
        collapsible
        resizable
        :ui="{ body: 'gap-5', footer: 'hidden' }"
      >
        <template #header="{ collapsed }">
          <AppLogo
            :compact="collapsed"
            location="/"
          />
        </template>

        <template #default="{ collapsed }">
          <EnvironmentSwitcher
            :current="environment"
            :collapsed="collapsed"
          />

          <UNavigationMenu
            :collapsed="collapsed"
            :items="sidebarItems"
            orientation="vertical"
            tooltip
          />

          <UNavigationMenu
            :collapsed="collapsed"
            :items="footerItems"
            orientation="vertical"
            tooltip
            class="border-t border-default pt-3"
          />
        </template>
      </UDashboardSidebar>

      <UDashboardSearch
        v-model:open="isSearchOpen"
        v-model:search-term="searchTerm"
        :groups="paletteGroups"
        :loading="isSearching"
        placeholder="Search apps, containers, images, secrets…"
      >
        <template #empty>
          <p class="py-6 text-center text-sm text-muted">
            {{ searchError ?? (isSearching ? 'Searching the environment…' : 'Nothing found.') }}
          </p>
        </template>
      </UDashboardSearch>

      <div class="flex min-h-0 min-w-0 flex-1 flex-col">
        <slot />

        <MobileTabBar
          v-if="tabBarLinks.length"
          :links="tabBarLinks"
          class="lg:hidden"
          @more="isSidebarOpen = true"
        />
      </div>
    </UDashboardGroup>
  </UApp>
</template>
