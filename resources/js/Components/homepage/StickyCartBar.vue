<template>
  <Transition
    enter-active-class="transition duration-200 ease-out"
    enter-from-class="translate-y-4 opacity-0"
    enter-to-class="translate-y-0 opacity-100"
    leave-active-class="transition duration-150 ease-in"
    leave-from-class="translate-y-0 opacity-100"
    leave-to-class="translate-y-4 opacity-0"
  >
    <div
      v-if="cartCount > 0"
      class="pointer-events-none fixed inset-x-3 bottom-20 z-40 lg:bottom-6 lg:start-auto lg:end-6 lg:inset-x-auto"
    >
      <div class="pointer-events-auto flex min-w-[min(92vw,360px)] flex-col gap-3 rounded-xl bg-ink px-3.5 py-3 text-white ring-1 ring-white/10 sm:flex-row sm:items-center sm:justify-between sm:gap-3 sm:rounded-lg sm:px-4">
        <div class="min-w-0">
          <p class="text-xs font-bold text-white/55">{{ t('Cart ready') }}</p>
          <p class="truncate text-sm font-bold">
            {{ t(':count items · :total', { count: cartCount, total: formattedSubtotal }) }}
          </p>
        </div>
        <div class="grid shrink-0 grid-cols-2 gap-2 sm:flex">
          <Link href="/cart" class="inline-flex min-h-10 items-center justify-center rounded-lg border border-white/16 px-3 text-xs font-bold text-white/86 transition hover:bg-white/10 sm:px-4 sm:text-xs">
            {{ t('View cart') }}
          </Link>
          <Link href="/checkout" class="inline-flex min-h-10 items-center justify-center rounded-lg bg-accent px-3 text-xs font-bold text-ink transition hover:bg-accent sm:px-4 sm:text-xs">
            {{ t('Checkout') }}
          </Link>
        </div>
      </div>
    </div>
  </Transition>
</template>

<script setup>
import { computed } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { useTranslations } from '@/i18n'

const { t } = useTranslations()
const page = usePage()
const formatAmount = (amount, currency) => new Intl.NumberFormat(currency === 'XOF' ? 'fr-FR' : 'en-AE', {
  style: 'currency', currency, maximumFractionDigits: currency === 'XOF' ? 0 : 2,
}).format(Number(amount ?? 0))

const cartSummary = computed(() => page.props.cart ?? { lines: [], count: 0, subtotal: 0 })
const cartCount = computed(() => Number(cartSummary.value.count ?? 0))
const cartSubtotal = computed(() => Number(cartSummary.value.subtotal ?? 0))
const formattedSubtotal = computed(() => cartSummary.value.currency
  ? formatAmount(cartSubtotal.value, cartSummary.value.currency)
  : t('Choose your shopping market'))
</script>
