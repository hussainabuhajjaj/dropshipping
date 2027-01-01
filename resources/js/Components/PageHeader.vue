<template>
  <header class="border-b-2 border-ink pb-4">
    <Link v-if="backHref" :href="backHref" class="-ms-1 inline-flex min-h-11 items-center gap-1 text-sm font-medium text-slate-600 hover:text-ink">
      <svg viewBox="0 0 24 24" class="h-4 w-4 rtl:rotate-180" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6" /></svg>
      {{ backLabel }}
    </Link>
    <div class="flex flex-wrap items-end justify-between gap-x-6 gap-y-3">
      <div class="min-w-0">
        <h1 class="text-3xl font-bold leading-tight tracking-tight text-ink sm:text-4xl">{{ title }}</h1>
        <p v-if="text" class="mt-1 max-w-xl text-base text-slate-600">{{ text }}</p>
      </div>
      <slot />
    </div>
  </header>
</template>

<script setup>
import { Link } from '@inertiajs/vue3'

defineProps({
  title: { type: String, required: true },
  text: { type: String, default: '' },
  backHref: { type: String, default: '' },
  backLabel: { type: String, default: '' },
})
</script>
