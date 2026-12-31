<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import Button from 'primevue/button'
import Drawer from 'primevue/drawer'
import Menu from 'primevue/menu'
import Popover from 'primevue/popover'
import type { MenuItem } from 'primevue/menuitem'
import { getPageChrome } from '@/composables/usePageChrome'
import { resolveFileUrl } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { useThemeStore } from '@/stores/theme'
import { useBrandStore } from '@/stores/brand'
import { usePermission } from '@/composables/usePermission'
import { useFieldModeStore } from '@/stores/fieldMode'
import FieldModeBanner from '@/components/fieldMode/FieldModeBanner.vue'
import { brandConfig } from '@/config/brand'
import { pagesService } from '@/services/pagesService'
import { eventListLocation } from '@/modules/events/eventListRoute'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const theme = useThemeStore()
const brand = useBrandStore()
const { can } = usePermission()
const fieldMode = useFieldModeStore()
const menuRouteNames = ref<Set<string> | null>(null)

const drawerOpen = ref(false)
const loggingOut = ref(false)
const stoppingImpersonation = ref(false)
const chrome = getPageChrome()
const chromeMenu = ref<InstanceType<typeof Menu> | null>(null)
const userMenu = ref<InstanceType<typeof Popover> | null>(null)
const isMobileChrome = ref(false)
let mobileMedia: MediaQueryList | null = null

const chromeTitle = computed(() => chrome.title || (route.meta.titleKey ? t(route.meta.titleKey) : ''))
const chromeSubtitle = computed(() => chrome.subtitle)
const chromeBackTo = computed(() => {
  if (chrome.backTo) return chrome.backTo
  const name = String(route.name ?? '')
  if (name === 'events.participate' || name === 'events.enroll') {
    return eventListLocation(route.query.from)
  }
  if (
    (name === 'events.judge' || name === 'events.judge.evaluaciones')
    && route.query.from === 'campamentos'
  ) {
    return eventListLocation('campamentos')
  }
  return route.meta.backTo ?? null
})
const chromeActions = computed(() => chrome.actions)
const hasChrome = computed(() => Boolean(chromeTitle.value || chromeBackTo.value || chromeActions.value.length))
const showMobileChromeTitle = computed(() => Boolean(chromeTitle.value) && isMobileChrome.value)
const desktopActions = computed(() => chromeActions.value.filter((action) => !action.overflow))
const floatingActions = computed(() =>
  isMobileChrome.value ? chromeActions.value.filter((action) => action.floatOnMobile) : [],
)
const menuActions = computed(() =>
  chromeActions.value.filter((action) => !(isMobileChrome.value && action.floatOnMobile)),
)
const overflowActions = computed(() => {
  const forced = menuActions.value.filter((action) => action.overflow)
  return forced.length ? forced : menuActions.value
})
const currentRole = computed(() => auth.contexto?.rol_display_name?.trim() || '')
const currentOrganization = computed(() => auth.contexto?.organizacion_nombre?.trim() || '')
const currentContextDetail = computed(() => {
  const ctx = auth.contexto
  if (!ctx) return ''
  if (!ctx.is_club) {
    const tipo = ctx.tipo_nombre?.trim() || ''
    if (tipo && tipo.toLowerCase() !== currentOrganization.value.toLowerCase()) return tipo
    return ''
  }
  return (ctx.club_tipos ?? [])
    .map((tipo) => clubMinistryLabel(tipo))
    .filter((label): label is string => Boolean(label))
    .join(' · ')
})
const avatarFailed = ref(false)
const brandFailed = ref(false)

const sessionAvatar = computed(() => {
  if (avatarFailed.value) return null
  return resolveFileUrl(auth.user?.avatar_url)
})

const sidebarTitle = computed(
  () => auth.contexto?.organizacion_nombre?.trim() || t('app.name'),
)

function clubMinistryLabel(tipo: string): string | null {
  if (tipo === 'conquistadores') return t('clubs.typeConquistadores')
  if (tipo === 'aventureros') return t('clubs.typeAventureros')
  if (tipo === 'guias_mayores') return t('clubs.typeGuias')
  return null
}

const sidebarSubtitle = computed(() => {
  const base = auth.contexto?.tipo_nombre?.trim() || t('app.tagline')
  if (!auth.contexto?.is_club) return base
  const types = (auth.contexto.club_tipos ?? [])
    .map((tipo) => clubMinistryLabel(tipo))
    .filter((label): label is string => !!label && label.toLowerCase() !== base.toLowerCase())
  if (!types.length) return base
  return `${base} · ${types.join(' · ')}`
})

const sidebarImage = computed(() => {
  if (brandFailed.value) return brandConfig.appIcon
  if (auth.contexto?.is_club) {
    return resolveFileUrl(auth.contexto.club_logo_url) || brandConfig.appIcon
  }
  return brandConfig.appIcon
})

const canSwitchContext = computed(() => (auth.contextOptions?.length ?? 0) > 1)

watch(
  () => auth.user?.avatar_url,
  () => {
    avatarFailed.value = false
  },
)

watch(
  () => auth.contexto?.club_logo_url,
  () => {
    brandFailed.value = false
  },
)
const chromeMenuItems = computed<MenuItem[]>(() =>
  overflowActions.value.map((action) => ({
    label: action.label,
    icon: action.icon,
    disabled: action.disabled || action.loading,
    command: () => action.onClick(),
  })),
)

function syncMobileChrome(event?: MediaQueryList | MediaQueryListEvent): void {
  isMobileChrome.value = event ? event.matches : Boolean(mobileMedia?.matches)
}

function goChromeBack(): void {
  if (chromeBackTo.value) {
    void router.push(chromeBackTo.value)
    return
  }
  router.back()
}

function toggleChromeMenu(event: Event): void {
  chromeMenu.value?.toggle(event)
}

function toggleUserMenu(event: Event): void {
  userMenu.value?.toggle(event)
}

function closeUserMenu(): void {
  userMenu.value?.hide()
}

function goProfile(): void {
  closeUserMenu()
  void router.push({ name: 'profile' })
}

function toggleTheme(): void {
  theme.toggle()
}

function logoutFromMenu(): void {
  if (!canLogout.value) return
  closeUserMenu()
  void logout()
}

function inProjectMenu(...candidates: string[]): boolean {
  if (!menuRouteNames.value) return false
  return candidates.some((name) => menuRouteNames.value!.has(name))
}

const navItems = computed(() => {
  const items = [
    { to: { name: 'dashboard' }, label: t('nav.dashboard'), icon: 'pi pi-home', show: can('dashboard.view') && inProjectMenu('dashboard') },
    { to: { name: 'users' }, label: t('nav.users'), icon: 'pi pi-users', show: can('users.view') && inProjectMenu('users') },
    { to: { name: 'roles' }, label: t('nav.roles'), icon: 'pi pi-shield', show: can('roles.view') && inProjectMenu('roles') },
    { to: { name: 'settings.platform' }, label: t('nav.settingsBrand'), icon: 'pi pi-cog', show: can('settings.view') && inProjectMenu('settings.platform', 'settings.brand', 'settings') },
    { to: { name: 'clubs' }, label: t('nav.clubs'), icon: 'pi pi-building', show: can('clubs.view') && inProjectMenu('clubs') },
    { to: { name: 'mi-club' }, label: t('nav.miClub'), icon: 'pi pi-flag', show: can('mi_club.view') && inProjectMenu('mi-club') },
    { to: { name: 'organizaciones' }, label: t('nav.organizaciones'), icon: 'pi pi-sitemap', show: can('organizaciones.view') && inProjectMenu('organizaciones') },
    { to: { name: 'personas' }, label: t('nav.personas'), icon: 'pi pi-id-card', show: can('personas.view') && inProjectMenu('personas') },
    { to: { name: 'integrantes' }, label: t('nav.integrantes'), icon: 'pi pi-users', show: can('integrantes.view') && inProjectMenu('integrantes') },
    { to: { name: 'events' }, label: t('nav.events'), icon: 'pi pi-calendar', show: can('events.view') && inProjectMenu('events') },
    { to: { name: 'campamentos' }, label: t('nav.campamentos'), icon: 'pi pi-compass', show: true },
    {
      to: { name: 'eventsCatalogos' },
      label: t('nav.eventsCatalogos'),
      icon: 'pi pi-tags',
      show: can('events.update') && inProjectMenu('events'),
    },
    {
      to: { name: 'segurosConsulta' },
      label: t('nav.segurosConsulta'),
      icon: 'pi pi-shield',
      show: can('seguros_consulta.view') && inProjectMenu('segurosConsulta'),
    },
    {
      to: { name: 'productosServicios' },
      label: t('nav.productosServicios'),
      icon: 'pi pi-box',
      show: can('productos_servicios.view') && inProjectMenu('productosServicios'),
    },
    { to: { name: 'lugares' }, label: t('nav.lugares'), icon: 'pi pi-map-marker', show: can('lugares.view') && inProjectMenu('lugares') },
  ]
  return items.filter((item) => item.show)
})

const mobileTabs = computed(() => {
  const byName = (name: string) => navItems.value.find((item) => item.to.name === name)
  const tabs: Array<{ key: string; label: string; icon: string; to?: { name: string } }> = [
    { key: 'inicio', label: t('nav.dashboard'), icon: 'pi pi-home' },
  ]
  for (const name of ['mi-club', 'campamentos', 'personas'] as const) {
    const item = byName(name)
    if (!item) continue
    tabs.push({ key: name, label: item.label, icon: item.icon, to: item.to })
  }
  return tabs
})

function isMobileTabActive(tab: { key: string; to?: { name: string } }): boolean {
  if (!tab.to) return drawerOpen.value || route.name === 'dashboard'
  return isActive(tab.key)
}

function onMobileTab(tab: { to?: { name: string } }): void {
  if (!tab.to) {
    drawerOpen.value = !drawerOpen.value
    return
  }
  navigate(tab.to)
}

function isActive(name: string): boolean {
  const routeName = String(route.name ?? '')
  if (name === 'events') {
    return routeName === 'events' || routeName.startsWith('events.')
  }
  if (
    name === 'users' ||
    name === 'roles' ||
    name === 'settings.platform' ||
    name === 'settings.brand' ||
    name === 'clubs' ||
    name === 'mi-club' ||
    name === 'personas' ||
    name === 'integrantes' ||
    name === 'organizaciones' ||
    name === 'lugares' ||
    name === 'terrenos' ||
    name === 'cabanas' ||
    name === 'segurosConsulta' ||
    name === 'productosServicios' ||
    name === 'eventsCatalogos'
  ) {
    return routeName.startsWith(name)
  }
  return route.name === name
}

const pageIcon = computed(() => {
  const match = navItems.value.find((item) => isActive(String(item.to.name)))
  return match?.icon || 'pi pi-th-large'
})

const canLogout = computed(() => fieldMode.online)

async function goToLogin(): Promise<void> {
  try {
    await router.replace({ name: 'login' })
  } catch {
    window.location.replace('/login')
    return
  }
  if (!window.location.pathname.startsWith('/login')) {
    window.location.replace('/login')
  }
}

async function logout(): Promise<void> {
  if (!canLogout.value) return
  loggingOut.value = true
  try {
    await auth.logout()
  } catch {
    auth.clearSession()
  } finally {
    loggingOut.value = false
    if (auth.isAuthenticated) {
      await router.push({ name: 'dashboard' })
    } else {
      await goToLogin()
    }
  }
}

async function returnToAdmin(): Promise<void> {
  closeUserMenu()
  drawerOpen.value = false
  stoppingImpersonation.value = true
  try {
    await auth.stopImpersonation()
    await router.push({ name: 'users' })
  } finally {
    stoppingImpersonation.value = false
  }
}

async function changeContext(): Promise<void> {
  await auth.switchContext()
  await router.push({ name: 'auth.context', query: { redirect: route.fullPath } })
}

function navigate(to: { name: string }): void {
  drawerOpen.value = false
  void router.push(to)
}

function switchContextFromMenu(): void {
  closeUserMenu()
  drawerOpen.value = false
  void changeContext()
}

let menuLoadId = 0

async function loadProjectMenu(): Promise<void> {
  const loadId = ++menuLoadId
  if (!auth.isAuthenticated) {
    menuRouteNames.value = null
    return
  }
  menuRouteNames.value = new Set()
  try {
    const items = await pagesService.menu()
    if (loadId !== menuLoadId) return
    menuRouteNames.value = new Set(
      items.flatMap((item) => [item.route_name, item.key].filter((name): name is string => Boolean(name))),
    )
  } catch {
    if (loadId !== menuLoadId) return
    menuRouteNames.value = new Set()
  }
}

watch(
  () => [
    auth.isAuthenticated,
    auth.contexto?.rol_id,
    auth.contexto?.organizacion_id,
  ],
  () => {
    void loadProjectMenu()
  },
)

watch(
  () => auth.isAuthenticated,
  (authenticated) => {
    if (!authenticated) void goToLogin()
  },
)

watch(
  () => route.fullPath,
  () => {
    userMenu.value?.hide()
  },
)

onMounted(() => {
  mobileMedia = window.matchMedia('(max-width: 899px)')
  syncMobileChrome(mobileMedia)
  mobileMedia.addEventListener('change', syncMobileChrome)
  void fieldMode.init()
  void loadProjectMenu()
})

onBeforeUnmount(() => {
  mobileMedia?.removeEventListener('change', syncMobileChrome)
})
</script>

<template>
  <div
    class="app-shell"
    :class="{ 'app-shell--dark': theme.isDark, 'app-shell--page-chrome': hasChrome }"
    :style="{
      '--pj-pattern': brand.patternCss,
    }"
  >
    <FieldModeBanner />
    <aside class="app-sidebar desktop-only">
      <div class="app-sidebar__brand">
        <img
          class="brand-mark"
          :src="sidebarImage"
          :alt="sidebarTitle"
          @error="brandFailed = true"
        />
        <div>
          <strong class="pj-display">{{ sidebarTitle }}</strong>
          <small>{{ sidebarSubtitle }}</small>
        </div>
      </div>

      <nav class="app-sidebar__nav">
        <button
          v-for="item in navItems"
          :key="String(item.to.name)"
          type="button"
          class="nav-link"
          :class="{ 'nav-link--active': isActive(String(item.to.name)) }"
          @click="navigate(item.to)"
        >
          <i :class="[item.icon, 'nav-link__icon']" />
          <span>{{ item.label }}</span>
        </button>
      </nav>

      <footer class="app-sidebar__legal">
        <strong>{{ t('app.name') }}</strong>
        <small>{{ t('app.copyright') }}</small>
      </footer>
    </aside>

    <div class="app-main">
      <div class="app-chrome">
        <header class="app-topbar">
          <div class="app-topbar__left">
            <Button
              v-if="chromeBackTo && isMobileChrome"
              class="page-chrome__back"
              text
              rounded
              icon="pi pi-arrow-left"
              :aria-label="t('common.back')"
              @click="goChromeBack"
            />
            <img
              v-if="!showMobileChromeTitle"
              class="mobile-brand-logo mobile-only"
              :src="sidebarImage"
              :alt="sidebarTitle"
              @error="brandFailed = true"
            />
            <div v-if="showMobileChromeTitle" class="page-chrome__titles">
              <strong class="page-chrome__title page-chrome__title--mobile">{{ chromeTitle }}</strong>
            </div>
          </div>

          <div class="app-topbar__right">
            <Button
              v-if="overflowActions.length"
              class="page-chrome__more mobile-only"
              text
              rounded
              icon="pi pi-ellipsis-v"
              :aria-label="t('nav.moreActions')"
              @click="toggleChromeMenu"
            />
            <Menu v-if="overflowActions.length" ref="chromeMenu" :model="chromeMenuItems" popup />

            <button
              type="button"
              class="user-chip"
              :aria-label="t('nav.accountMenu')"
              @click="toggleUserMenu"
            >
              <img
                v-if="sessionAvatar"
                class="user-chip__photo"
                :src="sessionAvatar"
                :alt="auth.user?.name || ''"
                @error="avatarFailed = true"
              />
              <span v-else class="user-chip__fallback">
                {{ auth.user?.name?.charAt(0)?.toUpperCase() || '?' }}
              </span>
              <div class="user-chip__meta">
                <span class="user-chip__name">{{ auth.user?.name }}</span>
                <small v-if="currentRole" class="user-chip__role">{{ currentRole }}</small>
              </div>
              <i class="pi pi-chevron-down user-chip__caret" aria-hidden="true" />
            </button>
            <Popover ref="userMenu" class="user-menu" appendTo="body" :base-z-index="2500">
              <div class="user-menu__list">
                <div
                  v-if="currentRole || currentOrganization"
                  class="user-menu__context"
                >
                  <span class="user-menu__context-label">{{ t('nav.currentRole') }}</span>
                  <strong v-if="currentRole" class="user-menu__context-role">{{ currentRole }}</strong>
                  <span v-if="currentOrganization" class="user-menu__context-org">{{ currentOrganization }}</span>
                  <span v-if="currentContextDetail" class="user-menu__context-detail">{{ currentContextDetail }}</span>
                </div>
                <div v-if="currentRole || currentOrganization" class="user-menu__separator" role="separator" />
                <button type="button" class="user-menu__item" @click="goProfile">
                  <i class="pi pi-user" aria-hidden="true" />
                  <span>{{ t('nav.profile') }}</span>
                </button>
                <button
                  v-if="canSwitchContext"
                  type="button"
                  class="user-menu__item"
                  @click="switchContextFromMenu"
                >
                  <i class="pi pi-sitemap" aria-hidden="true" />
                  <span>{{ t('auth.switchContext') }}</span>
                </button>
                <button type="button" class="user-menu__item" @click="toggleTheme">
                  <i :class="theme.isDark ? 'pi pi-sun' : 'pi pi-moon'" aria-hidden="true" />
                  <span>{{ theme.isDark ? t('nav.themeLight') : t('nav.themeDark') }}</span>
                </button>
                <button
                  v-if="auth.isImpersonating"
                  type="button"
                  class="user-menu__item"
                  :disabled="stoppingImpersonation"
                  @click="returnToAdmin"
                >
                  <i class="pi pi-undo" aria-hidden="true" />
                  <span>{{ t('users.stopImpersonation') }}</span>
                </button>
                <div class="user-menu__separator" role="separator" />
                <button
                  type="button"
                  class="user-menu__item user-menu__item--danger"
                  :disabled="!canLogout || loggingOut"
                  @click="logoutFromMenu"
                >
                  <i class="pi pi-sign-out" aria-hidden="true" />
                  <span>{{ t('nav.logout') }}</span>
                </button>
              </div>
            </Popover>
          </div>
        </header>

        <section v-if="hasChrome" class="page-toolbar desktop-only" aria-label="Acciones de la página">
          <div class="page-toolbar__left">
            <Button
              v-if="chromeBackTo"
              class="page-chrome__back"
              text
              rounded
              icon="pi pi-arrow-left"
              :aria-label="t('common.back')"
              @click="goChromeBack"
            />
            <i
              v-if="chromeTitle"
              :class="[pageIcon, 'page-chrome__mark']"
              aria-hidden="true"
            />
            <div v-if="chromeTitle" class="page-chrome__titles">
              <strong class="page-chrome__title">{{ chromeTitle }}</strong>
              <small v-if="chromeSubtitle" class="page-chrome__subtitle">{{ chromeSubtitle }}</small>
            </div>
          </div>
          <div v-if="desktopActions.length" class="page-chrome__actions">
            <Button
              v-for="action in desktopActions"
              :key="action.key"
              :class="action.class"
              :label="action.label"
              :icon="action.icon"
              :severity="action.severity"
              :outlined="action.outlined"
              :text="action.text"
              :loading="action.loading"
              :disabled="action.disabled"
              size="small"
              @click="action.onClick"
            />
          </div>
        </section>
      </div>

      <main class="app-content">
        <RouterView />
      </main>
    </div>

    <div v-if="floatingActions.length" class="page-chrome-fab mobile-only">
      <Button
        v-for="action in floatingActions"
        :key="action.key"
        :class="action.class"
        :label="action.label"
        :icon="action.icon"
        :severity="action.severity"
        :outlined="action.outlined"
        :loading="action.loading"
        :disabled="action.disabled"
        @click="action.onClick"
      />
    </div>

    <nav class="mobile-tabbar" :aria-label="t('nav.menu')">
      <button
        v-for="tab in mobileTabs"
        :key="tab.key"
        type="button"
        class="mobile-tabbar__item"
        :class="{ 'is-active': isMobileTabActive(tab) }"
        @click="onMobileTab(tab)"
      >
        <i :class="tab.icon" aria-hidden="true" />
        <span>{{ tab.label }}</span>
      </button>
    </nav>

    <Drawer v-model:visible="drawerOpen" position="left" class="mobile-drawer">
      <template #header>
        <div class="app-sidebar__brand">
          <img class="brand-mark" :src="sidebarImage" :alt="sidebarTitle" @error="brandFailed = true" />
          <div>
            <strong class="pj-display">{{ sidebarTitle }}</strong>
            <small>{{ sidebarSubtitle }}</small>
          </div>
        </div>
      </template>
      <nav class="app-sidebar__nav">
        <button
          v-for="item in navItems"
          :key="`m-${String(item.to.name)}`"
          type="button"
          class="nav-link"
          :class="{ 'nav-link--active': isActive(String(item.to.name)) }"
          @click="navigate(item.to)"
        >
          <i :class="[item.icon, 'nav-link__icon']" />
          <span>{{ item.label }}</span>
        </button>
      </nav>
      <div class="mobile-drawer__footer">
        <p v-if="auth.user?.name" class="mobile-drawer__user">{{ auth.user.name }}</p>
        <Button
          v-if="auth.isImpersonating"
          type="button"
          outlined
          fluid
          icon="pi pi-undo"
          :label="t('users.stopImpersonation')"
          :loading="stoppingImpersonation"
          @click="returnToAdmin"
        />
        <Button
          type="button"
          severity="danger"
          outlined
          fluid
          icon="pi pi-sign-out"
          :label="t('nav.logout')"
          :loading="loggingOut"
          :disabled="!canLogout"
          v-tooltip.top="canLogout ? undefined : t('fieldMode.logoutBlocked')"
          @click="logout"
        />
        <p v-if="!canLogout" class="mobile-drawer__offline-hint">{{ t('fieldMode.logoutBlocked') }}</p>
        <p class="app-sidebar__legal app-sidebar__legal--drawer">
          <strong>{{ t('app.name') }}</strong>
          <small>{{ t('app.copyright') }}</small>
        </p>
      </div>
    </Drawer>
  </div>
</template>

<style>
/* El Drawer de PrimeVue se monta en body: el scoped del layout no le pinta el fondo. */
html.dark .p-drawer.mobile-drawer,
html.dark .p-drawer.mobile-drawer .p-drawer-header,
html.dark .p-drawer.mobile-drawer .p-drawer-content,
html.dark .p-drawer.mobile-drawer .p-drawer-footer {
  background: var(--pj-bg-elevated);
  color: var(--pj-text);
}

.p-drawer.mobile-drawer {
  display: flex;
  flex-direction: column;
  height: 100%;
}

.p-drawer.mobile-drawer .p-drawer-header {
  padding-top: calc(0.85rem + env(safe-area-inset-top, 0px));
}

.p-drawer.mobile-drawer .p-drawer-content {
  display: flex;
  flex-direction: column;
  flex: 1 1 auto;
  min-height: 0;
}

.p-popover.user-menu {
  min-width: 17.5rem;
  z-index: 2500 !important;
}

html.dark .p-popover.user-menu {
  background: var(--pj-bg-elevated);
  border-color: var(--pj-border);
}

.user-menu__separator {
  height: 1px;
  margin: 0.25rem 0.35rem;
  background: color-mix(in srgb, #071e48 12%, transparent);
}

html.dark .user-menu__separator {
  background: color-mix(in srgb, #fff 16%, transparent);
}

.user-menu__list {
  display: flex;
  flex-direction: column;
  gap: 0.1rem;
  min-width: 16.5rem;
}

.user-menu__context {
  display: flex;
  flex-direction: column;
  gap: 0.12rem;
  margin: 0 0 0.2rem;
  padding: 0.55rem 0.7rem 0.65rem;
  border-radius: 8px;
  background: color-mix(in srgb, var(--pj-navy) 6%, white);
}

.user-menu__context-label {
  font-size: 0.68rem;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: #5b6b82;
}

.user-menu__context-role {
  font-size: 0.98rem;
  font-weight: 800;
  line-height: 1.2;
  color: #071e48;
  white-space: normal;
}

.user-menu__context-org,
.user-menu__context-detail {
  font-size: 0.78rem;
  font-weight: 600;
  line-height: 1.25;
  color: #5b6b82;
  white-space: normal;
}

html.dark .user-menu__context {
  background: color-mix(in srgb, #fff 8%, transparent);
}

html.dark .user-menu__context-label,
html.dark .user-menu__context-org,
html.dark .user-menu__context-detail {
  color: var(--pj-text-muted);
}

html.dark .user-menu__context-role {
  color: var(--pj-text);
}

.user-menu__item {
  display: flex;
  align-items: center;
  gap: 0.65rem;
  width: 100%;
  margin: 0;
  padding: 0.55rem 0.7rem;
  border: none;
  border-radius: 8px;
  background: transparent;
  color: #071e48;
  font: inherit;
  font-size: 0.9rem;
  font-weight: 600;
  text-align: left;
  cursor: pointer;
}

.user-menu__item i {
  font-size: 0.95rem;
  width: 1.1rem;
  text-align: center;
  flex-shrink: 0;
}

.user-menu__item span {
  white-space: nowrap;
}

.user-menu__item:hover {
  background: color-mix(in srgb, var(--pj-navy) 8%, transparent);
}

.user-menu__item--danger {
  color: #8a1c1c;
}

.user-menu__item:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

html.dark .user-menu__item {
  color: var(--pj-text);
}

html.dark .user-menu__item:hover {
  background: color-mix(in srgb, #fff 10%, transparent);
}

html.dark .user-menu__item--danger {
  color: #f5a5a5;
}
</style>

<style scoped>
.app-shell {
  min-height: 100vh;
  display: grid;
  grid-template-columns: 1fr;
  overflow-x: clip;
}

.app-sidebar {
  background: var(--pj-surface);
  border-right: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  padding: 0.85rem 0.7rem;
  display: flex;
  flex-direction: column;
  gap: 1rem;
  min-height: 100vh;
  position: sticky;
  top: 0;
}

.app-sidebar__brand {
  display: flex;
  gap: 0.55rem;
  align-items: flex-start;
  width: 100%;
  margin: 0;
  padding: 0.15rem 0.35rem;
  border: 0;
  background: transparent;
  color: inherit;
  text-align: left;
  font: inherit;
}

.brand-mark {
  width: 40px;
  height: 40px;
  margin-top: 0.1rem;
  border-radius: 50%;
  object-fit: contain;
  background: transparent;
  box-shadow: none;
  flex-shrink: 0;
}

.app-sidebar__brand > div {
  min-width: 0;
  flex: 1 1 auto;
}

.app-sidebar__brand strong {
  display: block;
  font-family: var(--pj-font-display);
  font-size: 0.88rem;
  font-weight: 700;
  letter-spacing: -0.03em;
  line-height: 1.2;
  color: var(--pj-text);
  white-space: normal;
  overflow-wrap: anywhere;
  word-break: break-word;
}

.app-sidebar__brand small {
  display: block;
  color: var(--pj-text-muted);
  font-size: 0.68rem;
  line-height: 1.25;
  white-space: normal;
}

.app-sidebar__nav {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  flex: 1 1 auto;
  min-height: 0;
  overflow-y: auto;
}

.app-sidebar__legal {
  margin-top: auto;
  padding: 0.65rem 0.35rem 0.15rem;
  border-top: 1px solid color-mix(in srgb, var(--pj-border) 60%, transparent);
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
}

.app-sidebar__legal strong {
  font-family: var(--pj-font-sans);
  font-size: 0.78rem;
  font-weight: 700;
  letter-spacing: 0;
  color: var(--pj-text);
}

.app-sidebar__legal small {
  font-family: var(--pj-font-sans);
  color: var(--pj-text-muted);
  font-size: 0.65rem;
  line-height: 1.35;
}

.app-sidebar__legal--drawer {
  margin-top: 0.75rem;
  border-top: 0;
  padding: 0;
}

.nav-link {
  display: flex;
  align-items: center;
  gap: 0.55rem;
  width: 100%;
  border: 0;
  background: transparent;
  font-family: var(--pj-font-sans);
  color: var(--pj-text-muted);
  border-radius: 8px;
  padding: 0.5rem 0.65rem;
  cursor: pointer;
  text-align: left;
  font-size: 0.875rem;
  transition: background 0.15s ease, color 0.15s ease;
}

.nav-link:hover {
  background: var(--pj-primary-soft);
  color: var(--pj-text);
}

.nav-link--active {
  background: var(--pj-primary-soft);
  color: var(--pj-primary);
  font-weight: 600;
  box-shadow: inset 3px 0 0 var(--pj-gold);
}

.nav-link__icon {
  width: 1.1rem;
  height: 1.1rem;
}

.app-main {
  min-width: 0;
  display: flex;
  flex-direction: column;
  min-height: 100vh;
  background-color: var(--pj-bg);
  background-image: var(--pj-pattern);
  background-repeat: repeat;
  background-size: 420px auto;
  background-position: center top;
}

.app-shell--dark .app-main {
  background-size: 480px auto;
}

.app-chrome {
  position: sticky;
  top: 0;
  z-index: 20;
  background: color-mix(in srgb, var(--pj-bg-elevated) 92%, transparent);
  backdrop-filter: blur(10px);
}

.app-topbar {
  min-height: calc(var(--pj-topbar-height) + env(safe-area-inset-top, 0px));
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.35rem;
  padding: env(safe-area-inset-top, 0px) max(0.5rem, env(safe-area-inset-right, 0px)) 0
    max(0.5rem, env(safe-area-inset-left, 0px));
  border-bottom: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
}

.app-topbar__left {
  display: flex;
  align-items: center;
  gap: 0.25rem;
  flex: 1 1 auto;
  min-width: 0;
}

.page-toolbar {
  display: none;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  min-width: 0;
  padding: 0.7rem 1rem;
  border-bottom: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  background: color-mix(in srgb, var(--pj-bg-elevated) 88%, transparent);
}

.page-toolbar__left {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  min-width: 0;
}

.page-chrome__mark {
  font-size: 2.35rem;
  line-height: 1;
  color: #071e48;
  flex-shrink: 0;
}

.app-shell--dark .page-chrome__mark,
.app-shell--dark .page-chrome__title {
  color: var(--pj-text);
}

.app-shell--dark .page-chrome__subtitle {
  color: var(--pj-text-muted);
}

.page-chrome__titles {
  min-width: 0;
  display: flex;
  flex-direction: column;
  justify-content: center;
}

.page-chrome__title {
  font-family: var(--pj-font-display);
  font-size: 2rem;
  font-weight: 700;
  line-height: 1.15;
  letter-spacing: -0.03em;
  color: #071e48;
}

.page-chrome__subtitle {
  color: #5b6b82;
  font-size: 0.8rem;
  line-height: 1.25;
}

.page-chrome__title--mobile {
  font-size: 1.05rem;
  letter-spacing: -0.02em;
}

.page-chrome__actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 0.4rem;
  flex-shrink: 0;
}
.page-chrome__excel.p-button {
  background: #217346;
  border-color: #185c37;
  color: #fff;
}
.page-chrome__excel.p-button:not(:disabled):hover {
  background: #185c37;
  border-color: #0f4a2a;
  color: #fff;
}

.app-topbar__right {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 0.15rem;
  min-width: 0;
  flex: 1 1 auto;
}

.app-topbar__action {
  flex-shrink: 0;
  color: #071e48;
}

.app-topbar__action :deep(.p-button-icon),
.app-topbar__action :deep(.p-icon) {
  color: inherit;
}

.app-shell--dark .app-topbar__action,
.app-shell--dark .app-topbar__action :deep(.p-button-icon),
.app-shell--dark .app-topbar__action :deep(.p-icon),
.app-shell--dark .app-topbar .mobile-only.p-button-text,
.app-shell--dark .app-topbar .page-chrome__back,
.app-shell--dark .app-topbar .page-chrome__more {
  color: #f4f8ff !important;
}

.app-shell--dark .app-topbar__action:hover,
.app-shell--dark .app-topbar .mobile-only.p-button-text:hover,
.app-shell--dark .app-topbar .page-chrome__back:hover,
.app-shell--dark .app-topbar .page-chrome__more:hover {
  background: color-mix(in srgb, #fff 16%, transparent) !important;
  color: #fff !important;
}

.app-shell--dark .user-chip:hover {
  background: color-mix(in srgb, #fff 12%, transparent);
}

.app-shell--dark .app-topbar__action:disabled,
.app-shell--dark .app-topbar__action.p-disabled {
  color: color-mix(in srgb, #f4f8ff 55%, transparent) !important;
}

.mobile-brand-logo {
  width: 28px;
  height: 28px;
  border-radius: 50%;
  object-fit: contain;
  background: transparent;
}

.user-chip {
  display: inline-flex;
  align-items: center;
  gap: 0.55rem;
  margin: 0;
  padding: 0.2rem 0.55rem 0.2rem 0.2rem;
  border: none;
  border-radius: 999px;
  background: var(--pj-bg-muted);
  color: inherit;
  font: inherit;
  cursor: pointer;
  text-align: left;
}

.user-chip:hover {
  background: color-mix(in srgb, var(--pj-navy) 10%, var(--pj-bg-muted));
}

.user-chip__caret {
  font-size: 0.7rem;
  color: var(--pj-text-muted);
  flex-shrink: 0;
}

.user-chip__photo,
.user-chip__fallback {
  width: 2rem;
  height: 2rem;
  border-radius: 50%;
  flex-shrink: 0;
}

.user-chip__photo {
  object-fit: cover;
  background: color-mix(in srgb, var(--pj-navy) 8%, transparent);
}

.user-chip__fallback {
  display: grid;
  place-items: center;
  font-weight: 700;
  font-size: 0.85rem;
  color: var(--pj-navy);
  background: color-mix(in srgb, var(--pj-navy) 12%, white);
}

.user-chip__meta {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.user-chip__name {
  font-size: 0.82rem;
  font-weight: 700;
  color: var(--pj-text);
  max-width: 160px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  line-height: 1.2;
}

.user-chip__role {
  font-size: 0.7rem;
  font-weight: 500;
  color: var(--pj-text-muted);
  max-width: 160px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  line-height: 1.2;
}

.app-content {
  padding: var(--pj-space-page);
  padding-bottom: max(var(--pj-space-page), env(safe-area-inset-bottom, 0px));
  flex: 1;
  min-width: 0;
  max-width: 100%;
}

.mobile-drawer__footer {
  margin-top: auto;
  display: flex;
  flex-direction: column;
  gap: 0.55rem;
  padding: 1rem 0 max(1.15rem, env(safe-area-inset-bottom, 0px));
}

.mobile-drawer__user {
  margin: 0;
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--pj-text-muted);
}

.mobile-drawer__offline-hint {
  margin: 0;
  font-size: 0.78rem;
  line-height: 1.35;
  color: var(--pj-text-muted);
}

.mobile-tabbar {
  display: none;
}

@media (max-width: 899px) {
  .app-shell {
    --pj-tabbar-clearance: calc(3.15rem + max(0.35rem, min(env(safe-area-inset-bottom, 0px), 0.65rem)));
  }

  .mobile-tabbar {
    position: fixed;
    z-index: 30;
    left: 0;
    right: 0;
    bottom: 0;
    display: flex;
    align-items: center;
    justify-content: space-around;
    padding: 0.28rem 0.35rem max(0.28rem, min(env(safe-area-inset-bottom, 0px), 0.65rem));
    background: rgba(255, 255, 255, 0.86);
    border-top: 0.5px solid rgba(60, 60, 67, 0.18);
    backdrop-filter: saturate(180%) blur(20px);
    -webkit-backdrop-filter: saturate(180%) blur(20px);
  }

  .mobile-tabbar__item {
    flex: 1 1 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 0.12rem;
    min-width: 0;
    padding: 0.15rem 0.2rem 0.2rem;
    border: none;
    background: transparent;
    color: #8e8e93;
    font: inherit;
    font-size: 0.62rem;
    font-weight: 600;
    line-height: 1.1;
    cursor: pointer;
  }

  .mobile-tabbar__item i {
    font-size: 1.25rem;
  }

  .mobile-tabbar__item span {
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mobile-tabbar__item.is-active {
    color: #0b2f6b;
  }

  html.dark .mobile-tabbar {
    background: rgba(22, 28, 36, 0.9);
    border-top-color: rgba(255, 255, 255, 0.12);
  }

  html.dark .mobile-tabbar__item.is-active {
    color: #8eb7ef;
  }

  .app-content {
    padding-bottom: var(--pj-tabbar-clearance);
  }

  .page-chrome-fab {
    position: fixed;
    right: 1rem;
    bottom: calc(var(--pj-tabbar-clearance) + 0.4rem);
    z-index: 28;
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 0.5rem;
  }

  .page-chrome-fab :deep(.p-button) {
    max-width: calc(100vw - 2rem);
    box-shadow: 0 8px 20px rgba(11, 47, 107, 0.28);
  }

  .page-chrome-fab :deep(.p-button-label) {
    min-width: 0;
    line-height: 1.15;
    white-space: normal;
    overflow-wrap: anywhere;
  }

  .user-chip {
    padding-right: 0.2rem;
    background: transparent;
  }

  .user-chip__caret {
    display: none;
  }

  .user-chip__meta {
    display: none;
  }

  .app-shell--page-chrome :deep(.pj-page__header:not(.standings-hero)),
  .app-shell--page-chrome :deep(.wizard__header),
  .app-shell--page-chrome :deep(.club-edit__header),
  .app-shell--page-chrome :deep(.org-form-page__header) {
    display: none;
  }
}

.desktop-only {
  display: none;
}

.mobile-only {
  display: inline-flex;
}

@media (min-width: 900px) {
  .app-shell {
    grid-template-columns: var(--pj-sidebar-width) 1fr;
    grid-template-rows: auto minmax(0, 1fr);
    height: 100vh;
    height: 100dvh;
    max-height: 100dvh;
    overflow: hidden;
  }

  .app-shell :deep(.field-banner) {
    grid-row: 1;
  }

  .app-sidebar,
  .app-main {
    grid-row: 2;
    min-height: 0;
    height: 100%;
    max-height: 100%;
  }

  .app-sidebar {
    position: relative;
    overflow: hidden;
  }

  .app-sidebar__nav {
    overscroll-behavior: contain;
  }

  .app-main {
    overflow-y: auto;
    overscroll-behavior: contain;
  }

  .desktop-only {
    display: flex;
  }

  .mobile-only {
    display: none !important;
  }

  .mobile-brand-logo {
    display: none !important;
  }

  .app-content {
    padding: 0.9rem 1.1rem 1.25rem;
  }

  .app-topbar {
    padding: 0 1rem;
  }

  .page-toolbar.desktop-only {
    display: flex;
  }

  .app-shell--page-chrome :deep(.pj-page__header:not(.standings-hero)),
  .app-shell--page-chrome :deep(.wizard__header),
  .app-shell--page-chrome :deep(.club-edit__header),
  .app-shell--page-chrome :deep(.org-form-page__header) {
    display: none;
  }
}
</style>
