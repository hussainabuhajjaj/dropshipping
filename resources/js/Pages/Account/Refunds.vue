<template>
  <StorefrontLayout>
    <div class="space-y-5 pb-10 sm:space-y-8">
      <PageHeader :title="t('Refunds')" :text="t('Money returned to you, newest first.')" back-href="/account" :back-label="t('Account')" />

      <section class="rounded-xl border border-line bg-surface p-5 sm:p-6">
        <div v-if="refunds.length" class="space-y-3">
          <div v-for="refund in refunds" :key="refund.id" class="rounded-xl border border-line bg-white p-4 text-sm">
            <div class="flex flex-wrap items-start justify-between gap-3">
              <div class="space-y-1">
                <p class="text-xs font-bold text-slate-400">{{ t('Order') }} #{{ refund.order_number }}</p>
                <p class="text-base font-bold tracking-tight text-slate-900">{{ displayRefundAmount(refund.amount, refund.currency) }}</p>
                <p class="text-slate-500">{{ t('Reference') }}: {{ refund.provider_reference || '-' }}</p>
              </div>
              <span class="rounded-lg bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-700">{{ t('Refunded') }}</span>
            </div>
            <p class="mt-2 text-slate-400 text-xs">{{ formatDate(refund.updated_at) }}</p>
          </div>
        </div>
        <EmptyState
          v-else
          variant="compact"
          :eyebrow="t('Refunds')"
          :title="t('No refunds yet')"
          :message="t('If a refund is issued, it will appear here with its reference.')"
        />
      </section>
    </div>
  </StorefrontLayout>
</template>

<script setup>
import PageHeader from '@/Components/PageHeader.vue'
import { useTranslations } from '@/i18n'

const { t } = useTranslations()
import { useUserPreferences } from '@/composables/useUserPreferences.js'

const { formatCurrency } = useUserPreferences()
function displayRefundAmount(amount, currency) {
  return formatCurrency(Number(amount ?? 0), currency || 'USD')
}
import { Link } from '@inertiajs/vue3'
import StorefrontLayout from '@/Layouts/StorefrontLayout.vue'
import EmptyState from '@/Components/EmptyState.vue'

const props = defineProps({
  refunds: { type: Array, default: () => [] },
})

const formatDate = (value) => {
  if (! value) return '-'
  return new Date(value).toLocaleDateString()
}
</script>
