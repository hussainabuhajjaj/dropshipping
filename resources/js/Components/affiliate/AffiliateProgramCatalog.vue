<template>
    <section class="bg-white px-4 py-16 sm:px-6 lg:py-20">
        <div class="mx-auto max-w-7xl">
            <div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
                <div class="max-w-2xl">
                    <p class="text-sm font-bold uppercase text-accent-ink">{{ t('The SIMBAZU catalog') }}</p>
                    <h2 class="mt-3 text-3xl font-bold text-slate-900 sm:text-4xl">{{ t('A range of products to share') }}</h2>
                    <p class="mt-4 text-slate-600">{{ t('Explore active catalog categories and choose products that fit your audience.') }}</p>
                </div>
                <Link href="/products" class="text-sm font-bold text-accent-ink underline decoration-blue-300 underline-offset-4 hover:text-blue-900">{{ t('Browse the catalog') }}</Link>
            </div>

            <div v-if="categories.length" class="mt-9 grid grid-cols-2 gap-3 md:grid-cols-3 lg:grid-cols-6">
                <Link v-for="category in categories" :key="category.href" :href="category.href" class="group relative flex aspect-[4/5] items-end overflow-hidden rounded-md bg-slate-200 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">
                    <img v-if="category.image" :src="category.image" :alt="category.name" loading="lazy" class="absolute inset-0 h-full w-full object-cover transition duration-300 group-hover:scale-105" />
                    <div class="absolute inset-0 bg-slate-950/35 transition group-hover:bg-slate-950/50" aria-hidden="true"></div>
                    <h3 class="relative p-4 text-base font-bold text-white">{{ category.name }}</h3>
                </Link>
            </div>
            <p v-else class="mt-8 border-s-2 border-accent ps-4 text-sm text-slate-600">{{ t("The SIMBAZU catalog spans multiple product categories. Browse the current catalog to see what's available.") }}</p>
        </div>
    </section>
</template>

<script setup>
import { Link } from '@inertiajs/vue3'
import { useTranslations } from '@/i18n'

const { t } = useTranslations()

defineProps({ categories: { type: Array, default: () => [] } })
</script>
