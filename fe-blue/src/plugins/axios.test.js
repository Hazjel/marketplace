import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { axiosInstance } from './axios'

// The interceptor reports errors as an "api-error" window event, which App.vue
// shows as a toast.
describe('axios error toasts', () => {
  let toasts
  const onToast = (event) => toasts.push(event.detail.message)
  const originalAdapter = axiosInstance.defaults.adapter

  // The API answers every request with this status.
  const apiAnswers = (status, message) => {
    axiosInstance.defaults.adapter = (config) =>
      Promise.reject({ config, response: { status, data: { message } } })
  }

  beforeEach(() => {
    toasts = []
    window.addEventListener('api-error', onToast)
  })

  afterEach(() => {
    window.removeEventListener('api-error', onToast)
    axiosInstance.defaults.adapter = originalAdapter
  })

  it('shows no toast when the API refuses a broadcast channel', async () => {
    apiAnswers(403, 'Anda tidak memiliki izin untuk melakukan aksi ini')

    await expect(
      axiosInstance.post('/broadcasting/auth', { channel_name: 'presence-online' })
    ).rejects.toMatchObject({ response: { status: 403 } })

    expect(toasts).toEqual([])
  })

  it('still shows a toast for a 403 anywhere else', async () => {
    apiAnswers(403, 'Anda tidak memiliki izin untuk melakukan aksi ini')

    await expect(axiosInstance.post('/store/1/verified')).rejects.toMatchObject({
      response: { status: 403 }
    })

    expect(toasts).toEqual(['Anda tidak memiliki izin untuk melakukan aksi ini'])
  })

  it('still shows a toast when broadcast authorization fails on the server', async () => {
    apiAnswers(500, 'boom')

    await expect(axiosInstance.post('/broadcasting/auth')).rejects.toMatchObject({
      response: { status: 500 }
    })

    expect(toasts).toEqual(['Kesalahan Sistem (500). Silakan coba lagi nanti.'])
  })

  it('shows no toast for a 401 on broadcast authorization, as before', async () => {
    apiAnswers(401, 'Sesi telah berakhir, silakan login kembali')

    await expect(axiosInstance.post('/broadcasting/auth')).rejects.toMatchObject({
      response: { status: 401 }
    })

    expect(toasts).toEqual([])
  })
})
