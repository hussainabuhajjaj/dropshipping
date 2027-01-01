<template>
    <StorefrontLayout>
        <div class="max-w-7xl mx-auto">
            <div class="flex justify-between items-center mb-8">
                <h1 class="text-3xl font-bold leading-tight tracking-tight text-ink sm:text-4xl">{{ t('Payment') }}</h1>
            </div>

            <FreeShippingBar
                v-if="checkoutReady && displayCurrency === 'XOF'"
                :threshold="freeShippingThreshold"
                :subtotal="displayedSummary?.subtotal || 0"
                :currency="displayCurrency"
            />

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                <div class="lg:col-span-2 space-y-6">
                    <OrderSummary
                        v-if="checkoutReady"
                        :type="type"
                        :items="items"
                        :shipping="checkoutQuote ? checkoutQuote.shipping_total : displayAmount(20)"
                        :tax="checkoutQuote ? checkoutQuote.tax_total : displayAmount(6.01)"
                        :discount="checkoutQuote ? checkoutQuote.discount_total : displayAmount(discount)"
                        :discount-label="discountLabel"
                        tax-label="VAT"
                        :currency="displayCurrency"
                    />
                    <p v-else-if="isUaeDestination" class="rounded-lg border border-slate-200 bg-white p-4 text-sm text-slate-600">
                        {{ quoteLoading ? t('Getting an address-specific shipping quote...') : (quoteError || t('An AED checkout quote is required before payment.')) }}
                    </p>
                    <p v-else-if="!displayCurrency" class="rounded-lg border border-slate-200 bg-white p-4 text-sm text-slate-600">
                        {{ t('Choose a supported shipping country to see the correct currency and checkout options.') }}
                    </p>

                    <div v-if="displayCurrency === 'XOF' && displayPromotions.length" class="rounded-lg border border-amber-100 bg-surface px-3 py-2 text-xs text-slate-700">
                        <div class="mb-1 font-semibold text-ink">{{ t('Promotions applied:') }}</div>
                        <ul class="space-y-1">
                            <li v-for="promo in displayPromotions" :key="promo.id">
                                <span class="font-semibold">{{ promo.name }}</span>
                                <span class="ms-1">({{ promo.type === 'flash_sale' ? t('Flash Sale') : t('Auto Discount') }})</span>
                                <span class="ms-2" v-if="promo.value_type === 'percentage'">-{{ promo.value }}%</span>
                                <span class="ms-2" v-else-if="promo.value_type === 'fixed'">-{{ displayAmount(Number(promo.value ?? 0)) }}</span>
                                <span v-if="promoCountdown(promo)" class="ms-2 text-xs font-semibold text-ink">
                                    {{ t('Ends in') }} {{ promoCountdown(promo) }}
                                </span>
                            </li>
                        </ul>
                    </div>

                    <Address
                        v-if="type === 'cart'"
                        :user="customer"
                        :defaultAddress="defaultAddress"
                        :userAddresses="userAddresses"
                        :market-options="page.props.market?.options || []"
                        :initial-country="initialCountry"
                        @change-address="changeAddress"
                        @address-selected="changeAddress"
                    />

                    <div class="rounded-xl border border-line bg-white p-4">
                        <h3 class="text-sm font-semibold text-slate-900">{{ t('Voucher / Gift card') }}</h3>
                        <div v-if="!giftCard && !couponApplied" class="mt-3">
                            <div class="flex gap-2">
                                <input v-model="voucherCode" type="text" :placeholder="t('Promo code or gift card')" class="min-w-0 flex-1 rounded-lg border border-slate-200 px-3 py-2 text-sm" />
                                <button type="button" @click="applyVoucher" :disabled="voucherApplying || !voucherCode.trim()" class="shrink-0 rounded-lg bg-accent px-4 py-2 text-sm font-semibold text-ink transition hover:bg-accent disabled:opacity-50">
                                    {{ voucherApplying ? t('Vérification...') : t('Apply') }}
                                </button>
                            </div>
                            <p v-if="voucherError" class="mt-1 text-xs text-rose-600">{{ voucherError }}</p>
                            <p v-if="voucherSuccess" class="mt-1 text-xs text-emerald-600">{{ voucherSuccess }}</p>
                        </div>
                        <div v-if="giftCard" class="mt-3 flex items-center justify-between text-sm">
                            <span class="text-purple-700 font-medium">{{ t('Gift card') }}: {{ giftCard.code }}</span>
                            <button type="button" @click="removeGiftCard" :disabled="giftCardRemoving" class="text-xs text-rose-600 hover:text-rose-700 underline disabled:opacity-50">
                                {{ giftCardRemoving ? '...' : t('Remove') }}
                            </button>
                        </div>
                        <div v-if="couponApplied" class="mt-3 flex items-center justify-between text-sm">
                            <span class="text-green-700 font-medium">{{ t('Coupon code') }}: {{ couponCode }}</span>
                        </div>
                    </div>

                    <PaymentMethods
                        v-if="displayCurrency"
                        :amount="checkoutReady ? final_total : 0"
                        :formatted-amount="checkoutReady ? displayAmount(final_total) : t('Waiting for a valid checkout quote')"
                        :currency="displayCurrency"
                        :provider="paymentProvider"
                        :initial-method="selectedMethod"
                        :is_processing="isProcessing"
                        :disabled="!checkoutReady"
                        @method-change="handleMethodChange"
                        @pay-cards="startCheckout"
                    >
                        <template #mobile-money-details>
                            <div v-if="paymentProvider === 'paystack'" class="mb-3">
                                <p class="text-sm font-semibold text-slate-900">{{ t('Payment details') }}</p>
                                <p class="mt-1 text-sm text-slate-500">
                                    {{ t('You will be redirected to Paystack to choose your provider and enter your mobile money number securely.') }}
                                </p>
                            </div>
                        </template>
                    </PaymentMethods>
                    <p v-if="quoteLoading" class="text-sm text-slate-500">{{ t('Updating UAE shipping quote...') }}</p>
                    <p v-if="quoteError" class="text-sm text-rose-600">{{ quoteError }}</p>
                </div>

                <div class="lg:col-span-1 space-y-6">
                    <PaymentSummary
                        v-if="checkoutReady"
                        :summary-data="displayedSummary"
                        :currency="displayCurrency"
                        :item-count="totalItems"
                        :estimated-delivery="estimatedDelivery"
                        :selected-method="selectedMethod"
                        :method-name="selectedMethodName"
                    />
                    <CheckoutTrustBadges />
                </div>
            </div>
        </div>
    </StorefrontLayout>
</template>

<script setup>
import {computed, onMounted, ref} from 'vue'
import {router, usePage} from '@inertiajs/vue3'
import axios from 'axios'
import {useTranslations} from '@/i18n'
import { useMarketDelivery } from '@/composables/useMarketDelivery.js'
import {usePromoNow, formatCountdown} from '@/composables/usePromoCountdown.js'
import StorefrontLayout from '@/Layouts/StorefrontLayout.vue'
import OrderSummary from '@/Components/payment/OrderSummary.vue'
import PaymentMethods from '@/Components/payment/PaymentMethods.vue'
import PaymentSummary from '@/Components/payment/PaymentSummary.vue'
import Address from '@/Components/payment/Address.vue'
import FreeShippingBar from '@/Components/FreeShippingBar.vue'
import CheckoutTrustBadges from '@/Components/CheckoutTrustBadges.vue'
import {toastAlert} from '@/utils/toast.js'
import {useStorefrontAnalytics} from '@/composables/useStorefrontAnalytics.js'

const page = usePage()
const paystackConfig = window.paystackConfig || {}
const {t} = useTranslations()
const marketDelivery = useMarketDelivery()
const {trackAddPaymentInfo, trackBeginCheckout} = useStorefrontAnalytics()

const now = usePromoNow()
const promoCountdown = (promo) => formatCountdown(promo?.end_at, now.value)

const type = page.props.type
const summery = page.props.summery
const giftCard = page.props.gift_card || null
const giftCardDeduction = Number(page.props.gift_card_deduction || 0)
const freeShippingThreshold = Number(page.props.free_shipping_threshold || 0)
const customer = page.props.customer
const defaultAddress = page.props.defaultAddress
const userAddresses = page.props.addresses || []
const initialCountry = page.props.initialCountry === undefined ? 'CI' : page.props.initialCountry
const checkoutQuote = ref(null)
const quoteError = ref('')
const quoteLoading = ref(false)
const quoteRequired = ref(false)
let quoteRequest = 0
let quoteTimer = null
const items = computed(() => {
    const sourceItems = page.props.items || []
    if (!checkoutQuote.value) return sourceItems
    const prices = new Map((checkoutQuote.value.lines || []).map(line => [Number(line.cart_item_id), line]))
    return sourceItems.map(item => {
        const line = prices.get(Number(item.id))
        return line ? {...item, price: Number(line.unit_price), currency: line.currency} : item
    })
})

const discount = computed(() => displayedSummary.value?.discount || 0)
const discountLabel = computed(() => summery?.discount_label || '')
const displayPromotions = computed(() => summery?.appliedPromotions?.length ? summery.appliedPromotions : [])
const isUaeDestination = computed(() => String(address.value?.country || '').toUpperCase() === 'AE')
const displayCurrency = computed(() => checkoutQuote.value?.currency || (isUaeDestination.value ? 'AED' : (String(address.value?.country || '').toUpperCase() === 'CI' ? 'XOF' : null)))
const paymentProvider = computed(() => displayCurrency.value === 'AED' ? 'stripe' : (displayCurrency.value === 'XOF' ? 'paystack' : null))
const displayedSummary = computed(() => {
    if (!checkoutQuote.value) return summery
    return {
        ...summery,
        subtotal: checkoutQuote.value.subtotal,
        shipping: checkoutQuote.value.shipping_total,
        discount: checkoutQuote.value.discount_total,
        coupon: Number(checkoutQuote.value.discount_total) > 0 ? checkoutQuote.value.coupon_code : null,
        tax_total: checkoutQuote.value.tax_total,
        total: checkoutQuote.value.grand_total,
        currency: checkoutQuote.value.currency,
        gift_card: Number(checkoutQuote.value.gift_card_deduction || 0) > 0
            ? {amount: checkoutQuote.value.gift_card_deduction, label: 'Gift card'}
            : null,
    }
})
const final_total = computed(() => Number(checkoutQuote.value?.grand_total ?? page.props.final_total ?? 0))
const checkoutReady = computed(() => Boolean(displayCurrency.value)
    && (!isUaeDestination.value && !quoteRequired.value
        || Boolean(checkoutQuote.value && !quoteError.value && !quoteLoading.value)))
const totalItems = computed(() => items.value.reduce((sum, item) => sum + Number(item.quantity || 0), 0))
const mobileMoneyProviders = computed(() => paystackConfig.paystackMobileMoney?.XOF || ['orange', 'wave', 'mtn'])
const paymentAnalyticsPayload = computed(() => ({
    items: items.value,
    currency: displayCurrency.value,
    total: final_total.value,
    subtotal: Number(displayedSummary.value?.subtotal ?? summery?.raw?.subtotal ?? 0),
}))

const couponApplied = computed(() => discount.value > 0)
const couponCode = computed(() => summery?.coupon?.code || '')

const voucherCode = ref('')
const voucherApplying = ref(false)
const voucherError = ref('')
const voucherSuccess = ref('')
const giftCardRemoving = ref(false)

const applyVoucher = () => {
    if (!voucherCode.value.trim()) return
    voucherApplying.value = true
    voucherError.value = ''
    voucherSuccess.value = ''

    router.post('/checkout/apply-gift-card', { code: voucherCode.value.trim() }, {
        preserveScroll: true,
        onSuccess: () => {
            voucherApplying.value = false
            voucherCode.value = ''
        },
        onError: (errors) => {
            if (errors.gift_card) {
                router.post(route('cart.coupon.apply'), { code: voucherCode.value.trim() }, {
                    preserveScroll: true,
                    onSuccess: () => {
                        voucherApplying.value = false
                        voucherCode.value = ''
                        voucherSuccess.value = 'Code promo appliqué !'
                    },
                    onError: (couponErrors) => {
                        voucherError.value = couponErrors?.code || 'Code invalide.'
                        voucherApplying.value = false
                    },
                })
            } else {
                voucherError.value = errors.gift_card || 'Code invalide.'
                voucherApplying.value = false
            }
        },
    })
}

const removeGiftCard = () => {
    giftCardRemoving.value = true
    router.post('/checkout/remove-gift-card', {}, {
        preserveScroll: true,
        onSuccess: () => { giftCardRemoving.value = false },
        onError: () => { giftCardRemoving.value = false },
    })
}

const selectedMethod = ref(String(defaultAddress?.country || initialCountry || '').toUpperCase() === 'AE' ? 'card' : (mobileMoneyProviders.value.length ? 'mobile_money' : 'card'))
const selectedMethodName = ref('')
const estimatedDelivery = computed(() => marketDelivery.usesMarketCopy.value
    ? (marketDelivery.deliveryWindow.value || t('Confirmed at checkout'))
    : '7-21 business days')
const address = ref(buildInitialAddress())
const isProcessing = ref(false)

const displayAmount = (amount) => {
    // Each currency brings its own decimals: two for AED, none for XOF.
    return new Intl.NumberFormat(displayCurrency.value === 'XOF' ? 'fr-FR' : 'en-US', {
        style: 'currency',
        currency: displayCurrency.value,
    }).format(Number(amount || 0))
}

function buildInitialAddress() {
    return {
        address_id: defaultAddress?.id || null,
        email: customer?.email || '',
        phone: defaultAddress?.phone || customer?.phone || '',
        first_name: defaultAddress?.name?.split(' ')?.[0] || customer?.name?.split(' ')?.[0] || '',
        last_name: defaultAddress?.name?.split(' ')?.slice(1).join(' ') || customer?.name?.split(' ')?.slice(1).join(' ') || '',
        line1: defaultAddress?.line1 || '',
        line2: defaultAddress?.line2 || '',
        city: defaultAddress?.city || '',
        state: defaultAddress?.state || '',
        postal_code: defaultAddress?.postal_code || '',
        country: defaultAddress?.country || initialCountry || null,
        delivery_notes: '',
    }
}

function csrfHeaders() {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
    const xsrfToken = document.cookie
        .split('; ')
        .find((cookie) => cookie.startsWith('XSRF-TOKEN='))
        ?.split('=')[1]

    return {
        ...(token ? {'X-CSRF-TOKEN': token} : {}),
        ...(xsrfToken ? {'X-XSRF-TOKEN': decodeURIComponent(xsrfToken)} : {}),
    }
}

function handleMethodChange(method) {
    selectedMethod.value = method
    selectedMethodName.value = method === 'mobile_money' ? 'Mobile Money' : 'Card'
}

function hasValidAddress() {
    if (address.value?.address_id) {
        return true
    }

    return Boolean(
        address.value?.first_name &&
        address.value?.phone &&
        address.value?.line1 &&
        address.value?.city &&
        address.value?.country
    )
}

async function startCheckout(method) {
    if (!checkoutReady.value) {
        toastAlert('error', quoteError.value || 'Please wait for a valid shipping quote before payment.')
        return
    }
    if (!address.value?.email) {
        toastAlert('error', 'Email is required')
        return
    }

    if (!hasValidAddress()) {
        toastAlert('error', 'Please select or enter a valid shipping address before payment')
        return
    }

    isProcessing.value = true
    trackAddPaymentInfo(paymentAnalyticsPayload.value, {paymentType: method})

    try {
        const response = await axios.post('/paystack/initialize', {
            payment_method: method,
            address_id: address.value.address_id || null,
            email: address.value.email,
            phone: address.value.phone,
            first_name: address.value.first_name,
            last_name: address.value.last_name,
            line1: address.value.line1,
            line2: address.value.line2,
            city: address.value.city,
            state: address.value.state,
            postal_code: address.value.postal_code,
            country: address.value.country,
            delivery_notes: address.value.delivery_notes,
        }, {
            headers: csrfHeaders(),
        })

        const data = response.data?.data || {}
        const authUrl = data.authorization_url || data.redirect || ''
        const isValidProviderUrl = paymentProvider.value === 'stripe'
            ? /^https:\/\/checkout\.stripe\.com\//.test(authUrl)
            : /^https:\/\/checkout\.paystack\.(co|com)\//.test(authUrl)

        if (!isValidProviderUrl) {
            throw new Error(response.data?.message || 'The payment provider did not return a valid checkout URL.')
        }

        window.location.href = authUrl
    } catch (error) {
        toastAlert('error', error?.response?.data?.message || error?.message || 'Payment failed')
        // The server may have removed a used code, so show the total it will charge next.
        if (error?.response?.status === 422 && isUaeDestination.value) refreshCheckoutQuote()
    } finally {
        isProcessing.value = false
    }
}

function changeAddress(payload) {
    if (!payload) {
        return
    }

    const value = payload?.value ?? payload
    const resolvedAddressId = value.address_id || value.id || null
    const newPhone = value.phone || customer?.phone || address.value?.phone || ''
    const previousCountry = String(address.value?.country || '').toUpperCase()
    const previousDestination = destinationKey()

    address.value = {
        ...address.value,
        ...value,
        address_id: resolvedAddressId,
        phone: newPhone,
    }

    const nextCountry = String(address.value?.country || '').toUpperCase()
    if (nextCountry !== previousCountry) quoteRequired.value = true
    if (!isUaeDestination.value && !quoteRequired.value) return
    // Typing a name or phone does not change the delivery price, and quotes are rate limited.
    if (destinationKey() === previousDestination && (checkoutQuote.value || quoteLoading.value)) return
    quoteRequest++ // Drop any answer still on its way for the previous address.
    quoteLoading.value = true
    clearTimeout(quoteTimer)
    quoteTimer = setTimeout(refreshCheckoutQuote, 600)
}

function destinationKey() {
    const {address_id, country, state, city, postal_code} = address.value || {}
    return JSON.stringify([address_id, country, state, city, postal_code])
}

async function refreshCheckoutQuote() {
    if (!['AE', 'CI'].includes(String(address.value?.country || '').toUpperCase())) {
        quoteRequest++
        checkoutQuote.value = null
        quoteError.value = ''
        quoteLoading.value = false
        return
    }

    const requestId = ++quoteRequest
    checkoutQuote.value = null
    quoteError.value = ''
    quoteLoading.value = true

    try {
        const destination = address.value.address_id
            ? {address_id: address.value.address_id}
            : {
                country: address.value.country,
                state: address.value.state,
                city: address.value.city,
                postal_code: address.value.postal_code,
            }
        const response = await axios.post(`/pay/${encodeURIComponent(type)}/quote`, destination, {
            headers: csrfHeaders(),
        })

        if (requestId === quoteRequest) {
            checkoutQuote.value = response.data?.data || null
            const expectedCurrency = isUaeDestination.value ? 'AED' : 'XOF'
            if (!checkoutQuote.value || checkoutQuote.value.currency !== expectedCurrency) {
                quoteError.value = `A valid ${expectedCurrency} checkout quote is not available for this address.`
            } else {
                quoteRequired.value = false
            }
        }
    } catch (error) {
        if (requestId === quoteRequest) {
            quoteError.value = error?.response?.data?.message || 'UAE shipping or checkout is not available for this address.'
        }
    } finally {
        if (requestId === quoteRequest) quoteLoading.value = false
    }
}

onMounted(() => {
    handleMethodChange(selectedMethod.value)
    trackBeginCheckout(paymentAnalyticsPayload.value)
    if (isUaeDestination.value) {
        quoteRequired.value = true
        refreshCheckoutQuote()
    }
})
</script>
