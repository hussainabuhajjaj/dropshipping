<template>
    <StorefrontLayout>
        <div class="space-y-5 sm:space-y-8">
            <PageHeader :title="t('Payment methods')" :text="t('Cards you saved for faster checkout.')" back-href="/account" :back-label="t('Account')" />

            <section class="grid gap-6 lg:grid-cols-2">
                <div class="rounded-xl border border-line bg-white p-6">
                    <div>
                        <h2 class="text-lg font-semibold text-slate-900">{{ t('Saved methods') }}</h2>
                        <p class="text-sm text-slate-500">{{ t('Default method is listed first.') }}</p>
                    </div>

                    <div v-if="paymentMethods.length" class="space-y-3">
                        <div v-for="method in paymentMethods" :key="method.id"
                             class="rounded-xl border border-slate-100 p-4 text-sm">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div>
                                    <p class="font-semibold text-slate-900">
                                        {{ method.nickname || method.provider }}
                                        <span v-if="method.is_default"
                                              class="ms-2 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600">{{ t('Default') }}</span>
                                    </p>
                                    <p class="text-slate-500">
                                        {{ method.brand || t('Card') }} <span v-if="method.last4">**** {{
                                            method.last4
                                        }}</span>
                                    </p>
                                    <p v-if="method.exp_month && method.exp_year" class="text-slate-500">
                                        {{ t('Expires') }} {{ method.exp_month }}/{{ method.exp_year }}
                                    </p>
                                </div>
                                <button type="button" class="btn-ghost text-xs" @click="removePaymentMethod(method.id)">
                                    {{ t('Remove') }}
                                </button>
                            </div>
                        </div>
                    </div>
                    <EmptyState
                        v-else
                        variant="compact"
                        :eyebrow="t('Payments')"
                        :title="t('No payment methods yet')"
                        :message="t('Save your preferred method for faster checkout.')"
                    />
                </div>

                <div class="rounded-xl border border-line bg-surface p-6">
                    <div>
                        <h2 class="text-lg font-semibold text-slate-900">{{ t('Add payment method') }}</h2>
                        <p class="text-sm text-slate-500">{{ t('New method can be set as default.') }}</p>
                    </div>
                    <form @submit.prevent="addPaymentMethod" class="grid gap-3">
                        <div class="flex flex-col">
                            <label class="text-xs text-slate-600 mb-1">{{ t('Card Number') }}</label>
                            <input
                                type="text"
                                v-model="newCard.number"
                                @input="formatCardNumber"
                                placeholder="1234 5678 9012 3456"
                                maxlength="19"
                                class="w-full px-3 py-2 border border-slate-200 rounded-lg text-sm focus:border-accent focus:outline-none"
                            >
                        </div>

                        <!-- Expiry and CVV -->
                        <div class="grid grid-cols-2 gap-3">
                            <div class="flex flex-col">
                                <label class="text-xs text-slate-600 mb-1">{{ t('Expiry Date') }}</label>
                                <input
                                    type="text"
                                    v-model="newCard.expiry"
                                    @input="formatExpiry"
                                    placeholder="MM/YY"
                                    maxlength="5"
                                    class="w-full px-3 py-2 border border-slate-200 rounded-lg text-sm focus:border-accent focus:outline-none"
                                >
                            </div>
                            <div class="flex flex-col">
                                <label class="text-xs text-slate-600 mb-1">{{ t('CVV') }}</label>
                                <input
                                    type="password"
                                    v-model="newCard.cvv"
                                    placeholder="123"
                                    maxlength="4"
                                    class="w-full px-3 py-2 border border-slate-200 rounded-lg text-sm focus:border-accent focus:outline-none"
                                >
                            </div>
                        </div>

                        <!-- Cardholder Name -->
                        <div class="flex flex-col">
                            <label class="text-xs text-slate-600 mb-1">{{ t('Cardholder Name') }}</label>
                            <input
                                type="text"
                                v-model="newCard.holderName"
                                :placeholder="t('John Doe')"
                                class="w-full px-3 py-2 border border-slate-200 rounded-lg text-sm focus:border-accent focus:outline-none"
                            >
                        </div>
                        <button type="submit" class="btn-primary w-full" :disabled="paymentForm.processing">
                            {{ paymentForm.processing ? t('Saving...') : t('Save method') }}
                        </button>
                    </form>
                    <!--          <form class="grid gap-3 sm:grid-cols-2" @submit.prevent="addPaymentMethod">-->
                    <!--&lt;!&ndash;            <input v-model="paymentForm.provider" type="text" :placeholder="t('Provider (e.g. card, momo)')" class="input-base" />&ndash;&gt;-->
                    <!--&lt;!&ndash;            <input v-model="paymentForm.brand" type="text" :placeholder="t('Brand')" class="input-base" />&ndash;&gt;-->
                    <!--            <input v-model="paymentForm.card_number" type="text" :placeholder="t('Card Number')" class="input-base" />-->
                    <!--            <input v-model="paymentForm.nickname" type="text" :placeholder="t('Nickname')" class="input-base" />-->
                    <!--            <input v-model="paymentForm.exp_month" type="number" min="1" max="12" :placeholder="t('Exp month')" class="input-base" />-->
                    <!--            <input v-model="paymentForm.exp_year" type="number" min="2024" max="2100" :placeholder="t('Exp year')" class="input-base" />-->
                    <!--            <label class="flex items-center gap-2 text-xs text-slate-600 sm:col-span-2">-->
                    <!--              <input v-model="paymentForm.is_default" type="checkbox" class="rounded border-slate-300" />-->
                    <!--              Set as default-->
                    <!--            </label>-->
                    <!--            <div class="sm:col-span-2">-->
                    <!--              <button type="submit" class="btn-primary w-full" :disabled="paymentForm.processing">-->
                    <!--                {{ paymentForm.processing ? t('Saving...') : t('Save method') }}-->
                    <!--              </button>-->
                    <!--            </div>-->
                    <!--          </form>-->
                </div>
            </section>
        </div>
    </StorefrontLayout>
</template>

<script setup>
import PageHeader from '@/Components/PageHeader.vue'
import { useTranslations } from '@/i18n'

const { t } = useTranslations()
import {Link, router, useForm} from '@inertiajs/vue3'
import StorefrontLayout from '@/Layouts/StorefrontLayout.vue'
import EmptyState from '@/Components/EmptyState.vue'
import {ref} from "vue";

const props = defineProps({
    paymentMethods: {type: Array, default: () => []},
})

const paymentForm = useForm({
    provider: '',
    brand: '',
    last4: '',
    exp_month: '',
    exp_year: '',
    nickname: '',
    is_default: false,
})

const newCard = useForm({
    number: '',
    expiry: '',
    cvv: '',
    holderName: '',
    is_default: false,
})


const addPaymentMethod = () => {
    newCard.post('/account/payment-methods', {
        preserveScroll: true,
        onSuccess: () => paymentForm.reset(),
    })
}
const formatExpiry = (e) => {
    let value = e.target.value.replace(/\D/g, '')
    if (value.length >= 2) {
        value = value.slice(0, 2) + '/' + value.slice(2, 4)
    }
    newCard.expiry = value
}
const formatCardNumber = (e) => {
    let value = e.target.value.replace(/\D/g, '')
    let formatted = ''
    for (let i = 0; i < value.length; i++) {
        if (i > 0 && i % 4 === 0) formatted += ' '
        formatted += value[i]
    }
    newCard.number = formatted
}
const removePaymentMethod = (id) => {
    router.delete(`/account/payment-methods/${id}`, {preserveScroll: true})
}
</script>
