import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import en from '@/modules/api-product/locales/en.js'
import GatewayRoutes from '@/modules/api-product/components/GatewayRoutes.vue'
import { apiProductApi } from '@/modules/api-product/api/apiProduct'
import { projectsApi } from '@/api/projects'
import { environmentsApi } from '@/api/environments'

// "Only through the gateway" the region did not take yet (docs/api-product.md#only-through-the-gateway):
// the API's answer carries a warning and RunR tries again; the console shows the warning instead of
// the success toast, so nobody takes the own address for closed while it may still serve.

const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))
vi.mock('@/modules/api-product/api/apiProduct', () => ({
  apiProductApi: {
    gateways: vi.fn(), gateway: vi.fn(), createGateway: vi.fn(), addRoute: vi.fn(), removeRoute: vi.fn(), updateRoute: vi.fn(),
  },
}))

const ok = (data) => Promise.resolve({ data })
const WARNING = 'Saved, but the region did not take "Only through the gateway" yet.'

function i18n() {
  return createI18n({ legacy: false, locale: 'en', fallbackLocale: 'en', missingWarn: false, fallbackWarn: false, messages: { en: { ...en, common: { cancel: 'Cancel' } } } })
}

const gateway = {
  id: 'gw1',
  knative_region_id: 'r1',
  routes: [
    { id: 'r-prod', path: '/shop', project: { name: 'shop' }, environment: null, url: 'https://jane.eu.test/shop', auth_mode: 'public', gateway_only: false },
  ],
}

beforeEach(() => {
  setActivePinia(createPinia())
  toast.success.mockReset()
  toast.error.mockReset()
  vi.mocked(apiProductApi.gateway).mockReturnValue(ok({ data: gateway }))
})
afterEach(() => vi.restoreAllMocks())

describe('GatewayRoutes: gateway-only the region did not take', () => {
  it.each([
    ['with the warning', { data: { id: 'r-prod', gateway_only: true }, warning: WARNING }, true],
    ['without one', { data: { id: 'r-prod', gateway_only: true } }, false],
  ])('a saved change %s', async (_, answer, warned) => {
    vi.mocked(apiProductApi.updateRoute).mockReturnValue(ok(answer))
    const w = mount(GatewayRoutes, { props: { gateway }, global: { plugins: [i18n()] } })

    await w.get('[data-test="route-gateway-only"]').setValue(true)
    await w.get('[data-test="route-save"]').trigger('click')
    await flushPromises()

    expect(apiProductApi.updateRoute).toHaveBeenCalledWith('gw1', 'r-prod', { auth_mode: 'public', gateway_only: true })
    if (warned) {
      expect(toast.error).toHaveBeenCalledWith(WARNING, 6000)
      expect(toast.success).not.toHaveBeenCalled()
    } else {
      expect(toast.success).toHaveBeenCalled()
      expect(toast.error).not.toHaveBeenCalled()
    }
  })

  it('a new gateway-only route with the warning', async () => {
    vi.spyOn(projectsApi, 'list').mockReturnValue(ok({ data: [{ id: 'p1', name: 'shop' }] }))
    vi.spyOn(environmentsApi, 'list').mockReturnValue(ok({ data: [{ id: 'e-prod', name: 'production', is_primary: true, knative_region_id: 'r1' }] }))
    vi.mocked(apiProductApi.addRoute).mockReturnValue(ok({ data: { id: 'new', gateway_only: true }, warning: WARNING }))
    const w = mount(GatewayRoutes, { props: { gateway: { ...gateway, routes: [] } }, global: { plugins: [i18n()] } })

    await w.get('[data-test="route-add-open"]').trigger('click')
    await flushPromises()
    await w.get('[data-test="route-add-project"]').setValue('p1')
    await flushPromises()
    await w.get('[data-test="route-add-path"]').setValue('/orders')
    await w.get('[data-test="route-add-gateway-only"]').setValue(true)
    await w.get('[data-test="route-add"]').trigger('submit')
    await flushPromises()

    expect(apiProductApi.addRoute).toHaveBeenCalledWith('gw1', { project_id: 'p1', path: '/orders', gateway_only: true })
    expect(toast.error).toHaveBeenCalledWith(WARNING, 6000)
    expect(toast.success).not.toHaveBeenCalled()
  })
})
