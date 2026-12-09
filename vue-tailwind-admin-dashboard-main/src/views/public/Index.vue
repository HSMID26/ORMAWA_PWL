<template>
  <OrganizationLayout v-if="tenantSlug" :tenant-slug="tenantSlug">
    <template #default="{ organization }">
      <OrganizationHome v-if="organization" :organization="organization" />
    </template>
  </OrganizationLayout>
  <PortalHome v-else />
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { usePublicStore } from '@/stores/public'
import PortalHome from '@/views/public/PortalHome.vue'
import OrganizationHome from '@/views/public/OrganizationHome.vue'
import OrganizationLayout from '@/components/public/OrganizationLayout.vue'

const publicStore = usePublicStore()
const tenantSlug = computed(() => publicStore.currentTenantSlug)
</script>
