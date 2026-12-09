<template>
  <div
    class="min-h-screen bg-[#F8F9FA] text-[#191C1D] flex flex-col font-sans selection:bg-[#00346F] selection:text-white"
    :style="{ '--org-primary': org?.warna_tema || '#00346F' }"
  >
    <!-- Loading State Skeleton -->
    <div v-if="isLoading" class="flex-grow flex flex-col items-center justify-center py-28 space-y-3">
      <div class="w-8 h-8 border-2 border-slate-200 border-t-[#00346F] rounded-full animate-spin"></div>
      <p class="text-xs text-slate-500 font-medium">Memuat profil organisasi resmi...</p>
    </div>

    <!-- Error / Inactive State (404) -->
    <div v-else-if="error || !org" class="flex-grow flex flex-col items-center justify-center py-28 px-4 text-center">
      <div class="w-14 h-14 rounded-2xl bg-white border border-[#C2C6D3] text-[#00346F] flex items-center justify-center mb-4 text-xl font-extrabold shadow-2xs">
        404
      </div>
      <h1 class="text-2xl font-extrabold text-[#191C1D] mb-2 tracking-tight">Organisasi Tidak Ditemukan</h1>
      <p class="text-xs sm:text-sm text-[#424751] max-w-md mb-6 leading-relaxed">
        Organisasi yang Anda tuju belum terdaftar, berstatus nonaktif, atau alamat subdomain yang dimasukkan tidak valid.
      </p>
      <router-link
        to="/organizations"
        class="rounded-lg bg-[#00346F] px-5 py-2.5 text-xs font-semibold text-white hover:bg-[#002855] shadow-xs transition"
      >
        &larr; Kembali ke Direktori Ormawa
      </router-link>
    </div>

    <!-- Public Website Disabled by Admin -->
    <div v-else-if="org.modules?.public_website_enabled === false" class="flex-grow flex flex-col items-center justify-center py-28 px-4 text-center">
      <div class="w-14 h-14 rounded-2xl bg-amber-50 border border-amber-200 text-amber-600 flex items-center justify-center mb-4 text-xl font-extrabold shadow-2xs">
        🔒
      </div>
      <h1 class="text-2xl font-extrabold text-[#191C1D] mb-2 tracking-tight">Portal Publik Sedang Dinonaktifkan</h1>
      <p class="text-xs sm:text-sm text-[#424751] max-w-md mb-6 leading-relaxed">
        Portal website publik resmi <strong class="text-[#191C1D]">{{ org.nama }}</strong> sedang dinonaktifkan sementara oleh pihak pengurus.
      </p>
      <router-link
        to="/organizations"
        class="rounded-lg bg-[#00346F] px-5 py-2.5 text-xs font-semibold text-white hover:bg-[#002855] shadow-xs transition"
      >
        &larr; Kembali ke Direktori Ormawa
      </router-link>
    </div>

    <!-- Active Organization Content -->
    <template v-else>
      <OrganizationNavbar :organization="org" />
      <main id="main-content" class="flex-grow">
        <slot :organization="org">
          <router-view :organization="org" />
        </slot>
      </main>
      <PublicFooter :organization="org" />
    </template>
  </div>
</template>

<script setup lang="ts">
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { useRoute } from 'vue-router'
import { usePublicStore } from '@/stores/public'
import { publicService } from '@/services/publicService'
import { isValidGaTrackingId } from '@/utils/sanitize'
import OrganizationNavbar from '@/components/public/OrganizationNavbar.vue'
import PublicFooter from '@/components/public/PublicFooter.vue'
import type { PublicOrganization } from '@/types/public'

const props = defineProps<{
  tenantSlug?: string | null
}>()

const route = useRoute()
const publicStore = usePublicStore()
const activeSlug = computed(() => (route.params.slug as string) || props.tenantSlug || publicStore.currentTenantSlug || '')
const org = ref<PublicOrganization | null>(null)
const isLoading = ref(true)
const error = ref<string | null>(null)

const injectGoogleAnalytics = (trackingId?: string | null) => {
  // Remove existing org GA scripts
  document.querySelectorAll('script[data-org-ga]').forEach(el => el.remove())

  if (!trackingId || !trackingId.trim() || org.value?.status !== 'active' || org.value?.modules?.public_website_enabled === false) {
    return
  }

  const cleanId = trackingId.trim()
  // Strict allowlist regex check to prevent Stored XSS via ga_tracking_id
  if (!isValidGaTrackingId(cleanId)) {
    return
  }

  const scriptGtag = document.createElement('script')
  scriptGtag.async = true
  scriptGtag.src = `https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(cleanId)}`
  scriptGtag.setAttribute('data-org-ga', 'true')
  document.head.appendChild(scriptGtag)

  const scriptInit = document.createElement('script')
  scriptInit.setAttribute('data-org-ga', 'true')
  scriptInit.textContent = `
    window.dataLayer = window.dataLayer || [];
    function gtag(){dataLayer.push(arguments);}
    gtag('js', new Date());
    gtag('config', ${JSON.stringify(cleanId)});
  `
  document.head.appendChild(scriptInit)
}

const loadOrg = async () => {
  const slug = activeSlug.value
  if (!slug) {
    isLoading.value = false
    error.value = 'Organisasi tidak ditentukan.'
    return
  }
  isLoading.value = true
  error.value = null
  try {
    const data = await publicService.getOrganizationBySlug(slug)
    org.value = data
    injectGoogleAnalytics(data?.ga_tracking_id)
  } catch (err: unknown) {
    error.value = (err as { message?: string })?.message || 'Gagal memuat profil organisasi.'
  } finally {
    isLoading.value = false
  }
}

watch(activeSlug, () => {
  loadOrg()
})

onMounted(() => {
  loadOrg()
})

onUnmounted(() => {
  document.querySelectorAll('script[data-org-ga]').forEach(el => el.remove())
})
</script>
