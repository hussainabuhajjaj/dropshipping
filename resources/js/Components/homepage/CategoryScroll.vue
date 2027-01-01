<template>
  <section class="space-y-2.5 sm:space-y-3">
    <div class="flex items-end justify-between gap-3">
      <div>
        <p class="text-xs font-bold text-accent-ink">{{ t('Shop by category') }}</p>
        <h2 class="text-[1rem] font-bold tracking-tight text-slate-950 sm:text-[1.1rem]">{{ t('Popular departments') }}</h2>
      </div>
      <Link href="/products" class="shrink-0 text-xs font-bold text-slate-500 transition hover:text-slate-950 sm:text-xs">
        {{ t('See all') }}
      </Link>
    </div>

    <div class="grid grid-flow-col auto-cols-[82px] gap-2 overflow-x-auto pb-1 [-ms-overflow-style:none] [scrollbar-width:none] [&::-webkit-scrollbar]:hidden sm:auto-cols-[92px] sm:gap-2.5">
      <Link
        v-for="category in categories"
        :key="category.id || category.slug || category.name"
        :href="category.href"
        class="group shrink-0 rounded-xl border border-line bg-white p-1.5 transition hover:-translate-y-1 hover:border-line sm:rounded-xl"
      >
        <div class="overflow-hidden rounded-xl bg-surface sm:rounded-xl">
          <img
            v-if="category.image"
            :src="$img(category.image, 300)"
            :alt="category.name"
            class="aspect-square w-full object-cover transition duration-300 group-hover:scale-105"
            loading="lazy"
          />
          <div v-else class="flex aspect-square items-center justify-center bg-gradient-to-br from-surface via-surface to-surface text-base font-bold text-accent-ink sm:text-lg">
            {{ category.short }}
          </div>
        </div>
        <div class="px-0.5 pb-0.5 pt-2">
          <p class="line-clamp-2 text-xs font-bold leading-4 text-slate-900 sm:text-xs">{{ category.name }}</p>
          <p class="mt-0.5 text-xs font-medium text-slate-500">{{ category.meta }}</p>
        </div>
      </Link>
    </div>
  </section>
</template>

<script setup>
import { Link } from '@inertiajs/vue3'
import { useTranslations } from '@/i18n'

defineProps({
  categories: { type: Array, default: () => [] },
})

const { t } = useTranslations()
</script>
