import { usePage } from '@inertiajs/vue3'

/**
 * A query parameter of the page's URL (?tab=files), or null. Inertia's page.url is the path and
 * query only, so this reads the query part itself instead of resolving it against an origin.
 */
export function useQueryParameter(name: string): string | null {
  const query = usePage().url.split('#')[0].split('?')[1] ?? ''

  return new URLSearchParams(query).get(name)
}
