<template>
    <StorefrontLayout>
        <div class="space-y-5 pb-24 sm:space-y-8">
            <section class="rounded-[1.8rem] bg-[#111111] px-4 py-5 text-white shadow-[0_20px_48px_rgba(15,23,42,0.16)] sm:px-6">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <p class="text-[0.68rem] font-bold uppercase tracking-[0.24em] text-[#facc15]">{{ t('Bag review') }}</p>
                        <h1 class="mt-2 text-[1.9rem] font-black tracking-[-0.04em] sm:text-[2.2rem]">{{ t('Your cart') }}</h1>
                        <p class="mt-2 max-w-xl text-sm leading-6 text-white/72">{{ t('Review your items, confirm savings, and continue to secure checkout when everything looks right.') }}</p>
                    </div>
                    <Link href="/products" class="inline-flex min-h-11 items-center justify-center rounded-full border border-white/15 bg-white/8 px-4 text-sm font-semibold text-white transition hover:bg-white/12">
                        {{ t('Continue shopping') }}
                    </Link>
                </div>
            </section>

            <div class="flex gap-2 overflow-x-auto pb-1 [-ms-overflow-style:none] [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                <div class="shrink-0 rounded-full bg-[#fff4e8] px-3 py-2 text-[0.7rem] font-bold uppercase tracking-[0.16em] text-[#c55b24]">{{ t(':count items', { count: itemCount }) }}</div>
                <div v-if="savingsTotal > 0" class="shrink-0 rounded-full bg-emerald-50 px-3 py-2 text-[0.7rem] font-bold uppercase tracking-[0.16em] text-emerald-700">{{ t('Saving :amount', { amount: displayPrice(savingsTotal) }) }}</div>
                <div class="shrink-0 rounded-full bg-white px-3 py-2 text-[0.7rem] font-bold uppercase tracking-[0.16em] text-slate-500 ring-1 ring-[#eadfce]">{{ t('Secure checkout') }}</div>
                <div class="shrink-0 rounded-full bg-white px-3 py-2 text-[0.7rem] font-bold uppercase tracking-[0.16em] text-slate-500 ring-1 ring-[#eadfce]">{{ t('Tracked delivery') }}</div>
            </div>

            <!-- Free Shipping Progress Bar -->
            <div v-if="lines.length && subtotal != null && freeShippingThreshold != null" class="rounded-2xl border border-slate-100 bg-white px-4 py-3 shadow-sm">
              <div class="flex items-center justify-between text-xs">
                <span class="font-medium text-slate-700">
                  <template v-if="freeShippingRemaining > 0">
                    {{ t('Add :amount more for free shipping', { amount: displayPrice(freeShippingRemaining) }) }}
                  </template>
                  <template v-else>
                    <span class="flex items-center gap-1.5 text-emerald-700">
                      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5" />
                      </svg>
                      {{ t('You qualify for free shipping!') }}
                    </span>
                  </template>
                </span>
                <span class="font-semibold text-slate-500">{{ displayPrice(subtotal) }}</span>
              </div>
              <div class="mt-2 h-2 w-full overflow-hidden rounded-full bg-slate-100">
                <div
                  class="h-full rounded-full transition-all duration-700 ease-out"
                  :class="freeShippingRemaining <= 0 ? 'bg-emerald-500' : 'bg-slate-900'"
                  :style="{ width: freeShippingPercent + '%' }"
                />
              </div>
              <p class="mt-1 text-end text-[0.55rem] font-semibold uppercase tracking-wider text-slate-400">
                {{ t('Free shipping on orders over :amount', { amount: displayPrice(freeShippingThreshold) }) }}
              </p>
            </div>

            <div class="grid gap-6 lg:grid-cols-[1.6fr,1fr]">
                <div v-if="lines.length" class="space-y-3">
                    <CartLineItem
                        v-for="line in lines"
                        :key="line.id"
                        :line="line"
                        :currency="displayCurrency"
                        :promotions="displayPromotions"
                        @remove="removeLine(line.id)"
                        @update="updateQty"
                    />
                </div>
                <EmptyState
                    v-else
                    :eyebrow="t('Cart')"
                    :title="t('Your cart is waiting')"
                    :message="t('Add a few Simbazu finds and we will hold them here. Prices update automatically before checkout.')"
                >
                    <template #actions>
                        <Link href="/products" class="btn-primary">{{ t('Browse products') }}</Link>
                        <Link href="/orders/track" class="btn-ghost">{{ t('Track existing order') }}</Link>
                    </template>
                </EmptyState>
                <section v-if="!lines.length && recentlyViewed.length" class="mt-6 space-y-3">
                    <h3 class="text-xs font-bold uppercase tracking-[0.18em] text-slate-500">{{ t('Recently Viewed') }}</h3>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                        <CompactProductCard
                            v-for="(product, idx) in recentlyViewed"
                            :key="product.id"
                            :product="product"
                            :currency="currency"
                        />
                    </div>
                </section>

                <aside class="sticky top-28 space-y-4 rounded-[1.8rem] border border-[#eadfce] bg-[#fffaf4] p-5 shadow-[0_18px_40px_rgba(15,23,42,0.06)]">
                    <p v-if="price_unavailable" role="alert" class="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">
                        {{ t('One or more item prices are unavailable for this market. Totals and checkout are unavailable.') }}
                    </p>
                    <p v-else-if="shipping_unavailable" role="alert" class="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">
                        {{ t('A shipping quote is unavailable for this cart. Checkout is unavailable until shipping can be quoted.') }}
                    </p>
                    <div class="space-y-3">
                        <form class="flex flex-col gap-3 sm:flex-row sm:items-center" @submit.prevent="applyCoupon">
                            <input v-model="couponCode" type="text" :placeholder="t('Coupon code')"
                                   class="input-base flex-1"/>
                            <div class="flex gap-2">
                                <button type="submit" class="btn-secondary">{{ t('Apply') }}</button>
                                <button v-if="coupon" type="button" class="btn-ghost text-xs" @click="removeCoupon">
                                    {{ t('Remove') }}
                                </button>
                            </div>
                        </form>
                        <p v-if="coupon" class="text-xs text-slate-600">
                            {{ t('Applied:') }} <span class="font-semibold text-slate-900">{{ coupon.code }}</span>
                            <span v-if="discount"> ({{ displayPrice(discount) }} {{ t('off') }})</span>
                        </p>

                        <!--             Applied Promotions (not just coupon) -->
                        <div v-if="displayPromotions && displayPromotions.length" class="applied-promotions">
                            <div class="text-xs font-semibold text-green-700 mb-1">{{ t('Promotions applied:') }}</div>
                            <ul class="space-y-1">
                                <li v-for="promo in displayPromotions" :key="promo.id" class="text-xs text-slate-700">
                                    <span class="font-semibold">{{ promo.name }}</span>
                                    <span class="ms-1">({{
                                            promo.type === 'flash_sale' ? t('Flash Sale') : promo.type === 'bundle' ? t('Matching set') : t('Auto Discount')
                                        }})</span>
                                    <span class="ms-2" v-if="promo.value_type === 'percentage'">-{{ promo.value }}%</span>
                                    <span class="ms-2" v-else-if="promo.value_type === 'fixed'">-{{
                                            displayPrice(promo.value)
                                        }}</span>
                                    <span v-if="promoCountdown(promo)" class="ms-2 text-[10px] font-semibold text-amber-700">
                                        {{ t('Ends in') }} {{ promoCountdown(promo) }}
                                    </span>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <div v-if="savingsTotal > 0" class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                        <span class="font-semibold">{{ t('You are saving :amount', { amount: displayPrice(savingsTotal) }) }}</span>
                        <span class="ms-1 text-emerald-700">{{ t('with discounts and item deals.') }}</span>
                    </div>

                    <div v-if="qualifiesForGiveaway" class="rounded-2xl border border-amber-200 bg-gradient-to-r from-amber-50 to-yellow-50 px-4 py-3 text-sm">
                        <div class="flex items-center gap-2 font-semibold text-amber-800">
                            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 3l2.3 4.7 5.2.8-3.8 3.7.9 5.2L12 15l-4.6 2.4.9-5.2-3.8-3.7 5.2-.8L12 3z" />
                            </svg>
                            <span>{{ t('Your cart qualifies for the draw!') }}</span>
                        </div>
                        <a :href="'/campaigns/' + qualifiesForGiveaway.slug" class="mt-1 block text-xs text-amber-600 hover:text-amber-500 underline underline-offset-2">
                            {{ t('See details') }}
                        </a>
                    </div>

                    <div v-if="luckyDrawProgress" class="rounded-2xl border border-amber-200 bg-gradient-to-r from-amber-50 to-yellow-50 px-4 py-3 text-sm">
                        <div class="flex items-center justify-between font-semibold text-amber-800">
                            <span class="inline-flex items-center gap-2">
                                <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4a8 8 0 108 8M12 8a4 4 0 104 4M16 8l4-4M20 4v5h-5" />
                                </svg>
                                {{ t('Get closer to') }} {{ luckyDrawProgress.grand_prize }}
                            </span>
                            <span>{{ t('Spend :amount more', { amount: displayPrice(luckyDrawProgress.missing) }) }}</span>
                        </div>
                        <div class="mt-2 h-2.5 w-full overflow-hidden rounded-full bg-amber-100">
                            <div class="h-full rounded-full bg-gradient-to-r from-amber-500 to-amber-400 transition-all duration-700"
                                :style="{ width: luckyDrawProgress.percent + '%' }" />
                        </div>
                    </div>

                    <div class="flex items-center justify-between text-sm">
                        <span>{{ t('Subtotal') }}</span>
                        <span class="font-semibold text-slate-900">{{ displayPrice(subtotal) }}</span>
                    </div>
                    <div class="flex items-center justify-between text-sm text-green-700" v-if="discount > 0">
                        <span>
                            {{ t('Discount') }}
                            <span v-if="discountLabel" class="text-xs text-slate-500">({{ discountLabel }})</span>
                        </span>
                        <span>- {{ displayPrice(discount) }}</span>
                    </div>
                    <div class="flex items-center justify-between text-sm text-slate-600">
                        <span>{{ t('Shipping') }}</span>
                        <span>{{ shipping_unavailable ? t('Shipping quote unavailable') : displayPrice(shipping) }}</span>
                        <!--            <span>{{ t('Shown at checkout') }}</span>-->
                    </div>
                    <div class="flex items-center justify-between text-sm text-slate-600">
                        <span>{{ t('Duties & VAT') }}</span>
                        <span>{{ t('Calculated at checkout') }}</span>
                    </div>
                    <div class="flex items-center justify-between border-t border-slate-200 pt-4 text-base">
                        <span class="font-semibold text-slate-900">{{ t('Estimated total') }}</span>
                        <span class="text-lg font-bold text-slate-900">{{ estimatedTotal == null ? t('Unavailable') : displayPrice(estimatedTotal) }}</span>
                    </div>
                    <p v-if="minimumMessage && !canCheckout" class="text-sm text-rose-600">
                        {{ minimumMessage }}
                    </p>
                    <button
                        :disabled="!canCheckout"
                        class="mt-4 inline-flex min-h-12 w-full items-center justify-center rounded-full bg-[#111111] px-5 text-sm font-bold uppercase tracking-[0.12em] text-white transition hover:bg-[#262626]"
                        :class="{ 'cursor-not-allowed opacity-60': !canCheckout }"
                        @click="goToCheckout"
                    >
                        {{ t('Secure checkout') }}
                    </button>
                    <div class="grid gap-2 text-xs text-slate-600 sm:grid-cols-3">
                        <div class="rounded-xl bg-white px-3 py-2 ring-1 ring-[#eadfce]">
                            <span class="block font-black text-slate-950">{{ t('Step 1') }}</span>
                            <span>{{ t('Address') }}</span>
                        </div>
                        <div class="rounded-xl bg-white px-3 py-2 ring-1 ring-[#eadfce]">
                            <span class="block font-black text-slate-950">{{ t('Step 2') }}</span>
                            <span>{{ t('Payment') }}</span>
                        </div>
                        <div class="rounded-xl bg-white px-3 py-2 ring-1 ring-[#eadfce]">
                            <span class="block font-black text-slate-950">{{ t('Step 3') }}</span>
                            <span>{{ t('Tracking') }}</span>
                        </div>
                    </div>
                    <button
                        v-if="$page.props.market?.id !== 'uae'"
                        :disabled="creatingIntent || !lines.length || !checkout_available"
                        class="inline-flex min-h-12 w-full items-center justify-center rounded-full border border-[#25D366]/30 bg-[#25D366]/10 px-5 text-sm font-bold text-[#128C49] transition hover:bg-[#25D366]/15"
                        :class="{ 'cursor-not-allowed opacity-60': creatingIntent || !lines.length || !checkout_available }"
                        @click="sendCartViaWhatsApp"
                    >
                        {{ creatingIntent ? t('Preparing...') : t('Send cart via WhatsApp') }}
                    </button>
                    <p class="text-xs text-slate-500">
                        {{ deliveryCopy }}
                    </p>
                    <div class="space-y-4 border-t border-slate-200 pt-4">
                        <PaymentBadges :label="t('Accepted payments')" />
                        <TrustBadges compact />
                        <DeliveryTimeline compact />
                    </div>
                </aside>
            </div>
        </div>

        <div v-if="itemCount > 0" class="fixed inset-x-0 bottom-0 z-[120] border-t border-slate-200 bg-white/95 backdrop-blur lg:hidden">
            <div class="container-base pb-[max(0.875rem,env(safe-area-inset-bottom))] pt-3">
                <div class="flex items-center justify-between gap-4 rounded-[1.5rem] border border-[#eadfce] bg-white px-4 py-3 shadow-[0_-14px_40px_rgba(15,23,42,0.12)]">
                    <div class="min-w-0">
                        <p class="text-xs font-semibold uppercase tracking-[0.2em] text-slate-400">{{ t('Cart') }}</p>
                        <p class="text-sm font-semibold text-slate-900">{{ t(':count items', { count: itemCount }) }}</p>
                        <p class="text-lg font-bold text-slate-900">{{ estimatedTotal == null ? t('Unavailable') : displayPrice(estimatedTotal) }}</p>
                    </div>
                    <button
                        :disabled="!canCheckout"
                        class="inline-flex min-h-11 shrink-0 items-center justify-center rounded-full bg-[#111111] px-5 text-sm font-bold uppercase tracking-[0.12em] text-white"
                        :class="{ 'cursor-not-allowed opacity-60': !canCheckout }"
                        @click="goToCheckout"
                    >
                        {{ t('Checkout') }}
                    </button>
                </div>
            </div>
        </div>
    </StorefrontLayout>
</template>

<script setup>
import { useUserPreferences } from '@/composables/useUserPreferences.js'

const { formatCurrency } = useUserPreferences()
function displayPrice(amount) {
    if (amount == null) return t('Unavailable')
    if (displayCurrency.value == null) return t('Choose your shopping market')
    return formatCurrency(Number(amount ?? 0), displayCurrency.value)
}

import { Link, router, usePage } from '@inertiajs/vue3'
import StorefrontLayout from '@/Layouts/StorefrontLayout.vue'
import CartLineItem from '@/Components/CartLineItem.vue'
import CompactProductCard from '@/Components/homepage/CompactProductCard.vue'
import EmptyState from '@/Components/EmptyState.vue'
import TrustBadges from '@/Components/TrustBadges.vue'
import { useMarketDelivery } from '@/composables/useMarketDelivery.js'
import DeliveryTimeline from '@/Components/DeliveryTimeline.vue'
import PaymentBadges from '@/Components/PaymentBadges.vue'
import { ref, computed, onMounted } from 'vue'
import {usePersistentCart} from '@/composables/usePersistentCart.js'
import {useTranslations} from '@/i18n'
import { usePromoNow, formatCountdown } from '@/composables/usePromoCountdown.js'
import { useWhatsAppCheckout } from '@/composables/useWhatsAppCheckout.js'
import { useRecentlyViewed } from '@/composables/useRecentlyViewed.js'
import { useStorefrontAnalytics } from '@/composables/useStorefrontAnalytics.js'

const props = defineProps({
    lines: {type: Array, required: true},
    currency: {type: String, default: 'USD'},
    subtotal: {type: Number, default: 0},
    shipping: {type: Number, default: 0},
    discount: {type: Number, default: 0},
    estimated_total: {type: Number, default: 0},
    item_count: {type: Number, default: 0},
    savings_total: {type: Number, default: 0},
    discount_label: {type: String, default: null},
    coupon: {type: Object, default: null},
    appliedPromotions: {type: Array, default: () => []},
    cartPromotions: {type: Array, default: () => []},
    user: {type: Object, default: null},
    minimum_cart_requirement: {type: Object, default: null},
    free_shipping_threshold: { type: Number, default: 50 },
    price_unavailable: { type: Boolean, default: false },
    price_unavailable_reason: { type: String, default: null },
    shipping_unavailable: { type: Boolean, default: false },
    shipping_unavailable_reason: { type: String, default: null },
    checkout_available: { type: Boolean, default: false },
})

const {t} = useTranslations()
const page = usePage()
const { creatingIntent, startWhatsAppCheckout } = useWhatsAppCheckout({ t })
const { trackBeginCheckout, trackViewCart } = useStorefrontAnalytics()
const now = usePromoNow()
const discountLabel = computed(() => props.discount_label)
const promoCountdown = (promo) => formatCountdown(promo?.end_at, now.value)
const displayPromotions = computed(() =>
    props.appliedPromotions?.length ? props.appliedPromotions : props.cartPromotions
)
const estimatedTotal = computed(() => props.currency == null ? null : props.estimated_total)
const itemCount = computed(() => props.item_count || props.lines.reduce((sum, line) => sum + Number(line.quantity || 0), 0))
const savingsTotal = computed(() => props.savings_total || 0)
const qualifiesForGiveaway = computed(() => {
  if (props.subtotal == null) return null
  const campaign = page.props.luckyDraw || null
  if (!campaign || !campaign.accepting_entries) return null
  const thresholdRaw = campaign.min_order_amount_usd ?? campaign.min_order_amount
  const threshold = Number(thresholdRaw || 0)
  if (threshold <= 0 || Number(props.subtotal) < threshold) return null
  return campaign
})
const luckyDrawProgress = computed(() => {
  if (props.subtotal == null) return null
  const campaign = page.props.luckyDraw || null
  if (!campaign || !campaign.accepting_entries) return null
  const thresholdRaw = campaign.min_order_amount_usd ?? campaign.min_order_amount
  const threshold = Number(thresholdRaw || 0)
  const subtotal = Number(props.subtotal)
  if (threshold <= 0 || subtotal >= threshold) return null
  return {
    ...campaign,
    missing: threshold - subtotal,
    percent: Math.min(100, Math.round((subtotal / threshold) * 100)),
  }
})
const displayCurrency = computed(() => page.props.market?.id ? props.currency : null)

const couponCode = ref('')

const {cart, removeLine: removeLineLocal, updateLine: updateLineLocal} = usePersistentCart()

const isLoggedIn = computed(() => !!props.user)

const cartAnalyticsPayload = computed(() => ({
    lines: props.lines,
    currency: props.currency,
    subtotal: props.subtotal,
    total: estimatedTotal.value,
}))

const removeLine = (id) => {
    // if (isLoggedIn.value) {
    router.delete(`/cart/${id}`, {
        preserveScroll: true,
    })
    // } else {
    //   removeLineLocal(id)
    // }
}

const updateQty = (id, quantity) => {
    // if (isLoggedIn.value) {
    router.patch(
        `/cart/${id}`,
        {quantity},
        {preserveScroll: true}
    )

    // } else {
    //     updateLineLocal(id, quantity)
    // }
}

const sendCartViaWhatsApp = async () => {
    if (!props.checkout_available) return

    await startWhatsAppCheckout({
        mode: 'cart',
        channel: 'web',
    })
}

const goToCheckout = () => {
    trackBeginCheckout(cartAnalyticsPayload.value)
    router.visit('/checkout')
}

const applyCoupon = () => {
    router.post(
        '/cart/coupon',
        {code: couponCode.value},
        {preserveScroll: true}
    )
}

const removeCoupon = () => {
    router.delete('/cart/coupon', {preserveScroll: true})
}

const minimumRequirement = computed(() => props.minimum_cart_requirement)
const minimumMessage = computed(() => {
    if (!minimumRequirement.value) {
        return null
    }
    if (minimumRequirement.value.message) {
        return minimumRequirement.value.message
    }
    if (minimumRequirement.value.threshold) {
        return t('Add at least {amount} after discounts to continue.', {
            amount: displayPrice(minimumRequirement.value.threshold),
        })
    }
    return null
})
const canCheckout = computed(() => props.checkout_available && (!minimumRequirement.value || minimumRequirement.value.passes) && props.lines.length > 0)

const freeShippingThreshold = computed(() => props.free_shipping_threshold)
const marketDelivery = useMarketDelivery()
const deliveryCopy = computed(() => marketDelivery.usesMarketCopy.value
    ? (marketDelivery.deliveryWindow.value
        ? t('Delivery to :region in :window. Fees are shown before checkout.', { region: marketDelivery.region.value, window: marketDelivery.deliveryWindow.value })
        : t('Delivery details for :region are shown before checkout.', { region: marketDelivery.region.value }))
    : page.props.market?.id === 'ci'
        ? t("Delivery to Cote d'Ivoire includes clear customs notes and tracking updates after fulfillment.")
        : t('Choose your market to see local delivery details.'))
const freeShippingRemaining = computed(() => props.subtotal == null || freeShippingThreshold.value == null ? 0 : Math.max(0, freeShippingThreshold.value - props.subtotal))
const freeShippingPercent = computed(() => props.subtotal == null || !freeShippingThreshold.value ? 0 : Math.min(100, (props.subtotal / freeShippingThreshold.value) * 100))

const { recentlyViewed } = useRecentlyViewed()

onMounted(() => {
    trackViewCart(cartAnalyticsPayload.value)
})
</script>
