<script setup lang="ts">
import DemoBanner from '@/components/DemoBanner.vue'
import Navbar from '@/components/App/Navbar.vue'
import Footer from '@/components/App/Footer.vue'
</script>

<template>
  <!-- Sticky together, so the demo banner stays above the sticky navbar. -->
  <div class="sticky top-0 z-50">
    <DemoBanner />
    <Navbar />
  </div>
  <RouterView />
  <Footer />
</template>
