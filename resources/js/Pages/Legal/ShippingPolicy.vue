<template>
  <StorefrontLayout>
    <article class="mx-auto max-w-3xl space-y-8">
      <header class="space-y-2">
        <p class="text-xs font-semibold text-slate-400">{{ t('Policy') }}</p>
        <h1 class="text-3xl font-bold leading-tight tracking-tight text-ink sm:text-4xl">{{ t('Shipping Policy') }}</h1>
        <p class="text-sm text-slate-600">
          {{ usesMarketCopy
            ? t('Clear timelines and responsibilities for orders shipping to :region.', { region: marketDelivery.region.value })
            : t('Clear timelines and responsibilities for orders shipping to Cote d\'Ivoire.') }}
        </p>
      </header>

      <div
        v-if="policyHtml && !usesMarketCopy"
        class="space-y-4 text-sm text-slate-600 leading-7 whitespace-pre-line"
        v-html="policyHtml"
      ></div>
      <template v-else>
        <section class="space-y-3">
          <h2 class="text-lg font-semibold text-slate-900">{{ t('Processing & Dispatch') }}</h2>
          <p class="text-sm text-slate-600">
            <template v-if="!usesMarketCopy">{{ t('Orders are processed within 24 hours on business days. Dispatch from suppliers typically occurs within 2 to 5 business days unless otherwise stated on the product page.') }}</template>
            <template v-else-if="marketDelivery.dispatchWindow.value">{{ t('Orders are processed on business days and dispatched within :window unless otherwise stated on the product page.', { window: marketDelivery.dispatchWindow.value }) }}</template>
            <template v-else>{{ t('Orders are processed on business days. The dispatch date is confirmed at checkout.') }}</template>
          </p>
        </section>

        <section class="space-y-3">
          <h2 class="text-lg font-semibold text-slate-900">{{ t('Delivery Timeframes') }}</h2>
          <ul class="space-y-2 text-sm text-slate-600 list-disc list-inside">
            <li v-if="!usesMarketCopy">{{ t('Standard tracked delivery to Cote d\'Ivoire: :window (estimate).', { window: deliveryWindow }) }}</li>
            <li v-else-if="marketDelivery.deliveryWindow.value">{{ t('Standard tracked delivery to :region: :window (estimate).', { region: marketDelivery.region.value, window: marketDelivery.deliveryWindow.value }) }}</li>
            <li v-else>{{ t('Delivery fees and the estimated date for :region are confirmed at checkout, before you pay.', { region: marketDelivery.region.value }) }}</li>
            <li>{{ t('Tracking is provided once the supplier ships; updates continue through delivery.') }}</li>
            <li>{{ t('Peak periods or carrier constraints may extend delivery; we will notify you of delays.') }}</li>
          </ul>
        </section>

        <section v-if="!usesMarketCopy || marketDelivery.customsApplies.value" class="space-y-3">
          <h2 class="text-lg font-semibold text-slate-900">{{ t('Customs & Duties') }}</h2>
          <p class="text-sm text-slate-600">
            {{ t('Duties and VAT are shown at checkout when available. Local customs may request ID or additional payment based on regulation; we will support you if contacted.') }}
          </p>
        </section>

        <section class="space-y-3">
          <h2 class="text-lg font-semibold text-slate-900">{{ t('Lost or Damaged Parcels') }}</h2>
          <p class="text-sm text-slate-600">
            {{ t('If an order arrives damaged or does not arrive within the expected timeframe, contact support with your order number and tracking details. We will investigate with the carrier and supplier and issue replacement or refund as applicable.') }}
          </p>
        </section>

        <section class="space-y-3">
          <h2 class="text-lg font-semibold text-slate-900">{{ t('Contact') }}</h2>
          <p class="text-sm text-slate-600">
            {{ t('For shipping questions, email :email or use the "Track Order" page with your order number and email.', { email: supportEmail }) }}
          </p>
        </section>
      </template>
    </article>
  </StorefrontLayout>
</template>

<script setup>
import StorefrontLayout from '@/Layouts/StorefrontLayout.vue'
import { usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import { useTranslations } from '@/i18n'
import { useMarketDelivery } from '@/composables/useMarketDelivery.js'

const site = usePage().props.site
const { t } = useTranslations()
const marketDelivery = useMarketDelivery()
// The CMS shipping policy is written for CI; other markets use the config-driven sections.
const usesMarketCopy = computed(() => marketDelivery.usesMarketCopy.value)
const policyHtml = (site?.shipping_policy ?? '').trim()
const deliveryWindow = site?.delivery_window ?? '7 to 30 business days'
const supportEmail = site?.support_email ?? 'support@dispatch.store'
</script>
