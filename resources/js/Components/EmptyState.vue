<template>
  <div class="border-y border-line" :class="variant === 'compact' ? 'py-6' : 'py-10 sm:py-14'">
    <h2 class="font-bold text-ink" :class="variant === 'compact' ? 'text-lg' : 'text-2xl sm:text-3xl'">{{ title }}</h2>
    <p class="mt-2 max-w-xl text-base text-slate-600">{{ message }}</p>
    <div v-if="$slots.actions" class="mt-5 flex flex-wrap gap-3">
      <slot name="actions" />
    </div>
  </div>
</template>

<script setup>
defineProps({
  title: { type: String, required: true },
  message: { type: String, required: true },
  variant: { type: String, default: 'default' },
})
</script>
