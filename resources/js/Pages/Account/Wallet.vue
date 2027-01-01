<template>
  <StorefrontLayout>
    <div class="space-y-5 pb-10 sm:space-y-8">
      <PageHeader :title="t('Wallet')" :text="t('Your gift cards and coupons.')" back-href="/account" :back-label="t('Account')" />

      <section class="grid gap-6 lg:grid-cols-2">
        <div class="rounded-xl border border-line bg-white p-5 sm:p-6">
          <div>
            <h2 class="text-lg font-semibold text-slate-900">{{ t('Gift cards') }}</h2>
            <p class="text-sm text-slate-500">{{ t('Redeem and track your balances.') }}</p>
          </div>

          <div v-if="giftCards.length" class="space-y-3">
            <div v-for="card in giftCards" :key="card.id" class="rounded-xl border border-line bg-surface p-4 text-sm">
              <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="space-y-1">
                  <p class="text-xs font-bold text-slate-400">{{ t('Gift card') }}</p>
                  <p class="font-semibold text-slate-900">{{ card.code }}</p>
                  <p class="text-base font-bold tracking-tight text-slate-900">{{ displayCardBalance(card) }}</p>
                  <p class="text-slate-500">{{ t('Status') }}: {{ card.status }}</p>
                </div>
                <span class="rounded-lg bg-ink px-3 py-1 text-xs font-bold text-white">{{ t('Stored value') }}</span>
              </div>
              <p v-if="card.expires_at" class="mt-2 text-xs text-slate-400">
                {{ t('Expires') }} {{ formatDate(card.expires_at) }}
              </p>
            </div>
          </div>
          <EmptyState
            v-else
            variant="compact"
            :eyebrow="t('Gift cards')"
            :title="t('No gift cards yet')"
            :message="t('Redeem a gift card to see your balance here.')"
          />

          <form class="space-y-3 rounded-xl border border-dashed border-line bg-surface p-4" @submit.prevent="redeemGiftCard">
            <input v-model.trim="giftCardForm.code" type="text" :placeholder="t('Gift card code')" class="input-base" />
            <button type="submit" class="inline-flex min-h-12 w-full items-center justify-center rounded-lg bg-ink px-5 text-sm font-bold text-white transition hover:bg-ink" :disabled="giftCardForm.processing">
              {{ giftCardForm.processing ? t('Redeeming...') : t('Redeem gift card') }}
            </button>
          </form>
        </div>

        <div class="rounded-xl border border-line bg-surface p-5 sm:p-6">
          <div>
            <h2 class="text-lg font-semibold text-slate-900">{{ t('Coupons') }}</h2>
            <p class="text-sm text-slate-500">{{ t('Save coupons to use at checkout.') }}</p>
          </div>

          <div v-if="savedCoupons.length" class="space-y-3">
            <div v-for="coupon in savedCoupons" :key="coupon.id" class="rounded-xl border border-line bg-white p-4 text-sm">
              <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <p class="text-xs font-bold text-slate-400">{{ t('Saved coupon') }}</p>
                  <p class="mt-1 font-semibold text-slate-900">{{ coupon.coupon?.code }}</p>
                  <p class="text-slate-500">{{ coupon.coupon?.description || t('Saved coupon') }}</p>
                  <p class="text-slate-500">
                    {{ formatCoupon(coupon.coupon) }}
                  </p>
                </div>
                <button type="button" class="btn-ghost text-xs" @click="removeCoupon(coupon.id)">{{ t('Remove') }}</button>
              </div>
            </div>
          </div>
          <EmptyState
            v-else
            variant="compact"
            :eyebrow="t('Coupons')"
            :title="t('No saved coupons yet')"
            :message="t('Save a coupon to apply it quickly at checkout.')"
          />

          <div v-if="availableCoupons.length" class="space-y-2">
            <p class="text-xs font-semibold text-slate-400">{{ t('Available') }}</p>
            <div v-for="coupon in availableCoupons" :key="coupon.id" class="rounded-xl border border-line bg-surface p-4 text-sm">
              <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                  <p class="font-semibold text-slate-900">{{ coupon.code }}</p>
                  <p class="text-slate-500">{{ coupon.description || '' }}</p>
                  <p class="text-slate-500">{{ formatCoupon(coupon) }}</p>
                </div>
                <span class="rounded-lg bg-ink px-3 py-1 text-xs font-bold text-white">{{ t('Available now') }}</span>
              </div>
            </div>
          </div>

          <form class="space-y-3 rounded-xl border border-dashed border-line bg-white p-4" @submit.prevent="saveCoupon">
            <input v-model.trim="couponForm.code" type="text" :placeholder="t('Coupon code')" class="input-base" />
            <button type="submit" class="inline-flex min-h-12 w-full items-center justify-center rounded-lg bg-accent px-5 text-sm font-bold text-ink transition hover:bg-accent" :disabled="couponForm.processing">
              {{ couponForm.processing ? t('Saving...') : t('Save coupon') }}
            </button>
          </form>
        </div>
      </section>
    </div>
  </StorefrontLayout>
</template>

<script setup>
import PageHeader from '@/Components/PageHeader.vue'
import { useUserPreferences } from '@/composables/useUserPreferences.js'
import { useTranslations } from '@/i18n'

const { formatCurrency } = useUserPreferences()
const { t } = useTranslations()
function displayCardBalance(card) {
  return formatCurrency(Number(card.balance ?? 0), card.currency || 'USD')
}
import { Link, router, useForm } from '@inertiajs/vue3'
import StorefrontLayout from '@/Layouts/StorefrontLayout.vue'
import EmptyState from '@/Components/EmptyState.vue'

const props = defineProps({
  giftCards: { type: Array, default: () => [] },
  savedCoupons: { type: Array, default: () => [] },
  availableCoupons: { type: Array, default: () => [] },
})

const giftCardForm = useForm({
  code: '',
})

const couponForm = useForm({
  code: '',
})

const redeemGiftCard = () => {
  giftCardForm.post('/account/gift-cards/redeem', {
    preserveScroll: true,
    onSuccess: () => giftCardForm.reset(),
  })
}

const saveCoupon = () => {
  couponForm.post('/account/coupons/save', {
    preserveScroll: true,
    onSuccess: () => couponForm.reset(),
  })
}

const removeCoupon = (id) => {
  router.delete(`/account/coupons/${id}`, { preserveScroll: true })
}

const formatDate = (value) => {
  if (! value) {
    return '-'
  }
  return new Date(value).toLocaleDateString()
}

const formatCoupon = (coupon) => {
  if (! coupon) {
    return ''
  }
  if (coupon.type === 'fixed') {
    if (coupon.display_amount == null || coupon.display_currency == null) return t('Choose market to view offer')
    return t('Save :amount', { amount: formatCurrency(Number(coupon.display_amount), coupon.display_currency) })
  }
  return t('Save :amount', { amount: `${Number(coupon.amount).toFixed(0)}%` })
}
</script>
