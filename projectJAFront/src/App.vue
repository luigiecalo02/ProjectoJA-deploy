<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import Toast from 'primevue/toast'
import PageLoader from '@/components/PageLoader.vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const { t } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const navigating = ref(true)

watch(
  () => auth.isAuthenticated,
  (authenticated) => {
    if (authenticated) return
    const needsAuth = router.currentRoute.value.matched.some((record) => record.meta.requiresAuth)
    if (!needsAuth) return
    void router.replace({ name: 'login' }).catch(() => {
      window.location.replace('/login')
    })
  },
)
let hideTimer: number | undefined
let failsafeTimer: number | undefined

function clearLoaderTimers(): void {
  if (hideTimer) window.clearTimeout(hideTimer)
  if (failsafeTimer) window.clearTimeout(failsafeTimer)
  hideTimer = undefined
  failsafeTimer = undefined
}

function hideLoader(): void {
  clearLoaderTimers()
  navigating.value = false
}

router.beforeEach(() => {
  navigating.value = true
  if (failsafeTimer) window.clearTimeout(failsafeTimer)
  failsafeTimer = window.setTimeout(hideLoader, 8000)
})

router.afterEach(() => {
  if (hideTimer) window.clearTimeout(hideTimer)
  hideTimer = window.setTimeout(hideLoader, 280)
})

router.onError(() => {
  hideLoader()
})

void router.isReady().then(() => {
  hideTimer = window.setTimeout(hideLoader, 280)
})

onBeforeUnmount(() => {
  clearLoaderTimers()
})
</script>

<template>
  <PageLoader
    :show="navigating"
    fullscreen
    :label="t('common.loading')"
  />
  <RouterView />
  <Toast position="top-right" />
</template>
