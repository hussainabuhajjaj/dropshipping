<template>
    <section class="px-4 py-16 sm:px-6 lg:py-20">
        <div class="mx-auto grid max-w-7xl gap-12 lg:grid-cols-[1fr_0.9fr] lg:items-center">
            <div>
                <p class="text-sm font-bold uppercase text-blue-700">{{ t('Your network. Your recommendations.') }}</p>
                <h2 class="mt-3 text-3xl font-bold text-slate-900 sm:text-4xl">{{ t('A practical way to grow alongside SIMBAZU') }}</h2>
                <p class="mt-5 max-w-xl leading-7 text-slate-600">{{ t("Eligible orders attributed to your referral can generate commissions according to your assigned account terms. Commissions move through the program's review process before becoming available.") }}</p>
                <ul class="mt-7 space-y-4 text-sm text-slate-700">
                    <li v-for="item in benefits" :key="item" class="flex gap-3">
                        <span class="mt-1 h-2.5 w-2.5 shrink-0 rounded-sm bg-[#f59e0b]" aria-hidden="true"></span>
                        <span>{{ t(item) }}</span>
                    </li>
                </ul>
                <Link :href="joinUrl" class="mt-8 inline-flex min-h-12 items-center justify-center rounded-md bg-[#0f172a] px-6 text-sm font-bold text-white transition hover:bg-blue-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">{{ t(joinLabel) }}</Link>
            </div>

            <div class="border border-slate-200 bg-white p-5 shadow-[0_16px_40px_rgba(15,23,42,0.08)] sm:p-7">
                <div class="flex items-center justify-between border-b border-slate-200 pb-4">
                    <div>
                        <p class="text-xs font-semibold uppercase text-blue-700">{{ t('Affiliate portal') }}</p>
                        <h3 class="mt-1 text-lg font-bold text-slate-900">{{ t('Your referrals, in one place') }}</h3>
                    </div>
                    <span class="inline-flex h-10 w-10 items-center justify-center rounded-md bg-amber-100 text-amber-800" aria-hidden="true">
                        <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M7 7h10M7 12h10M7 17h6"/><path stroke-linecap="round" stroke-linejoin="round" d="M4 3h16a1 1 0 011 1v16a1 1 0 01-1 1H4a1 1 0 01-1-1V4a1 1 0 011-1z"/></svg>
                    </span>
                </div>
                <div class="mt-5 space-y-3">
                    <div v-for="feature in portalFeatures" :key="feature.title" class="flex items-start justify-between gap-4 border-b border-slate-100 pb-3 last:border-0">
                        <div>
                            <p class="text-sm font-semibold text-slate-900">{{ t(feature.title) }}</p>
                            <p class="mt-1 text-xs leading-5 text-slate-600">{{ t(feature.description) }}</p>
                        </div>
                        <span class="shrink-0 rounded-sm bg-slate-100 px-2 py-1 text-xs font-medium text-slate-700">{{ t('Available') }}</span>
                    </div>
                </div>
                <p class="mt-3 text-xs text-slate-500">{{ t('Portal capabilities shown here reflect existing affiliate account tools.') }}</p>
            </div>
        </div>
    </section>
</template>

<script setup>
import { Link } from '@inertiajs/vue3'
import { useTranslations } from '@/i18n'

const { t } = useTranslations()

defineProps({
    joinUrl: { type: String, required: true },
    joinLabel: { type: String, required: true },
})

const benefits = [
    'A personal referral link for sharing SIMBAZU products.',
    'Referral and commission status in a dedicated affiliate portal.',
    'A catalog spanning active product categories.',
    'Withdrawal requests for eligible available balances, subject to program review.',
]

const portalFeatures = [
    { title: 'Referral link', description: 'Copy and share your unique link.' },
    { title: 'Referral activity', description: 'Review attributed visits and converted referrals.' },
    { title: 'Commission status', description: 'See commission records and their current status.' },
    { title: 'Withdrawal requests', description: 'Request a withdrawal when account rules allow.' },
]
</script>
