import { isStopped } from '@/utils/status'
import { expect, test } from 'vite-plus/test'

test('counts a sleeping application as stopped, on purpose', () => {
  expect(isStopped('inactive')).toBe(true)
  expect(isStopped('sleeping')).toBe(true)
  expect(isStopped('failed')).toBe(false)
  expect(isStopped('running')).toBe(false)
})
