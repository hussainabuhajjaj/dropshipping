<template>
  <StorefrontLayout>
    <div class="space-y-8">
      <PageHeader :title="t('My orders')" back-href="/account" :back-label="t('Account')" />

      <div class="flex flex-wrap gap-2">
        <button v-for="tab in tabs" :key="tab.key" class="pill" :class="{ 'pill-active': currentTab === tab.key }" @click="currentTab = tab.key">
          {{ t(tab.label) }} <span class="ms-1 rounded-full bg-white/70 px-2 text-xs text-slate-700">{{ counts[tab.key] || 0 }}</span>
        </button>
      </div>

      <div class="card space-y-4 p-6">
        <div v-if="filtered.length" class="space-y-3">
          <div v-for="order in filtered" :key="order.id" class="rounded-xl border border-slate-100 p-4 text-sm">
            <div class="flex flex-wrap items-start justify-between gap-2">
              <div class="space-y-1">
                <p class="font-semibold text-slate-900">#{{ order.number }}</p>
                <p class="text-slate-500">{{ formatDate(order.placed_at) }} • {{ displayOrderPrice(order.grand_total, order.currency) }}</p>
                <p class="text-slate-500">{{ t('Status') }}: <span class="font-semibold text-slate-900">{{ orderStatusLabel(order.status) }}</span></p>
                <p class="text-slate-500">{{ t('Payment') }}: {{ paymentStatusLabel(order.payment_status) }}</p>
              </div>
              <div class="flex flex-col gap-2">
                <Link :href="`/orders/${order.id}`" class="btn-secondary px-3 py-2 text-xs">{{ t('View') }}</Link>
                <Link :href="`/orders/track?number=${order.number}`" class="btn-ghost text-xs">{{ t('Track') }}</Link>
              </div>
            </div>
          </div>
        </div>
        <EmptyState
          v-else
          variant="compact"
          :eyebrow="t('Orders')"
          :title="t('Nothing in this status')"
          :message="t('When orders move to this stage, they will show up here.')"
        >
          <template #actions>
            <Link href="/products" class="btn-secondary text-xs">{{ t('Browse products') }}</Link>
            <Link href="/orders/track" class="btn-ghost text-xs">{{ t('Track order') }}</Link>
          </template>
        </EmptyState>
      </div>
    </div>
  </StorefrontLayout>
</template>

<script setup>
import PageHeader from '@/Components/PageHeader.vue'
import { useTranslations } from '@/i18n'

const { t } = useTranslations()
import { useOrderLabels } from '@/composables/useOrderLabels.js'

const { orderStatusLabel, paymentStatusLabel } = useOrderLabels()
import { useUserPreferences } from '@/composables/useUserPreferences.js'

const { formatCurrency } = useUserPreferences()
function displayOrderPrice(amount, orderCurrency) {
  const currency = orderCurrency || 'XOF'
  return formatCurrency(Number(amount), currency)
}
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import StorefrontLayout from '@/Layouts/StorefrontLayout.vue'
import EmptyState from '@/Components/EmptyState.vue'

const props = defineProps({
  orders: { type: Array, default: () => [] },
})

const tabs = [
  { key: 'all', label: 'All' },
  { key: 'pending', label: 'Pending' },
  { key: 'paid', label: 'Paid' },
  { key: 'fulfilling', label: 'Preparing' },
  { key: 'fulfilled', label: 'Delivered' },
  { key: 'cancelled', label: 'Cancelled' },
  { key: 'refunded', label: 'Refunded' },
]

const currentTab = ref('all')

const counts = computed(() => {
  const map = {}
  props.orders.forEach((o) => {
    map[o.status] = (map[o.status] || 0) + 1
  })
  map.all = props.orders.length
  return map
})

const filtered = computed(() => {
  if (currentTab.value === 'all') {
    return props.orders
  }
  return props.orders.filter((o) => o.status === currentTab.value)
})

const formatDate = (value) => {
  if (! value) return '-'
  return new Date(value).toLocaleDateString()
}
</script>

<style scoped>
.pill {
  @apply inline-flex min-h-11 items-center rounded border border-line bg-white px-4 text-sm font-medium text-slate-700 transition;
}
.pill-active {
  @apply border-ink bg-ink text-white;
}
</style>
