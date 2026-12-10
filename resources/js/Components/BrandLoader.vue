<template>
  <div
    :class="overlay
      ? 'fixed inset-0 z-[9999] flex flex-col items-center justify-center bg-white/85 backdrop-blur-sm'
      : 'flex flex-col items-center justify-center py-8'"
    role="status"
    aria-live="polite"
  >
    <div class="brand-loader">
      <svg class="brand-loader__ring" viewBox="0 0 100 100" aria-hidden="true">
        <defs>
          <linearGradient id="brand-loader-gradient" x1="0" y1="0" x2="1" y2="1">
            <stop offset="0%" stop-color="#FFC93C" />
            <stop offset="100%" stop-color="#F7931E" />
          </linearGradient>
        </defs>
        <circle cx="50" cy="50" r="45" fill="none" stroke="#FEF3D7" stroke-width="4" />
        <circle
          class="brand-loader__arc"
          cx="50"
          cy="50"
          r="45"
          fill="none"
          stroke="url(#brand-loader-gradient)"
          stroke-width="4"
          stroke-linecap="round"
        />
      </svg>
      <img class="brand-loader__lion" src="/images/brand/simbazu-lion.png" alt="" width="56" height="56" />
    </div>

    <p class="brand-loader__word" aria-hidden="true">
      <span v-for="(letter, i) in letters" :key="i" :style="{ animationDelay: `${i * 0.11}s` }">{{ letter }}</span>
    </p>

    <p v-if="label" class="mt-2 text-sm font-semibold text-slate-900">{{ label }}</p>
    <p v-if="hint" class="mt-1 text-xs text-slate-500">{{ hint }}</p>
    <span class="sr-only">{{ label || 'Loading' }}</span>
  </div>
</template>

<script setup>
defineProps({
  overlay: { type: Boolean, default: false },
  label: { type: String, default: '' },
  hint: { type: String, default: '' },
});

const letters = 'SIMBAZU'.split('');
</script>

<style scoped>
.brand-loader {
  position: relative;
  width: 96px;
  height: 96px;
  display: grid;
  place-items: center;
}
.brand-loader__ring {
  position: absolute;
  inset: 0;
  animation: brand-spin 1.4s linear infinite;
}
.brand-loader__arc {
  stroke-dasharray: 70 283;
  animation: brand-arc 1.4s ease-in-out infinite;
}
.brand-loader__lion {
  width: 56px;
  height: 56px;
  animation: brand-breathe 1.8s ease-in-out infinite;
}
.brand-loader__word {
  margin-top: 14px;
  direction: ltr;
  font-size: 13px;
  font-weight: 800;
  letter-spacing: 0.38em;
  /* letter-spacing trails the last letter; pull it back so the word stays centred */
  margin-inline-end: -0.38em;
  color: #0f172a;
}
.brand-loader__word span {
  display: inline-block;
  animation: brand-letter 1.6s ease-in-out infinite;
}

@keyframes brand-spin {
  to { transform: rotate(360deg); }
}
@keyframes brand-arc {
  0%, 100% { stroke-dasharray: 40 283; }
  50% { stroke-dasharray: 150 283; }
}
@keyframes brand-breathe {
  0%, 100% { transform: scale(0.94); opacity: 0.85; }
  50% { transform: scale(1.04); opacity: 1; }
}
@keyframes brand-letter {
  0%, 100% { opacity: 0.3; transform: translateY(0); }
  40% { opacity: 1; transform: translateY(-2px); }
}

@media (prefers-reduced-motion: reduce) {
  .brand-loader__ring,
  .brand-loader__arc,
  .brand-loader__lion,
  .brand-loader__word span {
    animation: none;
  }
  .brand-loader__arc { stroke-dasharray: 110 283; }
}
</style>
