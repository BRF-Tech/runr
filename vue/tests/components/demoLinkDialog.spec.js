import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import DemoLinkDialog from '@/components/DemoLinkDialog.vue'
import { settingsApi } from '@/api/settings'
import { useAuthStore } from '@/stores/auth'
import { useSettingsStore } from '@/stores/settings'
import { withPlugins } from '../helpers'

// On demo.runr.sh a project's URL (https://<slug>.demo-region.runr.sh) opened a
// browser certificate error, since nothing serves the demo region. Every such link, whichever
// component renders it, shows the demo screen instead; every other link opens as before.

const REGIONS = [
  { id: 'r1', name: 'demo-region', is_demo: true, demo_domain: 'demo-region.runr.sh' },
  { id: 'r2', name: 'eu-1', is_demo: false, demo_domain: null },
]

let wrapper
let page

function mountDialog(locale = 'en', { loaded = true } = {}) {
  const plugins = withPlugins(locale)
  const settings = useSettingsStore()
  if (loaded) {
    settings.data.regions = REGIONS
    settings.loaded = true
  }
  wrapper = mount(DemoLinkDialog, { attachTo: document.body, global: plugins.global })
  return wrapper
}

/** A link as the project card renders one (target=_blank, its own @click.stop). */
function link(href) {
  const a = document.createElement('a')
  a.href = href
  a.target = '_blank'
  a.rel = 'noopener'
  a.innerHTML = `<span class="truncate">${href}</span>`
  a.addEventListener('click', (e) => e.stopPropagation())
  page.appendChild(a)
  return a
}

function click(el, init = {}) {
  const event = new MouseEvent(init.type ?? 'click', { bubbles: true, cancelable: true, button: 0, ...init })
  el.dispatchEvent(event)
  return event
}

const dialog = () => document.querySelector('[data-test="demo-link-dialog"]')

describe('DemoLinkDialog', () => {
  beforeEach(() => {
    page = document.createElement('div')
    document.body.appendChild(page)
  })
  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    page.remove()
    localStorage.clear()
  })

  it('shows the demo screen for a project URL in the demo region instead of opening it', async () => {
    mountDialog()
    const a = link('https://demo-xaas-http.demo-region.runr.sh')

    // a click on the text inside the link, as a visitor clicks it
    const event = click(a.querySelector('span'))
    await nextTick()

    expect(event.defaultPrevented).toBe(true)
    expect(dialog()).not.toBeNull()
    expect(dialog().textContent).toContain('Demo address')
    expect(dialog().textContent).toContain('This address belongs to demo-region, the region of the demo.')
    expect(document.querySelector('[data-test="demo-link-url"]').textContent).toBe('https://demo-xaas-http.demo-region.runr.sh/')
    expect(document.querySelector('[data-test="demo-link-runr"]').getAttribute('href')).toBe('https://runr.sh')

    document.querySelector('[data-test="demo-link-close"]').click()
    await nextTick()
    expect(dialog()).toBeNull()
  })

  it('also stops a middle click and a Ctrl-click, and Escape closes the screen', async () => {
    mountDialog()
    const a = link('https://canary-demo-faas-http.demo-region.runr.sh')

    expect(click(a, { type: 'auxclick', button: 1 }).defaultPrevented).toBe(true)
    await nextTick()
    expect(dialog()).not.toBeNull()
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await nextTick()
    expect(dialog()).toBeNull()

    expect(click(a, { ctrlKey: true }).defaultPrevented).toBe(true)
    await nextTick()
    expect(dialog()).not.toBeNull()
  })

  it('opens every other link as before', async () => {
    mountDialog()
    for (const href of ['https://runr.sh/docs/', 'https://evil-demo-region.runr.sh', 'https://eu-1.example.com']) {
      expect(click(link(href)).defaultPrevented, href).toBe(false)
    }
    // a right click is the browser's menu, not a navigation
    expect(click(link('https://x.demo-region.runr.sh'), { type: 'auxclick', button: 2 }).defaultPrevented).toBe(false)
    await nextTick()
    expect(dialog()).toBeNull()
  })

  it('speaks Turkish', async () => {
    mountDialog('tr')
    click(link('https://demo-faas-http.demo-region.runr.sh'))
    await nextTick()
    expect(dialog().textContent).toContain('Demo adresi')
    expect(dialog().textContent).toContain('Bu adres demonun bölgesi demo-region içinde.')
    expect(dialog().textContent).toContain('Kendi RunR kurulumunuzda aynı bağlantı projeyi kendi kümenizde açar.')
  })

  it('loads the regions once signed in, so the first click already knows the demo domain', async () => {
    const get = vi.spyOn(settingsApi, 'get').mockResolvedValue({ data: { regions: REGIONS } })
    const plugins = withPlugins('en')
    useAuthStore().token = 'token'
    wrapper = mount(DemoLinkDialog, { attachTo: document.body, global: plugins.global })
    await Promise.resolve()
    await nextTick()

    expect(get).toHaveBeenCalledTimes(1)
    expect(useSettingsStore().data.regions).toEqual(REGIONS)
  })

  it('asks for nothing before the sign-in', () => {
    const get = vi.spyOn(settingsApi, 'get')
    mountDialog('en', { loaded: false })
    expect(get).not.toHaveBeenCalled()
  })
})
