<script setup lang="ts">
import { useI18n } from 'vue-i18n'

const { t } = useI18n()
</script>

<template>
  <aside class="fb-hint" aria-label="Cómo copiar el enlace de Facebook">
    <p class="fb-hint__lead">{{ t('events.evidenceFacebookCopyTitle') }}</p>
    <div class="fb-hint__stage" aria-hidden="true">
      <div class="fb-win">
        <div class="fb-win__chrome">
          <span class="fb-win__dots" />
          <div class="fb-win__omni">
            <i class="pi pi-lock" />
            <span class="fb-win__url">facebook.com/pagina/photos/a.185/1204</span>
            <span class="fb-win__copied">
              <i class="pi pi-check" />
              {{ t('events.evidenceFacebookCopied') }}
            </span>
          </div>
        </div>
        <div class="fb-win__page">
          <div class="fb-win__photo" />
          <div class="fb-win__actions">
            <span>{{ t('events.evidenceFacebookLike') }}</span>
            <span>{{ t('events.evidenceFacebookShare') }}</span>
            <span>{{ t('events.evidenceFacebookComment') }}</span>
          </div>
        </div>
      </div>
    </div>
    <ol class="fb-hint__steps">
      <li class="is-yes">
        <i class="pi pi-check-circle" />
        {{ t('events.evidenceFacebookCopyYes') }}
      </li>
      <li class="is-no">
        <i class="pi pi-times-circle" />
        {{ t('events.evidenceFacebookCopyNo') }}
      </li>
    </ol>
  </aside>
</template>

<style scoped>
.fb-hint {
  display: grid;
  gap: 0.55rem;
  margin-top: 0.15rem;
  padding: 0.75rem 0.8rem 0.8rem;
  border-radius: 14px;
  border: 1px solid color-mix(in srgb, #1877f2 18%, var(--pj-border));
  background: color-mix(in srgb, #1877f2 6%, #fff);
}

.fb-hint__lead {
  margin: 0;
  font-size: 0.82rem;
  font-weight: 700;
  line-height: 1.35;
  color: #071e48;
}

.fb-hint__stage {
  position: relative;
}

.fb-win {
  position: relative;
  overflow: hidden;
  border-radius: 12px;
  border: 1px solid #d7e0ee;
  background: #fff;
  box-shadow: 0 8px 20px color-mix(in srgb, #0f172a 8%, transparent);
}

.fb-win__chrome {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  padding: 0.4rem 0.5rem;
  background: #f1f5f9;
  border-bottom: 1px solid #e2e8f0;
}

.fb-win__dots {
  width: 2.1rem;
  height: 0.45rem;
  flex-shrink: 0;
  border-radius: 999px;
  background: linear-gradient(90deg, #f87171 0 0.4rem, #fbbf24 0.55rem 0.95rem, #34d399 1.1rem 1.5rem);
}

.fb-win__omni {
  position: relative;
  display: flex;
  align-items: center;
  gap: 0.35rem;
  min-width: 0;
  flex: 1;
  padding: 0.22rem 0.5rem;
  border-radius: 999px;
  background: #fff;
  color: #5b6b82;
  font-size: 0.68rem;
  font-weight: 650;
  overflow: hidden;
  animation: fb-omni 5s ease-in-out infinite;
}

.fb-win__omni i {
  font-size: 0.62rem;
  color: #16a34a;
}

.fb-win__url {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.fb-win__copied {
  position: absolute;
  right: 0.3rem;
  display: inline-flex;
  align-items: center;
  gap: 0.2rem;
  padding: 0.08rem 0.4rem;
  border-radius: 999px;
  background: #16a34a;
  color: #fff;
  font-size: 0.6rem;
  font-weight: 800;
  opacity: 0;
  transform: translateY(4px);
  animation: fb-copied 5s ease-in-out infinite;
}

.fb-win__page {
  padding: 0.55rem 0.65rem 0.6rem;
}

.fb-win__photo {
  height: 4.4rem;
  border-radius: 8px;
  background:
    linear-gradient(135deg, #dbeafe, #93c5fd 48%, #1d4ed8);
}

.fb-win__actions {
  display: grid;
  grid-template-columns: 1fr 1fr 1fr;
  margin-top: 0.4rem;
  font-size: 0.66rem;
  font-weight: 700;
  color: #5b6b82;
  text-align: center;
}

.fb-hint__steps {
  margin: 0;
  padding: 0;
  list-style: none;
  display: grid;
  gap: 0.28rem;
}

.fb-hint__steps li {
  display: flex;
  align-items: flex-start;
  gap: 0.4rem;
  font-size: 0.78rem;
  line-height: 1.35;
  color: #071e48;
}

.fb-hint__steps i {
  margin-top: 0.12rem;
}

.fb-hint__steps .is-yes i {
  color: #16a34a;
}

.fb-hint__steps .is-no i {
  color: #dc2626;
}

@keyframes fb-omni {
  0%,
  18% {
    box-shadow: none;
    background: #fff;
  }
  28%,
  68% {
    box-shadow: 0 0 0 2px #2563eb inset;
    background: #eff6ff;
  }
  82%,
  100% {
    box-shadow: none;
    background: #fff;
  }
}

@keyframes fb-copied {
  0%,
  32% {
    opacity: 0;
    transform: translateY(4px);
  }
  40%,
  72% {
    opacity: 1;
    transform: translateY(0);
  }
  86%,
  100% {
    opacity: 0;
    transform: translateY(-2px);
  }
}

@media (prefers-reduced-motion: reduce) {
  .fb-win__omni,
  .fb-win__copied {
    animation: none;
  }

  .fb-win__omni {
    box-shadow: 0 0 0 2px #2563eb inset;
    background: #eff6ff;
  }

  .fb-win__copied {
    opacity: 1;
    transform: none;
  }
}
</style>
