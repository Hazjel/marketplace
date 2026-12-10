import axios from 'axios'
import Cookies from 'js-cookie'

// Buat instance axios
export const axiosInstance = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || 'http://localhost:8000/api', // URL backend Laravel
  headers: {
    'Content-Type': 'application/json',
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest'
  }
})

// Instance terpisah buat recommendation-service — path /recommend/* ada di root
// domain (bukan di bawah /api, lihat nginx location /recommend). Sengaja TANPA
// interceptor auth/401-redirect/toast-error: rekomendasi sifatnya nice-to-have,
// kalau gagal harus silent-fail, jangan sampai ganggu UX halaman produk/homepage
export const recoAxiosInstance = axios.create({
  baseURL: import.meta.env.VITE_RECOMMENDATION_BASE_URL || '/recommend',
  headers: {
    'Content-Type': 'application/json',
    Accept: 'application/json'
  },
  timeout: 5000
})

// Tambahkan interceptor ke axiosInstance (BUKAN axios global)
axiosInstance.interceptors.request.use(
  (config) => {
    const token = Cookies.get('token')

    if (token) {
      config.headers.Authorization = `Bearer ${token}`
    }

    // Inject Socket ID for broadcasting toOthers()
    if (window.Echo && window.Echo.socketId()) {
      config.headers['X-Socket-Id'] = window.Echo.socketId()
    }

    return config
  },
  (error) => {
    return Promise.reject(error)
  }
)

// Flag to prevent multiple concurrent 401 responses from triggering multiple redirects
let isHandling401 = false

// Menggunakan fallback sederhana karena useToast() dari vue-toastification hanya berjalan di dalam script setup Vue.
// Solusi: dispatch custom event yang nanti ditangkap oleh App.vue untuk memunculkan toast.
axiosInstance.interceptors.response.use(
  (response) => response,
  (error) => {
    const status = error.response?.status
    const message = error.response?.data?.message || 'Terjadi kesalahan pada server'
    const originalRequest = error.config

    // Jika 401 dari endpoint tertentu, biarkan komponen yang handle
    const ignoredEndpoints = ['/login', '/broadcasting/auth']
    if (status === 401 && originalRequest.url && ignoredEndpoints.some(e => originalRequest.url.includes(e))) {
      return Promise.reject(error)
    }

    // A refused channel is an answer for Echo, not an error to show: the API
    // refuses the presence channel to a user who hides their online status,
    // and a tab that was left open asks again when its websocket reconnects.
    if (status === 403 && originalRequest.url?.includes('/broadcasting/auth')) {
      return Promise.reject(error)
    }

    if (status === 401 && !isHandling401) {
      const hadToken = !!Cookies.get('token')
      Cookies.remove('token')

      // Hanya redirect jika user sebelumnya punya token (sesi expired)
      // Guest tanpa token tidak perlu di-redirect
      if (hadToken) {
        isHandling401 = true
        window.dispatchEvent(new CustomEvent('api-error', {
          detail: { message: 'Sesi Anda telah berakhir. Silakan login kembali.' }
        }))

        setTimeout(() => {
          isHandling401 = false
          window.location.href = '/auth/login'
        }, 1500)
      }
    } else if (status >= 500) {
      window.dispatchEvent(new CustomEvent('api-error', {
        detail: { message: 'Kesalahan Sistem (500). Silakan coba lagi nanti.' }
      }))
    } else if (status !== 422) {
      window.dispatchEvent(new CustomEvent('api-error', {
        detail: { message: message }
      }))
    }

    return Promise.reject(error)
  }
)
