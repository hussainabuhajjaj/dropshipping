<template>
    <div class="flex flex-col gap-3 rounded-xl border border-line bg-white p-3 sm:gap-4 sm:p-4">
        <div class="flex items-start gap-3">
            <div class="h-24 w-20 shrink-0 overflow-hidden rounded-xl bg-surface sm:h-24 sm:w-24 sm:rounded-xl">
                <img
                    v-if="line.media?.[0]"
                    :src="$img(line.media[0], 240)"
                    :alt="line.name"
                    class="h-full w-full object-cover"
                />
            </div>
            <div class="min-w-0 flex-1 space-y-1.5">
                <div class="flex items-start justify-between gap-2">
                    <p class="text-[0.9rem] font-bold leading-5 text-slate-900 line-clamp-2">{{ line.name }}</p>
                    <button
                        type="button"
                        class="shrink-0 -me-2 -mt-2 min-h-11 px-2 text-sm font-medium text-slate-600 underline underline-offset-4 transition hover:text-red-700" @click="$emit('remove', line.id)"
                    >
                        {{ t('Remove') }}
                    </button>
                </div>
                <p class="text-xs text-slate-500">{{
                        t('Variant: :variant', {variant: line.variant ?? t('Default')})
                    }}</p>
                <div class="flex flex-wrap items-center gap-2">
                    <span v-if="stockState.label" :class="stockState.class" class="inline-flex rounded-lg px-2.5 py-1 text-xs font-semibold">
                        {{ stockState.label }}
                    </span>
                    <span v-if="lineSavings > 0" class="inline-flex rounded-lg bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700">
                        {{ t('Save :amount', { amount: displayPrice(lineSavings) }) }}
                    </span>
                </div>
                <p v-if="linePromotion" class="text-xs font-semibold text-ink">
                    {{ linePromotion.name }}
                    <span v-if="linePromotion.value_type === 'percentage'">-{{ linePromotion.value }}%</span>
                    <span v-else-if="linePromotion.value_type === 'fixed'">-{{ displayPrice(linePromotion.value) }}</span>
                    <span v-if="promoCountdown" class="ms-1">· {{ t('Ends in') }} {{ promoCountdown }}</span>
                </p>
                <p class="text-xs text-slate-500">
                    {{ line.price_unavailable_reason === 'product_unavailable_in_market' ? t('Not available in this market. Please remove it to continue.') : line.price_unavailable ? t('Price unavailable in this market') : t('Unit price: :amount', {amount: displayUnitPrice}) }}
                </p>
            </div>
        </div>

        <div class="grid gap-3 border-t border-line pt-3 sm:grid-cols-[auto,1fr] sm:items-center">
            <div class="flex items-center gap-1.5 self-start">
                    <button
                        type="button"
                        class="inline-flex h-11 w-11 items-center justify-center border border-line bg-white text-base font-semibold text-slate-700"
                        :aria-label="t('Decrease quantity')"
                        @click="$emit('update', line.id, Math.max(1, line.quantity - 1))"
                    >
                        -
                    </button>
                    <input
                        :value="line.quantity"
                        type="number"
                        min="1"
                        class="h-11 w-12 rounded-lg border border-line bg-white text-center text-xs font-semibold text-slate-700 focus:border-slate-500 focus:outline-none"
                        @change="$emit('update', line.id, Math.max(1, Number($event.target.value || 1)))"
                    />
                    <button
                        type="button"
                        class="inline-flex h-11 w-11 items-center justify-center border border-line bg-white text-base font-semibold text-slate-700"
                        :aria-label="t('Increase quantity')"
                        @click="$emit('update', line.id, line.quantity + 1)"
                    >
                        +
                    </button>
            </div>
            <div class="flex items-end justify-between gap-3 sm:justify-end">
                <div class="text-start sm:text-end">
                <div v-if="line.compare_at_price && line.compare_at_price > line.price" class="text-xs text-slate-400 line-through">
                    {{ displayCompareAtLine }}
                </div>
                <div class="text-xl font-bold tabular-nums tracking-tight text-slate-900">
                    {{ line.price_unavailable ? t('Unavailable') : displayTotalPrice }}
                </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { useTranslations } from '@/i18n'
import { computed } from 'vue'
import { usePromoNow, formatCountdown } from '@/composables/usePromoCountdown.js'
import { useUserPreferences } from '@/composables/useUserPreferences.js'

const props = defineProps({
    line: { type: Object, required: true },
    currency: { type: String, default: 'USD' },
    promotions: { type: Array, default: () => [] },
})

defineEmits(['remove', 'update'])

const { formatCurrency } = useUserPreferences()
const displayCurrency = computed(() => props.currency)

const displayUnitPrice = computed(() =>
    props.line.price_unavailable ? t('Unavailable') : displayCurrency.value == null ? t('Choose your shopping market') : formatCurrency(
        Number(props.line.price ?? 0),
        displayCurrency.value
    )
)
const displayPrice = (amount) =>
    displayCurrency.value == null ? t('Choose your shopping market') : formatCurrency(
        Number(amount ?? 0),
        displayCurrency.value
    )

const displayTotalPrice = computed(() => {
    if (props.line.price_unavailable) return t('Unavailable')
    if (displayCurrency.value == null) return t('Choose your shopping market')
    return formatCurrency(
        Number((props.line.price ?? 0) * (props.line.quantity ?? 1)),
        displayCurrency.value
    )
})
const displayCompareAtLine = computed(() => displayCurrency.value == null ? '' :
    formatCurrency(
        Number((props.line.compare_at_price ?? 0) * (props.line.quantity ?? 1)),
        displayCurrency.value
    )
)
const lineSavings = computed(() => {
    if (props.line.price_unavailable) return 0
    const compareAt = Number(props.line.compare_at_price ?? 0)
    const price = Number(props.line.price ?? 0)
    const quantity = Number(props.line.quantity ?? 1)
    if (compareAt <= price) return 0
    return (compareAt - price) * quantity
})
const stockState = computed(() => {
    const stock = Number(props.line.stock_on_hand ?? 0)
    if (!Number.isFinite(stock)) return { label: '', class: '' }
    if (stock <= 0) return { label: t('Out of stock'), class: 'bg-rose-50 text-rose-700' }
    if (stock <= 3) return { label: t('Only :count left', { count: stock }), class: 'bg-amber-50 text-amber-700' }
    return { label: t('In stock'), class: 'bg-emerald-50 text-emerald-700' }
})

const { t } = useTranslations()
const now = usePromoNow()
const linePromotion = computed(() => {
    if (!props.promotions?.length) return null
    return props.promotions.find(p =>
        (p.targets || []).some(t => {
            if (t.target_type === 'product') return t.target_id == props.line.product_id
            if (t.target_type === 'category') return t.target_id == props.line.category_id
            return false
        })
    )
})
const promoCountdown = computed(() => formatCountdown(linePromotion.value?.end_at, now.value))
</script>
