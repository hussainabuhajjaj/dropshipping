<template>
  <StorefrontLayout>
    <div class="space-y-5 pb-10 sm:space-y-8">
      <PageHeader :title="t('Wishlist')" :text="t('Products you saved for later.')" back-href="/account" :back-label="t('Account')" />

      <div v-if="products.length" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        <div v-for="product in products" :key="product.id" class="relative">
          <ProductCard :product="product" :currency="currency" />
          <div class="absolute end-3 top-3">
            <Link
              :href="route('account.wishlist.destroy', product.id)"
              method="delete"
              as="button"
              class="rounded-lg border border-slate-200 bg-white/90 px-3 py-1 text-xs font-semibold text-slate-700 shadow-sm transition hover:border-slate-300 hover:bg-white"
            >
              {{ t('Remove') }}
            </Link>
          </div>
        </div>
      </div>

      <EmptyState
        v-else
        variant="compact"
        :eyebrow="t('Wishlist')"
        :title="t('Nothing saved yet')"
        :message="t('Tap the heart icon on a product to save it for later.')"
      >
        <template #actions>
          <Link href="/products" class="btn-primary text-xs">{{ t('Browse products') }}</Link>
        </template>
      </EmptyState>
    </div>
  </StorefrontLayout>
</template>

<script setup>
import PageHeader from '@/Components/PageHeader.vue'
import { useTranslations } from '@/i18n'

const { t } = useTranslations()
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import StorefrontLayout from '@/Layouts/StorefrontLayout.vue'
import ProductCard from '@/Components/ProductCard.vue'
import EmptyState from '@/Components/EmptyState.vue'

const props = defineProps({
  products: { type: Array, default: () => [] },
  currency: { type: String, default: 'USD' },
})

</script>
