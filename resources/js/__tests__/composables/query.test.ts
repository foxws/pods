import { useQueryParameter } from '@/composables/query'
import { describe, expect, it, vi } from 'vite-plus/test'
import { reactive } from 'vue'

const page = reactive({ url: '/' })

vi.mock('@inertiajs/vue3', () => ({
  usePage: () => page,
}))

describe('useQueryParameter', () => {
  it('reads a parameter from the query of the page URL', () => {
    page.url = '/environments/01HOST/applications/stry?tab=files&search=horizon%20worker'

    expect(useQueryParameter('tab')).toBe('files')
    expect(useQueryParameter('search')).toBe('horizon worker')
  })

  it('gives null without the parameter, a query or with the parameter only in the fragment', () => {
    page.url = '/environments/01HOST/applications/stry'
    expect(useQueryParameter('tab')).toBeNull()

    page.url = '/environments/01HOST/applications/stry?search=stry#tab=files'
    expect(useQueryParameter('tab')).toBeNull()
  })
})
