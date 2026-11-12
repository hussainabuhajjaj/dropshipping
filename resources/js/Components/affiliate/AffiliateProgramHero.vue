<template>
    <section class="relative isolate -mx-[var(--page-gutter)] -mt-4 flex min-h-[420px] items-start overflow-hidden bg-[#0f172a] sm:min-h-[520px] sm:items-center lg:-mx-8">
        <img v-if="heroImage" :src="heroImage" :alt="t('Products available from SIMBAZU')" class="absolute inset-0 z-0 h-full w-full object-cover object-center" />
        <div class="absolute inset-0 z-10 bg-slate-950/45" aria-hidden="true"></div>
        <div class="relative z-20 mx-auto w-full max-w-7xl px-5 py-4 sm:px-8 sm:py-16 lg:px-12 lg:py-24">
            <div class="max-w-3xl text-white">
                <p class="inline-flex items-center gap-2 text-sm font-semibold text-amber-300">
                    <span class="h-px w-8 bg-amber-300" aria-hidden="true"></span>
                    {{ t('SIMBAZU AFFILIATE PROGRAM') }}
                </p>
                <h1 class="mt-4 max-w-3xl text-4xl font-bold leading-tight sm:mt-5 sm:text-5xl lg:text-6xl">{{ t('Turn your influence into income.') }}</h1>
                <p class="mt-4 max-w-2xl text-base leading-7 text-slate-100 sm:mt-6 sm:text-lg">
                    {{ t("Recommend products from SIMBAZU's catalog, share your referral link, and follow eligible referrals through your affiliate portal.") }}
                </p>
                <a href="#how-it-works" class="mt-1 inline-flex min-h-8 items-center text-sm font-semibold text-white underline decoration-white/60 underline-offset-4 transition hover:text-amber-200 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white">
                    {{ t('See how it works') }}
                </a>
                <div class="mt-1 flex flex-wrap items-center gap-x-5 gap-y-3 sm:mt-8">
                    <Link :href="joinUrl" class="inline-flex min-h-12 w-full items-center justify-center rounded-md bg-[#f59e0b] px-6 text-sm font-bold text-slate-950 transition hover:bg-amber-300 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white sm:w-auto">
                        {{ t(joinLabel) }}
                    </Link>
                </div>
            </div>
        </div>
    </section>
</template>

<script setup>
import { Link } from '@inertiajs/vue3'
import { useTranslations } from '@/i18n'

const { t } = useTranslations()

defineProps({
    heroImage: { type: String, default: null },
    joinUrl: { type: String, required: true },
    joinLabel: { type: String, required: true },
})
</script>
