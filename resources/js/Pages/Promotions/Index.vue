<template>
  <StorefrontLayout>
    <div class="space-y-6 pb-10">
      <PageHeader :title="t('Current Promotions')" />
      <div v-if="promotions.length" class="divide-y divide-line">
        <div v-for="promo in promotions" :key="promo.id" class="space-y-2 py-5 first:pt-0">
          <h2 class="text-lg font-semibold mb-1">{{ promo.name }}</h2>
          <p class="text-slate-600 mb-2">{{ promo.description }}</p>
          <div class="text-xs text-slate-500 mb-1">
            <span v-if="promo.start_at">{{ t('Starts') }}: {{ formatDate(promo.start_at) }}</span>
            <span v-if="promo.end_at"> | {{ t('Ends') }}: {{ formatDate(promo.end_at) }}</span>
          </div>
          <p v-if="promo.value_type === 'percentage' || promo.value_type === 'fixed'" class="text-3xl font-bold text-ink">
            {{ promo.value_type === 'percentage' ? `${Number(promo.value)}%` : displayPrice(promo.value, promo.value_currency) }}
          </p>
          <div v-if="promo.has_conditions" class="text-sm text-slate-600">
            {{ promo.apply_hint || t('Applied at checkout') }}
          </div>
        </div>
      </div>
      <div v-else class="text-center text-slate-500 py-10">{{ t('No active promotions at this time.') }}</div>
    </div>
  </StorefrontLayout>
</template>

<script setup>
import StorefrontLayout from '@/Layouts/StorefrontLayout.vue'
import PageHeader from '@/Components/PageHeader.vue'
import { useTranslations } from '@/i18n'
import { useUserPreferences } from '@/composables/useUserPreferences.js'

const props = defineProps({
  promotions: { type: Array, default: () => [] },
})
const { t } = useTranslations()
const { formatCurrency } = useUserPreferences()

function displayPrice(amount, currency) {
  return formatCurrency(Number(amount ?? 0), currency || 'USD')
}
function formatDate(date) {
  return new Date(date).toLocaleString()
}
</script>
