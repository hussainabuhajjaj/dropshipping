<template>
  <header class="uae-header sticky top-0 z-50">
    <!-- Main bar: sun-yellow band, Noon-style -->
    <div class="bg-[#FFC93C] text-[#0F172A]">
      <div class="mx-auto flex max-w-[1440px] flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2.5 sm:px-5 md:flex-nowrap lg:gap-5 lg:py-3">
        <button
          type="button"
          class="grid h-11 w-11 shrink-0 place-items-center rounded-xl transition hover:bg-black/5 lg:hidden"
          :aria-label="t('Open menu')"
          @click="$emit('open-menu')"
        >
          <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" /></svg>
        </button>

        <Link href="/" class="flex min-h-11 shrink-0 items-center" :aria-label="t('Simbazu home')">
          <img v-if="logoSrc" :src="logoSrc" alt="" class="h-10 w-auto rounded-lg bg-[#0F172A] px-1.5 py-0.5 sm:h-11" translate="no">
          <span v-else class="text-xl font-black tracking-tight sm:text-2xl" translate="no">SIMBAZU</span>
        </Link>

        <Link
          href="/market/select"
          class="hidden min-h-11 shrink-0 items-center gap-2 rounded-xl px-2 text-start transition hover:bg-black/5 md:flex"
        >
          <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 21s7-6.2 7-12a7 7 0 0 0-14 0c0 5.8 7 12 7 12z" /><circle cx="12" cy="9" r="2.5" /></svg>
          <span class="flex flex-col leading-tight">
            <span class="text-[11px] font-medium opacity-70">{{ t('Deliver to') }}</span>
            <span class="text-sm font-extrabold">{{ t('United Arab Emirates') }}</span>
          </span>
        </Link>

        <form role="search" class="order-last flex min-w-0 basis-full items-center md:order-none md:basis-auto md:flex-1" @submit.prevent="submit">
          <label for="uae-search" class="sr-only">{{ t('Search products') }}</label>
          <div class="flex h-11 w-full items-center rounded-xl bg-white shadow-sm ring-1 ring-black/5 focus-within:ring-2 focus-within:ring-[#0F172A]">
            <input
              id="uae-search"
              v-model="query"
              name="q"
              type="search"
              autocomplete="off"
              enterkeyhint="search"
              :placeholder="t('What are you looking for?')"
              class="h-full min-w-0 flex-1 rounded-s-xl border-0 bg-transparent ps-4 text-[15px] text-[#0F172A] placeholder:text-slate-400 focus:ring-0"
            >
            <button type="submit" class="me-1 grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-[#0F172A] text-white transition hover:bg-black" :aria-label="t('Search')">
              <svg class="h-[18px] w-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path d="M20 20l-3.5-3.5" /></svg>
            </button>
          </div>
        </form>

        <nav :aria-label="t('Account and cart')" class="ms-auto flex shrink-0 items-center gap-0.5 sm:gap-1 md:ms-0">
          <Link
            :href="authUser ? '/account' : '/login'"
            class="hidden min-h-11 items-center gap-2 rounded-xl px-2 text-sm font-bold transition hover:bg-black/5 sm:flex"
          >
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="8" r="4" /><path d="M4 21c1-4 4-6 8-6s7 2 8 6" /></svg>
            <span class="hidden xl:inline">{{ authUser ? t('Account') : t('Sign in') }}</span>
          </Link>
          <Link href="/account/wishlist" class="relative hidden h-11 w-11 place-items-center rounded-xl transition hover:bg-black/5 sm:grid" :aria-label="t('Wishlist')">
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20s-7-4.4-9-9a5 5 0 0 1 9-3 5 5 0 0 1 9 3c-2 4.6-9 9-9 9z" /></svg>
            <span v-if="wishlistCount" class="absolute -end-0.5 -top-0.5 grid h-5 min-w-5 place-items-center rounded-full bg-[#E11D48] px-1 text-[11px] font-extrabold text-white">{{ wishlistCount }}</span>
          </Link>
          <Link href="/cart" class="relative flex min-h-11 items-center gap-2 rounded-xl px-2 text-sm font-bold transition hover:bg-black/5" :aria-label="t('Cart') + ', ' + cartCount">
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 7h14l-1.2 11a2 2 0 0 1-2 1.8H8.2a2 2 0 0 1-2-1.8z" /><path d="M9 7a3 3 0 0 1 6 0" /></svg>
            <span class="hidden xl:inline">{{ t('Cart') }}</span>
            <span :key="cartCount" class="uae-pop absolute start-6 top-0.5 grid h-5 min-w-5 place-items-center rounded-full bg-[#E11D48] px-1 text-[11px] font-extrabold text-white">{{ cartCount }}</span>
          </Link>
        </nav>
      </div>
    </div>

    <!-- Category strip -->
    <div class="border-b border-slate-200 bg-white">
      <div class="uae-scroll mx-auto flex max-w-[1440px] items-center gap-1 overflow-x-auto px-3 sm:px-5">
        <button
          type="button"
          class="my-1.5 me-1 hidden min-h-9 shrink-0 items-center gap-2 rounded-lg bg-[#0F172A] px-3 text-[13px] font-bold text-white lg:flex"
          @click="$emit('open-categories')"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" /></svg>
          {{ t('All categories') }}
        </button>
        <Link
          v-for="category in stripCategories"
          :key="category.slug || category.name"
          :href="category.href"
          class="uae-strip-link relative shrink-0 whitespace-nowrap px-3 py-3 text-[13px] font-semibold text-slate-700 transition hover:text-[#0F172A]"
        >
          {{ category.name }}
        </Link>
        <Link href="/promotions" class="ms-auto shrink-0 whitespace-nowrap px-3 py-3 text-[13px] font-extrabold text-[#E11D48]">{{ t('Deals') }}</Link>
      </div>
      <div class="relative mx-auto max-w-[1440px]">
        <MegaMenu :t="t" />
      </div>
    </div>
  </header>
</template>

<script setup>
import { computed, ref } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import { useTranslations } from '@/i18n'
import { useCategoryStore } from '@/stores/category'
import MegaMenu from '@/Components/navigation/MegaMenu.vue'

defineEmits(['open-menu', 'open-categories'])

const { t } = useTranslations()
const page = usePage()
const categoryStore = useCategoryStore()

const query = ref(new URLSearchParams(typeof window !== 'undefined' ? window.location.search : '').get('q') || '')

const authUser = computed(() => page.props.auth?.user ?? null)
const cartCount = computed(() => Number(page.props.cart?.count ?? 0))
const wishlistCount = computed(() => Number(page.props.wishlist?.count ?? 0))
const logoSrc = computed(() => (page.props.site?.logo_path ? `/storage/${page.props.site.logo_path}` : null))

const stripCategories = computed(() => (categoryStore.categories ?? []).slice(0, 12))

const submit = () => {
  const value = String(query.value || '').trim()
  router.get(value ? '/search' : '/products', value ? { q: value } : {})
}
</script>

<style scoped>
.uae-scroll { scrollbar-width: none; }
.uae-scroll::-webkit-scrollbar { display: none; }
.uae-strip-link::after {
  content: '';
  position: absolute;
  inset-inline: 12px;
  bottom: 0;
  height: 2px;
  border-radius: 2px;
  background: #0F172A;
  transform: scaleX(0);
  transition: transform 0.18s cubic-bezier(0.2, 0.8, 0.2, 1);
}
.uae-strip-link:hover::after { transform: scaleX(1); }
@keyframes uae-pop { 0% { transform: scale(1); } 50% { transform: scale(1.2); } 100% { transform: scale(1); } }
.uae-pop { animation: uae-pop 0.25s cubic-bezier(0.2, 0.8, 0.2, 1); }
@media (prefers-reduced-motion: reduce) {
  .uae-pop { animation: none; }
  .uae-strip-link::after { transition: none; }
}
</style>
