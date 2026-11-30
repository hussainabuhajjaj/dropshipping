<script setup>
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'

const props = defineProps({
  label: { type: String, default: '' },
  showStripe: { type: Boolean, default: true },
  showMobileMoney: { type: Boolean, default: true },
  showCard: { type: Boolean, default: true },
  showPaystack: { type: Boolean, default: true },
})

const page = usePage()
const badge = computed(() => {
  const market = page.props.market?.id
  if (market === 'ci' && props.showPaystack) return { label: 'Cards, Mobile Money and bank payments secured by Paystack', src: '/images/payments/paystack-badge-cards-xof.svg' }
  if (market === 'uae' && props.showStripe) return { label: 'Secure payments with Stripe', src: '/images/payments/stripe.svg' }
  return null
})
</script>

<template>
  <div class="inline-flex max-w-full flex-wrap items-center gap-3">
    <span v-if="label" class="text-[11px] font-semibold uppercase tracking-[0.2em] text-slate-400">
      {{ label }}
    </span>

    <div v-if="badge" class="flex max-w-full items-center">
      <img
        :src="badge.src"
        :alt="badge.label"
        class="h-auto max-h-12 w-auto max-w-[min(100%,18rem)] object-contain"
        loading="lazy"
      />
    </div>
  </div>
</template>
