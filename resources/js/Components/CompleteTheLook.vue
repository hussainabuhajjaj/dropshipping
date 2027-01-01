<template>
  <section v-if="rows.every((row) => row.price > 0)" class="space-y-3 rounded-xl bg-white p-4 ring-1 ring-slate-200/70" :aria-label="t('Complete the look')">
    <div class="flex flex-wrap items-baseline justify-between gap-2">
      <h2 class="text-base font-bold tracking-tight text-slate-900">{{ t('Complete the look') }}</h2>
      <span class="text-xs font-bold text-emerald-700">{{ t('Save :percent% when you buy the set', { percent: set.discount_percent }) }}</span>
    </div>

    <ul class="grid grid-cols-3 gap-3">
      <li v-for="row in rows" :key="row.item.id" class="flex min-w-0 flex-col gap-1.5">
        <component
          :is="row.isCurrent ? 'div' : Link"
          :href="row.isCurrent ? undefined : row.item.href"
          class="flex flex-col gap-1.5"
        >
          <img
            :src="$img(row.image, 400)"
            :alt="row.item.name"
            class="aspect-[3/4] w-full rounded-xl bg-slate-100 object-cover"
            :class="{ 'ring-2 ring-slate-900': row.isCurrent }"
            width="300"
            height="400"
            loading="lazy"
          >
          <span class="line-clamp-2 min-h-[2.5em] text-xs leading-tight text-slate-700">{{ row.item.name }}</span>
        </component>
        <span class="text-sm font-bold text-slate-900">{{ format(row.price) }}</span>

        <span v-if="row.isCurrent" class="text-xs font-semibold text-slate-500">{{ t('This item') }}</span>
        <template v-else>
          <select
            v-if="row.options.length > 1"
            v-model="chosen[row.item.id]"
            class="min-h-11 w-full rounded-lg border-slate-200 px-2 text-xs"
            :aria-label="`${t('Choose an option')}: ${row.item.name}`"
          >
            <option :value="null" disabled>{{ t('Choose an option') }}</option>
            <option v-for="variant in row.options" :key="variant.id" :value="variant.id" :disabled="isOut(variant)">
              {{ optionLabel(row.item, variant) }}{{ isOut(variant) ? ` (${t('Out of stock')})` : '' }}
            </option>
          </select>
          <button
            type="button"
            class="mt-auto min-h-11 rounded-lg border border-slate-300 px-2 text-xs font-bold text-slate-800 transition hover:bg-slate-50 disabled:opacity-50"
            :disabled="busy || isOut(row.variant)"
            :aria-label="`${t('Add to cart')}: ${row.item.name}`"
            @click="add('/cart', [row])"
          >
            {{ isOut(row.variant) ? t('Out of stock') : t('Add to cart') }}
          </button>
        </template>
      </li>
    </ul>

    <button type="button" class="btn-red w-full" :disabled="busy || rows.some((row) => isOut(row.variant))" @click="add('/cart/set', rows)">
      {{ t('Buy the set') }} · {{ format(setPrice) }}
      <span class="ms-1 text-xs font-normal line-through opacity-80">{{ format(separatePrice) }}</span>
    </button>
  </section>
</template>

<script setup>
import { computed, reactive, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { useTranslations } from '@/i18n'
import { useUserPreferences } from '@/composables/useUserPreferences.js'
import { useStorefrontAnalytics } from '@/composables/useStorefrontAnalytics.js'
import { refreshCsrfToken } from '@/composables/useProductCartForm.js'
import { toastAlert } from '@/utils/toast'

const props = defineProps({
  set: { type: Object, required: true },
  productId: { type: Number, required: true },
  // The option picked in the main product form above.
  currentVariantId: { type: Number, default: null },
})

const { t } = useTranslations()
const { formatCurrency } = useUserPreferences()
const { trackAddToCart } = useStorefrontAnalytics()
const busy = ref(false)

const sizePattern = /^(x{0,4}s|m|x{0,6}l|\d+xl|\d{2}(\s*to\s*\d{2})?|\d{2,3}(x[\d.]+)?\s*cm)$/i
const optionParts = (variant) => Object.values(variant?.options ?? {}).flatMap((value) => String(value).split('-')).map((part) => part.trim())
const colourOf = (variant) => optionParts(variant).filter((part) => !sizePattern.test(part)).join(' ')
const optionLabel = (item, variant) => optionParts(variant).map((part) => item.option_labels?.[part] ?? part).join(' / ') || variant.title
const isOut = (variant) => variant?.stock_on_hand != null && variant.stock_on_hand <= 0
const suggested = (item) => item.variants.find((variant) => variant.id === item.set_variant_id) ?? item.variants[0] ?? null

// Never pick a size for the customer: only preselect items that come in colours alone.
const chosen = reactive(Object.fromEntries(props.set.items.map((item) => {
  const variant = suggested(item)
  const needsSize = item.variants.length > 1 && optionParts(variant).some((part) => sizePattern.test(part))
  return [item.id, needsSize || isOut(variant) ? null : variant?.id ?? null]
})))

const rows = computed(() => props.set.items.map((item) => {
  const isCurrent = item.id === props.productId
  const variant = item.variants.find((entry) => entry.id === (isCurrent ? props.currentVariantId : chosen[item.id])) ?? null
  const shown = variant ?? suggested(item)
  const colour = colourOf(suggested(item))
  return {
    item,
    isCurrent,
    variant,
    image: shown?.variant_image || item.image,
    price: Number(shown?.price ?? item.price ?? 0),
    // The colour in the set photo comes first.
    options: [...item.variants].sort((a, b) => (colourOf(b) === colour) - (colourOf(a) === colour)),
  }
}))

const separatePrice = computed(() => rows.value.reduce((sum, row) => sum + row.price, 0))
const setPrice = computed(() => separatePrice.value * (1 - props.set.discount_percent / 100))
const format = (amount) => formatCurrency(amount, props.set.items[0].currency)

const add = async (url, picked) => {
  if (picked.some((row) => row.item.variants.length && !row.variant)) {
    toastAlert('error', t('Choose a size or colour for each item first.'))
    return
  }

  busy.value = true
  const items = picked.map((row) => ({ product_id: row.item.id, variant_id: row.variant?.id ?? null }))
  const csrfToken = await refreshCsrfToken().catch(() => '')

  router.post(url, url === '/cart' ? items[0] : { items }, {
    preserveScroll: true,
    preserveState: false,
    headers: csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {},
    onSuccess: () => picked.forEach((row) => trackAddToCart(row.item, { variant: row.variant, quantity: 1, currency: row.item.currency })),
    onError: (errors) => toastAlert('error', errors?.cart || t('Unable to add this item to your cart right now.')),
    onFinish: () => { busy.value = false },
  })
}
</script>
