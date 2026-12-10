<script>
import { ref } from 'vue'
import { axiosInstance } from '@/plugins/axios'

// Module scope: one health request per page load, shared by every layout, so
// the banner does not blink when the layout changes.
const sandbox = ref(false)
let asked = false
</script>

<script setup>
// The API refuses withdrawals and Saldo Blukios payments while Midtrans runs
// on its sandbox, and says so in GET /api/health (payment_mode). This strip
// only tells people why; nothing is enforced here.
if (!asked) {
  asked = true
  // fetch, not axiosInstance: a failing health check must not raise the global
  // error toast. A degraded API answers 503 with the same body, so the status
  // is not checked. Mode unknown: no banner.
  fetch(`${axiosInstance.defaults.baseURL}/health`)
    .then((response) => response.json())
    .then((health) => (sandbox.value = health.payment_mode === 'sandbox'))
    .catch(() => {})
}
</script>

<template>
  <div
    v-if="sandbox"
    role="status"
    data-testid="demo-banner"
    class="w-full shrink-0 bg-amber-100 px-4 py-1.5 text-center text-xs font-medium text-amber-900 dark:bg-amber-900/40 dark:text-amber-200"
  >
    Mode demo: pembayaran memakai kartu uji, tidak ada uang sungguhan
  </div>
</template>
