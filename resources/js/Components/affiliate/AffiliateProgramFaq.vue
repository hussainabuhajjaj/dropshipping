<template>
    <section class="bg-white px-4 py-16 sm:px-6 lg:py-20">
        <div class="mx-auto grid max-w-7xl gap-10 lg:grid-cols-[0.7fr_1.3fr]">
            <div>
                <p class="text-sm font-bold uppercase text-accent-ink">{{ t('Good to know') }}</p>
                <h2 class="mt-3 text-3xl font-bold text-slate-900">{{ t('Affiliate program FAQ') }}</h2>
                <p class="mt-4 leading-7 text-slate-600">{{ t('Program access, commission eligibility, and withdrawal requests follow the terms configured for your account.') }}</p>
            </div>
            <div class="divide-y divide-slate-200 border-y border-slate-200">
                <details v-for="item in questions" :key="item.question" class="group py-5">
                    <summary class="flex cursor-pointer list-none items-center justify-between gap-4 text-start text-base font-semibold text-slate-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700">
                        {{ t(item.question) }}
                        <span class="text-xl text-accent-ink transition group-open:rotate-45" aria-hidden="true">+</span>
                    </summary>
                    <p class="mt-3 max-w-3xl pe-8 text-sm leading-6 text-slate-600">{{ t(item.answer) }}</p>
                </details>
            </div>
        </div>
    </section>
</template>

<script setup>
import { useTranslations } from '@/i18n'

const { t } = useTranslations()

const questions = [
    { question: 'What is the SIMBAZU Affiliate Program?', answer: 'It lets approved affiliates share SIMBAZU products through personal referral links and receive commissions for eligible attributed orders according to their account terms.' },
    { question: 'Who can join?', answer: 'Creators, publishers, community owners, and other applicants can register. New affiliate accounts begin in pending status.' },
    { question: 'How do referral links work?', answer: 'Your affiliate portal provides a personal link. When a visit is attributed, the existing referral tracking records it for the program.' },
    { question: 'How are commissions calculated and approved?', answer: 'Commission amounts use the rate assigned to the affiliate account and are recorded with a status. Eligibility and approval follow the program rules.' },
    { question: 'Can I track referrals?', answer: 'Yes. The affiliate portal shows referral activity, conversions, commissions, and account balances.' },
    { question: 'How do withdrawals work?', answer: 'Eligible affiliates can submit a withdrawal request from the portal when their available balance meets the account rules. A request is not a guaranteed payment date.' },
    { question: 'Can I share products on social media or WhatsApp?', answer: 'You can share your referral link through your usual channels, including social platforms, blogs, and messaging communities.' },
]
</script>
