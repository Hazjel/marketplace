import { mount, flushPromises } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const stub = (tag) => ({ default: { template: `<${tag} />` } })
vi.mock('@/plugins/axios', () => ({ axiosInstance: { defaults: { baseURL: 'https://api.test/api' } } }))
vi.mock('@/components/App/Navbar.vue', () => stub('nav'))
vi.mock('@/components/App/Footer.vue', () => stub('footer'))
vi.mock('@/components/admin/Sidebar.vue', () => stub('aside'))
vi.mock('@/components/admin/BuyerSidebar.vue', () => stub('aside'))
vi.mock('@/components/admin/Topbar.vue', () => stub('header'))

const TEXT = 'Mode demo: pembayaran memakai kartu uji, tidak ada uang sungguhan'
const layouts = {
  buyer: () => import('@/layouts/App.vue'),
  seller: () => import('@/layouts/Admin.vue')
}

// What GET /api/health answers; the banner keeps the mode per page load, so
// every test starts from freshly loaded modules.
const health = (body) => fetch.mockResolvedValue({ json: async () => body })

const mountLayout = async (name) => {
  const wrapper = mount((await layouts[name]()).default, {
    global: { plugins: [createPinia()], stubs: { RouterView: true } }
  })
  await flushPromises()
  return wrapper
}

describe('DemoBanner', () => {
  beforeEach(() => {
    vi.resetModules()
    vi.stubGlobal('fetch', vi.fn())
  })

  describe.each(['buyer', 'seller'])('%s layout', (name) => {
    it('shows the banner while payments run on the Midtrans sandbox', async () => {
      health({ status: 'ok', payment_mode: 'sandbox' })

      const wrapper = await mountLayout(name)

      expect(fetch).toHaveBeenCalledWith('https://api.test/api/health')
      expect(wrapper.get('[data-testid="demo-banner"]').text()).toBe(TEXT)
    })

    it('shows nothing when payments are real', async () => {
      health({ status: 'ok', payment_mode: 'production' })

      const wrapper = await mountLayout(name)

      expect(fetch).toHaveBeenCalledTimes(1)
      expect(wrapper.find('[data-testid="demo-banner"]').exists()).toBe(false)
      expect(wrapper.text()).not.toContain('Mode demo')
    })
  })

  it('shows nothing when the mode is unknown', async () => {
    fetch.mockRejectedValue(new Error('Network Error'))
    expect((await mountLayout('buyer')).find('[data-testid="demo-banner"]').exists()).toBe(false)

    vi.resetModules()
    health({ status: 'ok' })
    expect((await mountLayout('seller')).find('[data-testid="demo-banner"]').exists()).toBe(false)
  })

  it('asks the API once per page load, also when the layout changes', async () => {
    health({ status: 'degraded', payment_mode: 'sandbox' })

    await mountLayout('buyer')
    const seller = await mountLayout('seller')

    expect(fetch).toHaveBeenCalledTimes(1)
    expect(seller.find('[data-testid="demo-banner"]').exists()).toBe(true)
  })
})
