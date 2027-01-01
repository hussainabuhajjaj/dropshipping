<template>
    <section id="how-it-works" class="scroll-mt-24 px-1 py-16 sm:py-20">
        <div class="mx-auto max-w-7xl">
            <div class="max-w-2xl">
                <p class="text-sm font-bold uppercase text-accent-ink">{{ t('A clear starting point') }}</p>
                <h2 class="mt-3 text-3xl font-bold text-slate-900 sm:text-4xl">{{ t('From recommendation to referral') }}</h2>
                <p class="mt-4 text-slate-600">{{ t('Use the existing affiliate account and referral tools to share SIMBAZU with the people who trust your recommendations.') }}</p>
            </div>
            <ol class="mt-10 grid gap-4 md:grid-cols-3">
                <li v-for="step in steps" :key="step.number" class="border-t-2 border-accent bg-white px-5 py-6 border border-line">
                    <span class="text-sm font-bold text-accent-ink">{{ step.number }}</span>
                    <h3 class="mt-4 text-xl font-semibold text-slate-900">{{ t(step.title) }}</h3>
                    <p class="mt-3 text-sm leading-6 text-slate-600">{{ t(step.body) }}</p>
                </li>
            </ol>

            <div class="mt-12 grid gap-10 border-t border-slate-200 pt-10 lg:grid-cols-[0.8fr_1.2fr]">
                <div>
                    <h3 class="text-2xl font-bold text-slate-900">{{ t('Made for people who share what they love') }}</h3>
                    <p class="mt-3 leading-7 text-slate-600">{{ t('Creators, bloggers, community organizers, students, and entrepreneurs can introduce useful products in their own voice.') }}</p>
                </div>
                <ul class="grid grid-cols-2 gap-x-6 gap-y-3 text-sm font-medium text-slate-800 sm:grid-cols-3">
                    <li v-for="channel in channels" :key="channel" class="flex items-center gap-2">
                        <span class="h-2 w-2 rounded-full bg-accent" aria-hidden="true"></span>{{ t(channel) }}
                    </li>
                </ul>
            </div>
            <div class="mt-8">
                <Link :href="joinUrl" class="text-sm font-bold text-accent-ink underline decoration-blue-300 underline-offset-4 hover:text-blue-900">{{ t(joinLabel) }}</Link>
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

const steps = [
    { number: '01', title: 'Join SIMBAZU', body: 'Create an affiliate account. New accounts begin with pending status while program access is reviewed.' },
    { number: '02', title: 'Get your referral link', body: 'Your affiliate portal provides a personal referral link to share with your audience.' },
    { number: '03', title: 'Share and track', body: 'Share SIMBAZU products through social channels, blogs, messaging, or your community and review attributed activity in the portal.' },
]

const channels = ['Instagram', 'TikTok', 'YouTube', 'Blogs', 'WhatsApp', 'Communities']
</script>
