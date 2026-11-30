<template>
    <StorefrontLayout>
        <Head :title="t('SIMBAZU Affiliate Program')">
            <meta name="description" head-key="description" :content="t('Share SIMBAZU products with your community and build an affiliate journey with referral tracking and a dedicated affiliate portal.')" />
            <link head-key="canonical" rel="canonical" :href="canonicalUrl" />
            <meta property="og:title" head-key="og:title" :content="t('Join the SIMBAZU Affiliate Program')" />
            <meta property="og:description" head-key="og:description" :content="t('Turn trusted recommendations into a growing partnership with SIMBAZU.')" />
            <meta property="og:type" head-key="og:type" content="website" />
            <meta property="og:url" head-key="og:url" :content="canonicalUrl" />
            <meta v-if="heroImage" property="og:image" head-key="og:image" :content="heroImage" />
        </Head>

        <AffiliateProgramHero
            :hero-image="heroImage"
            :join-url="joinUrl"
            :join-label="joinLabel"
        />
        <AffiliateProgramSteps :join-url="joinUrl" :join-label="joinLabel" />
        <AffiliateProgramCatalog :categories="categories" :join-url="joinUrl" />
        <AffiliateProgramOpportunity :join-url="joinUrl" :join-label="joinLabel" />
        <AffiliateProgramFaq />

        <section class="bg-[#0f172a] px-4 py-16 text-white sm:px-6 lg:py-20">
            <div class="mx-auto flex max-w-6xl flex-col items-start justify-between gap-8 sm:flex-row sm:items-center">
                <div class="max-w-2xl">
                    <p class="text-sm font-semibold uppercase text-amber-300">{{ t('SIMBAZU partners') }}</p>
                    <h2 class="mt-3 text-3xl font-bold">{{ t('Ready to grow with SIMBAZU?') }}</h2>
                    <p class="mt-3 text-slate-300">{{ t('Start with an affiliate account and share products your community will appreciate.') }}</p>
                </div>
                <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row">
                    <Link :href="joinUrl" class="inline-flex min-h-12 items-center justify-center rounded-md bg-[#f59e0b] px-6 text-sm font-bold text-slate-950 transition hover:bg-amber-300 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white">
                        {{ t(joinLabel) }}
                    </Link>
                    <Link v-if="!isAffiliate && !hasAffiliateAccount" :href="affiliateLoginUrl" class="inline-flex min-h-12 items-center justify-center rounded-md border border-slate-500 px-6 text-sm font-semibold text-white transition hover:border-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white">
                        {{ t('Affiliate log in') }}
                    </Link>
                </div>
            </div>
        </section>
    </StorefrontLayout>
</template>

<script setup>
import { Head, Link } from '@inertiajs/vue3'
import StorefrontLayout from '@/Layouts/StorefrontLayout.vue'
import AffiliateProgramHero from '@/Components/affiliate/AffiliateProgramHero.vue'
import AffiliateProgramSteps from '@/Components/affiliate/AffiliateProgramSteps.vue'
import AffiliateProgramCatalog from '@/Components/affiliate/AffiliateProgramCatalog.vue'
import AffiliateProgramOpportunity from '@/Components/affiliate/AffiliateProgramOpportunity.vue'
import AffiliateProgramFaq from '@/Components/affiliate/AffiliateProgramFaq.vue'
import { useTranslations } from '@/i18n'

const { t } = useTranslations()

defineProps({
    categories: { type: Array, default: () => [] },
    heroImage: { type: String, default: null },
    joinUrl: { type: String, required: true },
    joinLabel: { type: String, required: true },
    isAffiliate: { type: Boolean, default: false },
    hasAffiliateAccount: { type: Boolean, default: false },
    affiliateLoginUrl: { type: String, required: true },
    canonicalUrl: { type: String, required: true },
})
</script>
