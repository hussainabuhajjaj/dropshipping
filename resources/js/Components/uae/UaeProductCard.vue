<template>
  <article class="uae-card group relative flex min-w-0 flex-col">
    <div class="relative">
    <Link :href="product.href || product.url" class="relative block overflow-hidden rounded-xl bg-slate-100" :aria-label="product.name">
      <div class="relative aspect-[3/4]">
        <img
          v-if="primaryImage"
          :src="primaryImage"
          :alt="''"
          class="uae-img absolute inset-0 h-full w-full object-cover"
          :class="{ 'group-hover:opacity-0': secondImage }"
          width="300"
          height="400"
          :loading="eager ? 'eager' : 'lazy'"
          decoding="async"
          @error="primaryFailed = true"
        >
        <img
          v-if="secondImage"
          :src="secondImage"
          alt=""
          class="absolute inset-0 h-full w-full object-cover opacity-0 transition-opacity duration-300 group-hover:opacity-100"
          width="300"
          height="400"
          loading="lazy"
          decoding="async"
        >
        <span v-if="discount >= 5" class="absolute start-2 top-2 rounded-md bg-[#E11D48] px-1.5 py-0.5 text-[11px] font-extrabold text-white">-{{ discount }}%</span>
        <span v-else-if="badge" class="absolute start-2 top-2 rounded-md bg-[#0F172A] px-1.5 py-0.5 text-[11px] font-bold text-white">{{ badge }}</span>
      </div>
    </Link>

    <button
      v-if="quickAdd"
      type="button"
      class="absolute bottom-2 end-2 grid h-10 w-10 place-items-center rounded-full bg-white/95 text-[#0F172A] shadow-md ring-1 ring-black/5 transition hover:scale-105 active:scale-95"
      :aria-label="t('Quick add') + ': ' + product.name"
      @click="$emit('quick-add', product)"
    >
      <svg class="h-[18px] w-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 7h14l-1.2 11a2 2 0 0 1-2 1.8H8.2a2 2 0 0 1-2-1.8z" /><path d="M9 7a3 3 0 0 1 6 0" /><path d="M12 11v5M9.5 13.5h5" /></svg>
    </button>
    </div>

    <Link :href="product.href || product.url" class="flex flex-col gap-1 px-0.5 pt-2" tabindex="-1">
      <h3 class="line-clamp-2 min-h-[2.5em] text-[13px] leading-[1.25] text-slate-700">{{ product.name }}</h3>
      <div class="flex flex-wrap items-baseline gap-x-1.5">
        <span class="text-[15px] font-extrabold" :class="discount >= 5 ? 'text-[#E11D48]' : 'text-[#0F172A]'">{{ priceText }}</span>
        <span v-if="compareText" class="text-[12px] text-slate-400 line-through">{{ compareText }}</span>
      </div>
      <div v-if="ratingValue > 0" class="flex items-center gap-1 text-[11px] text-slate-500">
        <svg class="h-3 w-3 text-amber-400" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 3.5l2.6 5.4 6 .9-4.3 4.1 1 5.8L12 16.9 6.7 19.7l1-5.8-4.3-4.1 6-.9L12 3.5z" /></svg>
        <span class="font-semibold text-slate-700">{{ ratingValue.toFixed(1) }}</span>
        <span v-if="ratingCount">({{ ratingCount }})</span>
      </div>
    </Link>
  </article>
</template>

<script setup>
import { computed, ref } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { useUserPreferences } from '@/composables/useUserPreferences.js'
import { useTranslations } from '@/i18n'

const props = defineProps({
  product: { type: Object, required: true },
  badge: { type: String, default: '' },
  eager: { type: Boolean, default: false },
  // Only pages that mount ProductQuickAddSheet should show the quick-add button.
  quickAdd: { type: Boolean, default: false },
})
defineEmits(['quick-add'])

const { t } = useTranslations()
const page = usePage()
const { formatCurrency } = useUserPreferences()

const imageOf = (entry) => (typeof entry === 'string' ? entry : entry?.url || entry?.src || null)
const primaryFailed = ref(false)
const firstImage = computed(() => imageOf(props.product.image) || imageOf(props.product.media?.[0]))
const backupImage = computed(() => {
  const second = imageOf(props.product.media?.[1])
  return second && second !== firstImage.value ? second : null
})
// If the main photo fails, show the second one instead of an empty tile.
const primaryImage = computed(() => (primaryFailed.value ? backupImage.value : firstImage.value))
const secondImage = computed(() => (primaryFailed.value ? null : backupImage.value))

// Same guard as CompactProductCard: never show a price in a currency other than the active market's.
const priceUsable = computed(() =>
  !page.props.market?.selection_required &&
  !props.product.price_unavailable &&
  props.product.price != null &&
  props.product.currency &&
  props.product.currency === page.props.market?.currency,
)
const price = computed(() => Number(props.product.price ?? 0))
const compareAt = computed(() => Number(props.product.compare_at_price ?? 0))

const priceText = computed(() => {
  if (page.props.market?.selection_required) return t('Choose market')
  if (!priceUsable.value) return t('See price')
  return formatCurrency(price.value, props.product.currency)
})
const compareText = computed(() => (priceUsable.value && compareAt.value > price.value ? formatCurrency(compareAt.value, props.product.currency) : ''))
const discount = computed(() => (priceUsable.value && compareAt.value > price.value ? Math.round(((compareAt.value - price.value) / compareAt.value) * 100) : 0))

const ratingValue = computed(() => Number(props.product.rating ?? props.product.review_rating ?? 0))
const ratingCount = computed(() => Number(props.product.rating_count ?? props.product.review_count ?? 0))
</script>

<style scoped>
.uae-img { transition: transform 0.6s cubic-bezier(0.2, 0.8, 0.2, 1), opacity 0.3s; }
@media (hover: hover) and (pointer: fine) {
  .group:hover .uae-img { transform: scale(1.03); }
}
@media (prefers-reduced-motion: reduce) {
  .uae-img { transition: none; }
}
</style>
