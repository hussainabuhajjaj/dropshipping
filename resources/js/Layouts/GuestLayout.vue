<script setup>
import { computed } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { useTranslations } from '@/i18n'
import CookieConsentBanner from '@/Components/CookieConsentBanner.vue'

const { t, locale, availableLocales } = useTranslations()
const localeOptions = computed(() => {
    const entries = Object.entries(availableLocales.value ?? {})
    return entries.map(([code, label]) => ({ code, label }))
})

const csrfHeaders = () => {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
    return token ? { 'X-CSRF-TOKEN': token } : {}
}

const setLocale = (target) => {
    if (! target || target === locale.value) {
        return
    }
    router.post('/language', { language: target }, {
        preserveScroll: true,
        headers: csrfHeaders(),
    })
}
</script>

<template>
    <div class="auth-shell">
        <div class="auth-wrapper">
            <aside class="auth-aside">
                <Link href="/" class="auth-brand">Simbazu</Link>
                <p class="auth-tagline">{{ t('Curated global essentials, delivered with clarity.') }}</p>
                <div class="auth-points">
                    <div class="auth-point">
                        <svg viewBox="0 0 20 20" class="mt-0.5 h-4 w-4 shrink-0 text-accent" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M4 10.5l4 4 8-9" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <p>{{ t('Fast supplier confirmation and tracking updates.') }}</p>
                    </div>
                    <div class="auth-point">
                        <svg viewBox="0 0 20 20" class="mt-0.5 h-4 w-4 shrink-0 text-accent" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M4 10.5l4 4 8-9" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <p>{{ t('Delivery fee shown before you pay.') }}</p>
                    </div>
                    <div class="auth-point">
                        <svg viewBox="0 0 20 20" class="mt-0.5 h-4 w-4 shrink-0 text-accent" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M4 10.5l4 4 8-9" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <p>{{ t('Support on WhatsApp for every order.') }}</p>
                    </div>
                </div>
            </aside>

            <div class="auth-card">
                <div class="mb-5 flex justify-end">
                    <div class="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-white px-1 py-1 text-xs font-semibold text-slate-600">
                        <button
                            v-for="option in localeOptions"
                            :key="option.code"
                            type="button"
                            class="inline-flex min-h-10 min-w-10 items-center justify-center rounded-full px-2 py-1 uppercase transition"
                            :class="option.code === locale ? 'bg-slate-900 text-white' : 'hover:bg-slate-100'"
                            :title="option.label"
                            @click="setLocale(option.code)"
                        >
                            {{ option.code }}
                        </button>
                    </div>
                </div>
                <slot />
            </div>
        </div>
        <CookieConsentBanner />
    </div>
</template>

<style scoped>
.auth-shell {
    min-height: 100vh;
    min-height: 100dvh;
    background: #fff;
    color: #0A0A0A;
}

.auth-wrapper {
    min-height: inherit;
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    grid-template-rows: auto 1fr;
}

.auth-aside {
    background: #0A0A0A;
    color: #fff;
    padding: 20px;
}

.auth-brand {
    font-size: 24px;
    font-weight: 700;
}

.auth-tagline {
    margin-top: 4px;
    font-size: 14px;
    color: #C9C9CE;
}

.auth-points {
    display: none;
}

.auth-point {
    display: flex;
    gap: 12px;
    padding: 16px 0;
    border-top: 1px solid #3A3A3D;
    font-size: 15px;
}

.auth-card {
    width: 100%;
    max-width: 520px;
    padding: 24px 20px 48px;
}

@media (min-width: 900px) {
    .auth-wrapper {
        grid-template-columns: minmax(0, 5fr) minmax(0, 7fr);
        grid-template-rows: 1fr;
    }

    .auth-aside {
        display: flex;
        flex-direction: column;
        padding: 48px;
    }

    .auth-tagline {
        margin-top: 24px;
        max-width: 14ch;
        font-size: 40px;
        line-height: 1.15;
        font-weight: 700;
        color: #fff;
    }

    .auth-points {
        display: block;
        margin-top: auto;
    }

    .auth-card {
        padding: 48px 64px;
    }
}
</style>
