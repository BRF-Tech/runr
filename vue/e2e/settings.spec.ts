import { test, expect } from './fixtures/test'

// Administration → Regions & settings: base domain + registration toggle.

test.describe('Platform settings', () => {
  test('saves the base domain', async ({ page, auth, seed, mockApi, isStack }) => {
    if (isStack) {
      const original = await seed.call('get', '/api/settings')
      seed.onCleanup(() => seed.call('patch', '/api/settings', { base_domain: original.base_domain ?? null }))
    }
    await auth.signIn()
    await page.goto('/settings')
    await expect(page.getByRole('heading', { name: 'Platform Management' })).toBeVisible()

    const domain = page.getByPlaceholder('runr.example.com')
    await domain.fill('apps.e2e.test')
    await expect(page.getByText('https://function.knative-region.apps.e2e.test')).toBeVisible()

    const sent = isStack ? null : mockApi.waitFor('PATCH', '/settings')
    await page.locator('[data-tour="settings-save"]').getByRole('button').click()
    if (sent) expect((await sent).body).toMatchObject({ base_domain: 'apps.e2e.test' })
    await expect(page.getByRole('button', { name: '✓ Saved' })).toBeVisible()

    await page.reload()
    await expect(page.getByPlaceholder('runr.example.com')).toHaveValue('apps.e2e.test')
  })

  test('toggles public registration', async ({ page, auth, mockApi, isStack }) => {
    test.skip(isStack, 'changes who may register; asserted on the mocked API')
    await auth.signIn()
    await page.goto('/settings')
    const card = page.locator('[data-tour="settings-registration"]')
    await expect(card.getByText('Registration Closed')).toBeVisible()
    // a switch (role="switch", aria-checked), disabled without settings.manage
    const toggle = card.getByRole('switch')
    await expect(toggle).toHaveAttribute('aria-checked', 'false')
    await toggle.click()
    await expect(card.getByText('Registration Open')).toBeVisible()
    await expect(toggle).toHaveAttribute('aria-checked', 'true')

    const sent = mockApi.waitFor('PATCH', '/settings')
    await page.locator('[data-tour="settings-save"]').getByRole('button').click()
    expect((await sent).body.registration_enabled).toBe(true)
  })

  test('lists the regions with their state', async ({ page, auth, isStack }) => {
    test.skip(isStack, 'region names differ per stack')
    await auth.signIn()
    await page.goto('/settings')
    await expect(page.getByRole('heading', { name: 'Knative Regions' })).toBeVisible()
    await expect(page.getByText('eu-1').first()).toBeVisible()
    await expect(page.getByText('region-b').first()).toBeVisible()
  })
})

// The platform page on a phone: it was 494 px wide at 390 px (three stats columns,
// a five-column grid, a row of region badges that did not wrap). Every card, control and tour
// target is on the screen; nothing is wider than it.
for (const width of [390, 320]) {
  test.describe(`Platform settings at ${width} px`, () => {
    test.skip(({ e2eMode }) => e2eMode === 'stack', 'asserts the mocked owner\'s page')
    test.use({ viewport: { width, height: 844 } })

    test('fits the screen and keeps every control', async ({ page, auth, mockApi }) => {
      // the widest content the page shows: a DNS server with its records, a time zone of its own
      const [eu] = mockApi.db.regions
      Object.assign(eu, { global_dns_ready: true, external_ip: '203.0.113.10' })
      mockApi.db.globalDnsServers[eu.id] = {
        region_id: eu.id, region_name: eu.name, status: 'ready', status_message: null, address: '203.0.113.53',
        ns_name: 'ns-eu-1.g.runr.test', reachable: true, sync_status: 'in_sync', sync_message: null,
        synced_at: new Date().toISOString(), tls_status: 'ready', tls_message: null, tls_expires_at: null,
        eligible: true, reason: null, geoip: null,
      }
      mockApi.db.globalDns.delegation = {
        status: 'ok', message: null,
        records: [{ name: 'g.runr.test', type: 'NS', value: 'ns-eu-1.g.runr.test' }, { name: 'ns-eu-1.g.runr.test', type: 'A', value: '203.0.113.53' }],
      }
      mockApi.db.settings.timezone = 'America/Argentina/Buenos_Aires'

      await auth.signIn()
      await page.goto('/settings')
      await expect(page.getByRole('heading', { name: 'Platform Management' })).toBeVisible()
      await expect(page.getByTestId('global-dns-record')).toHaveCount(2)
      await expect(page.locator('[data-server="eu-1"]')).toBeVisible()
      await expect(page.getByTestId('timezone-input')).toHaveValue('America/Argentina/Buenos_Aires')

      const layout = await page.evaluate((w) => {
        // inside a scroll container (the DNS tables) an element may be wider than the screen
        const scrolls = (el: Element) => {
          for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
            if (['auto', 'scroll'].includes(getComputedStyle(p).overflowX)) return true
          }
          return false
        }
        const outside = [...document.querySelectorAll('main *')].flatMap((el) => {
          const r = el.getBoundingClientRect()
          if (!r.width || !r.height || (r.left >= -0.5 && r.right <= w + 0.5) || scrolls(el)) return []
          return [`${el.tagName.toLowerCase()}.${(el.getAttribute('class') ?? '').split(' ').slice(0, 4).join('.')} ${Math.round(r.left)}..${Math.round(r.right)}`]
        })
        return { scrollWidth: document.documentElement.scrollWidth, outside: outside.slice(0, 10) }
      }, width)
      expect(layout.outside, 'elements past the side of the screen').toEqual([])
      expect(layout.scrollWidth).toBeLessThanOrEqual(width)

      // every tour step of the page and every control is there, on the screen
      const tours = ['settings-stats', 'settings-endpoint', 'settings-timezone', 'settings-registration', 'settings-demo',
        'settings-save', 'settings-regions', 'settings-global-dns', 'settings-add-region']
      const controls = ['settings-base-domain', 'timezone-input', 'timezone-save', 'settings-registration-toggle',
        'settings-gpu-demo-toggle', 'settings-save', 'global-dns-sync']
      for (const target of [...tours.map(t => page.locator(`[data-tour="${t}"]`)), ...controls.map(id => page.getByTestId(id))]) {
        await target.scrollIntoViewIfNeeded()
        await expect(target).toBeVisible()
        const box = (await target.boundingBox())!
        expect(box.x).toBeGreaterThanOrEqual(0)
        expect(box.x + box.width).toBeLessThanOrEqual(width)
      }
      const reset = page.getByRole('button', { name: 'Back to Europe/Istanbul' })
      await expect(reset).toBeVisible()
      const box = (await reset.boundingBox())!
      expect(box.x + box.width).toBeLessThanOrEqual(width)
    })
  })
}
