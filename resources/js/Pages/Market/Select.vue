<template>
    <Head title="Choose your market">
        <meta name="robots" content="noindex, nofollow" />
    </Head>

    <main class="min-h-screen bg-[#f7f7f5] px-4 py-8 text-slate-900 sm:px-6 sm:py-12">
        <div class="mx-auto flex min-h-[calc(100vh-4rem)] w-full max-w-3xl flex-col justify-center">
            <a href="/" class="mb-10 inline-flex w-fit items-center gap-2 text-xl font-extrabold tracking-tight" aria-label="Simbazu">
                <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-[#f59e0b] text-lg text-slate-950">S</span>
                <span>SIMBAZU</span>
            </a>

            <div class="max-w-2xl">
                <p class="text-sm font-bold uppercase tracking-[0.12em] text-amber-700">Welcome to Simbazu</p>
                <h1 class="mt-3 text-3xl font-extrabold leading-tight sm:text-4xl">Where are you shopping from?</h1>
                <p class="mt-3 max-w-xl text-base leading-7 text-slate-600">
                    Choose your shopping country to see local prices and currency. Your delivery address will determine the final checkout market.
                </p>
                <p v-if="disabledMarketMessage" class="mt-4 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-950" role="status">
                    {{ disabledMarketMessage }}
                </p>
            </div>

            <div class="mt-8 grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="Shopping country">
                <button
                    v-for="market in markets"
                    :key="market.id"
                    type="button"
                    role="radio"
                    :aria-checked="selectedCountry === market.country"
                    class="flex min-h-28 items-center gap-4 rounded-lg border bg-white p-5 text-start shadow-sm transition hover:border-amber-400 hover:shadow-md focus:outline-none focus-visible:ring-4 focus-visible:ring-amber-200"
                    :class="selectedCountry === market.country ? 'border-amber-500 ring-2 ring-amber-400/30' : 'border-slate-200'"
                    @click="selectedCountry = market.country"
                >
                    <span class="text-4xl" aria-hidden="true">{{ market.country === 'CI' ? '🇨🇮' : '🇦🇪' }}</span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-base font-bold">{{ market.label }}</span>
                        <span class="mt-1 block text-sm text-slate-500">Prices shown in {{ market.currency }}</span>
                    </span>
                    <span
                        class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full border"
                        :class="selectedCountry === market.country ? 'border-amber-600 bg-amber-500 text-white' : 'border-slate-300'"
                        aria-hidden="true"
                    >
                        <svg v-if="selectedCountry === market.country" viewBox="0 0 16 16" class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.5">
                            <path d="m3 8 3 3 7-7" />
                        </svg>
                    </span>
                </button>
            </div>

            <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:items-center">
                <button
                    type="button"
                    class="inline-flex min-h-12 items-center justify-center rounded-lg bg-slate-950 px-6 py-3 text-sm font-bold text-white transition hover:bg-slate-800 focus:outline-none focus-visible:ring-4 focus-visible:ring-slate-300 disabled:cursor-not-allowed disabled:opacity-50"
                    :disabled="!selectedCountry || processing"
                    @click="continueToStore"
                >
                    {{ processing ? 'Saving…' : 'Continue to Simbazu' }}
                </button>
                <p v-if="error" class="text-sm font-medium text-rose-700" role="alert">{{ error }}</p>
            </div>
        </div>
    </main>
</template>

<script setup>
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'

const props = defineProps({
    markets: { type: Array, default: () => [] },
    returnTo: { type: String, default: '/' },
    disabledMarketMessage: { type: String, default: null },
})

const selectedCountry = ref(null)
const processing = ref(false)
const error = ref('')

function continueToStore() {
    if (!selectedCountry.value || processing.value) return

    processing.value = true
    error.value = ''
    router.post(`/market/${selectedCountry.value}`, { return_to: props.returnTo }, {
        preserveScroll: true,
        onError: () => {
            processing.value = false
            error.value = 'We could not save your market. Please try again.'
        },
        onFinish: () => {
            processing.value = false
        },
    })
}
</script>
