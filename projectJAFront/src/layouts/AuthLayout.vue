<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { useThemeStore } from '@/stores/theme'
import Button from 'primevue/button'
import { brandConfig } from '@/config/brand'
import { toCssImageUrl } from '@/modules/settings/assetUrl'
import { loginHeroCopyVars } from '@/modules/settings/loginHeroCopy'
import { loginHeroFitVars } from '@/modules/settings/loginHeroFit'
import { useBrandStore } from '@/stores/brand'
import PwaInstallButton from '@/components/pwa/PwaInstallButton.vue'

const { t } = useI18n()
const route = useRoute()
const theme = useThemeStore()
const brand = useBrandStore()
const heroBroken = ref(false)
const isDesktop = ref(window.matchMedia('(min-width: 960px)').matches)
let media: MediaQueryList | null = null

function syncViewport(): void {
  isDesktop.value = Boolean(media?.matches)
}

onMounted(() => {
  media = window.matchMedia('(min-width: 960px)')
  syncViewport()
  media.addEventListener('change', syncViewport)
})

onBeforeUnmount(() => {
  media?.removeEventListener('change', syncViewport)
})

watch(() => brand.loginHero, () => {
  heroBroken.value = false
})

const heroUrl = computed(() => (heroBroken.value ? brandConfig.loginHero : brand.loginHero))
const heroCss = computed(() => toCssImageUrl(heroUrl.value))
const heroCopy = computed(() =>
  isDesktop.value ? brand.loginHeroCopy.desktop : brand.loginHeroCopy.mobile,
)
const heroStyle = computed(() => ({
  backgroundImage: heroCss.value,
  ...loginHeroFitVars(heroCopy.value.fit),
  ...loginHeroCopyVars(heroCopy.value),
}))
const shellStyle = computed(() => ({
  '--pj-pattern': brand.patternCss,
}))
</script>

<template>
  <div
    class="login-shell"
    :class="{ 'login-shell--wide': route.meta.wide }"
    :style="shellStyle"
  >
    <svg class="login-hero__clip-defs" aria-hidden="true" focusable="false">
      <defs>
        <clipPath id="pj-login-hero-clip-bottom" clipPathUnits="objectBoundingBox">
          <path
            d="M0,0 H1 V0.92
               C0.88,0.95 0.78,0.89 0.70,0.92
               C0.55,0.95 0.45,0.89 0.35,0.92
               C0.22,0.95 0.10,0.89 0,0.92 Z"
          />
        </clipPath>
        <clipPath id="pj-login-hero-clip-side" clipPathUnits="objectBoundingBox">
          <path
            d="M0,0 H0.925
               C0.95,0.12 0.90,0.20 0.925,0.28
               C0.95,0.40 0.90,0.48 0.925,0.56
               C0.95,0.68 0.90,0.76 0.925,0.84
               C0.95,0.92 0.91,0.97 0.925,1
               H0 Z"
          />
        </clipPath>
      </defs>
    </svg>
    <section
      class="login-hero"
      aria-label="ProjectJA"
      :style="heroStyle"
    >
      <img
        class="login-hero__image"
        :key="heroUrl"
        :src="heroUrl"
        alt=""
        decoding="async"
        @error="heroBroken = true"
      />
      <div class="login-hero__overlay" />

      <div class="login-hero__content">
        <div class="login-hero__copy">
          <h1 class="login-hero__title">
            <span>{{ heroCopy.line1 }}</span>
            <em>{{ heroCopy.line2 }}</em>
          </h1>
          <p class="login-hero__subtitle">{{ heroCopy.subtitle }}</p>
        </div>

        <ul class="login-hero__features">
          <li v-for="(item, index) in heroCopy.features" :key="`${item.title}-${index}`">
            <span class="feature-icon" aria-hidden="true">
              <i :class="item.icon" />
            </span>
            <div>
              <strong>{{ item.title }}</strong>
              <p>{{ item.desc }}</p>
            </div>
          </li>
        </ul>
      </div>
    </section>

    <section class="login-panel">
      <Button
        class="login-panel__theme"
        text
        rounded
        :icon="theme.isDark ? 'pi pi-sun' : 'pi pi-moon'"
        :aria-label="theme.isDark ? t('nav.themeLight') : t('nav.themeDark')"
        @click="theme.toggle()"
      />
      <div class="login-panel__card" :class="{ 'login-panel__card--wide': route.meta.wide }">
        <RouterView />
      </div>
      <PwaInstallButton class="login-panel__pwa" />
    </section>
  </div>
</template>

<style scoped>
.login-shell {
  position: relative;
  min-height: 100vh;
  display: grid;
  grid-template-columns: 1fr;
  background-color: var(--pj-bg);
  background-image: var(--pj-pattern);
  background-repeat: repeat;
  background-size: 420px auto;
  background-position: center top;
}

.login-hero {
  position: relative;
  min-height: 46vh;
  overflow: hidden;
  color: #fff;
  isolation: isolate;
  background-color: #07122a;
  background-size: cover;
  background-position: var(--hero-x, 50%) var(--hero-y, 50%);
  background-repeat: no-repeat;
  -webkit-clip-path: url(#pj-login-hero-clip-bottom);
  clip-path: url(#pj-login-hero-clip-bottom);
}

.login-hero__clip-defs {
  position: absolute;
  grid-column: 1;
  grid-row: 1;
  width: 0;
  height: 0;
  overflow: hidden;
  pointer-events: none;
}

.login-hero__image {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
  object-position: var(--hero-x, 50%) var(--hero-y, 50%);
  transform: scale(var(--hero-zoom, 1));
  transform-origin: var(--hero-x, 50%) var(--hero-y, 50%);
  z-index: 0;
}

.login-hero__overlay {
  position: absolute;
  inset: 0;
  z-index: 1;
  background:
    linear-gradient(180deg, rgba(7, 18, 42, 0.18) 0%, rgba(7, 18, 42, 0.42) 55%, rgba(7, 18, 42, 0.72) 100%),
    radial-gradient(circle at 18% 18%, rgba(245, 197, 24, 0.12), transparent 42%);
}

.login-hero__content {
  position: absolute;
  inset: 0;
  z-index: 2;
}

.login-hero__copy {
  position: absolute;
  left: var(--hero-copy-x, 6%);
  top: var(--hero-copy-y, 18%);
  z-index: 2;
  max-width: min(36rem, 82%);
}

.login-hero__title {
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 0.1rem;
  font-family: var(--pj-font-display);
  font-weight: 800;
  font-size: calc(clamp(1.85rem, 4.5vw, 3rem) * var(--hero-copy-size, 1));
  line-height: 1.05;
}

.login-hero__title em {
  font-family: var(--pj-font-display);
  font-style: normal;
  font-weight: 700;
  color: var(--pj-gold);
  font-size: 1.32em;
  line-height: 1;
}

.login-hero__subtitle {
  margin: 0.9rem 0 0;
  max-width: 34rem;
  color: rgba(255, 255, 255, 0.9);
  font-size: calc(0.96rem * var(--hero-copy-size, 1));
  line-height: 1.55;
}

.login-hero__features {
  position: absolute;
  left: var(--hero-features-x, 4%);
  top: var(--hero-features-y, 62%);
  right: auto;
  bottom: auto;
  width: min(92%, calc(100% - var(--hero-features-x, 4%) - 4%));
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  grid-template-columns: 1fr;
  gap: calc(0.5rem * var(--hero-features-size, 1));
}

.login-hero__features li {
  display: flex;
  gap: 0.75rem;
  align-items: flex-start;
}

.feature-icon {
  width: calc(2.45rem * var(--hero-features-size, 1));
  height: calc(2.45rem * var(--hero-features-size, 1));
  border-radius: 999px;
  border: 1.5px solid var(--pj-gold);
  display: grid;
  place-items: center;
  color: var(--pj-gold);
  flex-shrink: 0;
  font-size: calc(1rem * var(--hero-features-size, 1));
}

.login-hero__features strong {
  display: block;
  color: var(--pj-gold);
  font-size: calc(0.9rem * var(--hero-features-size, 1));
  margin-bottom: 0.2rem;
}

.login-hero__features p {
  margin: 0;
  color: rgba(255, 255, 255, 0.82);
  font-size: calc(0.82rem * var(--hero-features-size, 1));
  line-height: 1.4;
}

@media (max-width: 959px) {
  .login-hero {
    min-height: 58vh;
  }

  .feature-icon {
    width: calc(1.85rem * var(--hero-features-size, 1));
    height: calc(1.85rem * var(--hero-features-size, 1));
  }

  .login-hero__features strong {
    font-size: calc(0.8rem * var(--hero-features-size, 1));
  }

  .login-hero__features p {
    font-size: calc(0.74rem * var(--hero-features-size, 1));
  }
}

.login-panel {
  position: relative;
  display: grid;
  justify-items: center;
  align-content: center;
  gap: 0.85rem;
  padding: 1.25rem max(1.25rem, env(safe-area-inset-right, 0px))
    max(1.25rem, env(safe-area-inset-bottom, 0px)) max(1.25rem, env(safe-area-inset-left, 0px));
  background: transparent;
}

.login-panel__theme {
  position: absolute;
  top: 0.75rem;
  right: 0.75rem;
  color: var(--pj-text) !important;
}

.login-panel__pwa {
  width: min(100%, 420px);
}

.login-panel__card {
  width: min(100%, 420px);
  background: var(--pj-bg-elevated);
  color: var(--pj-text);
  border-radius: 1.25rem;
  box-shadow: 0 18px 50px rgba(11, 31, 74, 0.12);
  padding: 1.5rem 1.25rem 1.35rem;
}

.login-panel__card--wide {
  width: min(100%, 720px);
}

.login-shell--wide .login-panel__pwa {
  width: min(100%, 720px);
}

@media (min-width: 960px) {
  .login-shell {
    grid-template-columns: minmax(0, 1.2fr) minmax(360px, 0.8fr);
  }

  .login-shell--wide {
    grid-template-columns: minmax(0, 0.85fr) minmax(560px, 1.15fr);
  }

  .login-hero {
    min-height: 100vh;
    -webkit-clip-path: url(#pj-login-hero-clip-side);
    clip-path: url(#pj-login-hero-clip-side);
  }

  .login-hero__content {
    height: 100%;
  }

  .login-hero__copy {
    max-width: min(36rem, 70%);
  }

  .login-hero__features {
    left: var(--hero-features-x, 5%);
    top: var(--hero-features-y, 78%);
    width: min(88%, calc(100% - var(--hero-features-x, 5%) - 6%));
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }

  .login-panel__pwa {
    display: none;
  }

  .login-panel {
    padding: 2rem 2rem 2rem 1rem;
  }

  .login-panel__card {
    padding: 2rem 1.75rem;
  }
}
</style>
