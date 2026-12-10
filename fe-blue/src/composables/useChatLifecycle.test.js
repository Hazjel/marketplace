import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const echo = { join: vi.fn(), leave: vi.fn(), private: vi.fn(() => ({ listen: vi.fn() })) }
vi.mock('@/plugins/echo', () => ({ default: echo }))
vi.mock('@/plugins/axios', () => ({
  axiosInstance: { get: vi.fn().mockResolvedValue({ data: { data: [] } }) }
}))

const user = (privacy) => ({ id: 'user-1', name: 'Budi', privacy_prefs: privacy })

// The composable keeps its subscription state per page load, so every test
// starts from freshly loaded modules.
const mountWith = async (initialUser) => {
  const { useChatLifecycle } = await import('./useChatLifecycle')
  const { useAuthStore } = await import('@/stores/auth')
  const { useChatStore } = await import('@/stores/chat')
  const pinia = createPinia()
  setActivePinia(pinia)
  const authStore = useAuthStore()
  const chatStore = useChatStore()
  authStore.user = initialUser
  const join = vi.spyOn(chatStore, 'joinPresenceChannel').mockImplementation(() => {})
  const leave = vi.spyOn(chatStore, 'leavePresenceChannel').mockImplementation(() => {})

  // Two components install the lifecycle at once, as Navbar and App.vue do.
  const host = { setup: () => useChatLifecycle(), template: '<i />' }
  const wrappers = [0, 1].map(() => mount(host, { global: { plugins: [pinia] } }))
  await flushPromises()

  return { authStore, join, leave, wrappers }
}

describe('useChatLifecycle presence', () => {
  beforeEach(() => {
    vi.resetModules()
    vi.clearAllMocks()
  })

  it('joins the presence channel once for a user who shows their online status', async () => {
    const { join, leave } = await mountWith(user({ show_online_status: true }))

    expect(join).toHaveBeenCalledTimes(1)
    expect(leave).not.toHaveBeenCalled()
  })

  it('joins for a user who never saved privacy settings', async () => {
    const { join } = await mountWith(user(null))

    expect(join).toHaveBeenCalledTimes(1)
  })

  it('does not ask for the presence channel when the user hides their online status', async () => {
    const { join } = await mountWith(user({ show_online_status: false }))

    expect(join).not.toHaveBeenCalled()
    // The private chat channel is not affected.
    expect(echo.private).toHaveBeenCalledWith('chat.user-1')
  })

  it('leaves as soon as the setting is turned off', async () => {
    const { authStore, join, leave } = await mountWith(user({ show_online_status: true }))

    // What authStore.updateSettings does with the API's answer.
    authStore.user = user({ show_online_status: false })
    await flushPromises()

    expect(leave).toHaveBeenCalledTimes(1)
    expect(join).toHaveBeenCalledTimes(1)
  })

  it('joins as soon as the setting is turned back on', async () => {
    const { authStore, join, leave } = await mountWith(user({ show_online_status: false }))

    authStore.user = user({ show_online_status: true })
    await flushPromises()

    expect(join).toHaveBeenCalledTimes(1)
    expect(leave).not.toHaveBeenCalled()
  })

  it('does not join again when the user is refreshed with the setting unchanged', async () => {
    const { authStore, join } = await mountWith(user({ show_online_status: true }))

    authStore.user = user({ show_online_status: true })
    await flushPromises()

    expect(join).toHaveBeenCalledTimes(1)
  })

  it('leaves when the last component using chat is gone', async () => {
    const { leave, wrappers } = await mountWith(user({ show_online_status: true }))

    wrappers[0].unmount()
    expect(leave).not.toHaveBeenCalled()

    wrappers[1].unmount()
    expect(leave).toHaveBeenCalledTimes(1)
  })

  it('has nothing to leave for a hidden user when the last component is gone', async () => {
    const { leave, wrappers } = await mountWith(user({ show_online_status: false }))

    wrappers.forEach((wrapper) => wrapper.unmount())

    expect(leave).not.toHaveBeenCalled()
  })
})

describe('chat store presence', () => {
  beforeEach(() => {
    vi.resetModules()
    vi.clearAllMocks()
  })

  it('forgets who was online when it leaves the presence channel', async () => {
    const { useChatStore } = await import('@/stores/chat')
    setActivePinia(createPinia())
    const chatStore = useChatStore()
    chatStore.onlineUsers = [{ id: 'user-2' }]

    chatStore.leavePresenceChannel()
    await vi.dynamicImportSettled()

    expect(chatStore.onlineUsers).toEqual([])
    expect(echo.leave).toHaveBeenCalledWith('online')
  })
})
