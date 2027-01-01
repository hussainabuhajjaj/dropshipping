<template>
  <div class="uae-home bg-white pb-28 text-ink">
    <div class="mx-auto max-w-[1440px] space-y-10 px-3 py-3 sm:space-y-14 sm:px-5 sm:py-5">

      <!-- 1. Hero: rotating main banner + two side tiles (Noon) -->
      <section :aria-label="t('Featured')" class="grid gap-3 lg:grid-cols-[minmax(0,2.2fr)_minmax(0,1fr)]">
        <div
          class="uae-hero relative overflow-hidden  bg-ink"
          aria-roledescription="carousel"
          @mouseenter="hovering = true"
          @mouseleave="hovering = false"
          @focusin="hovering = true"
          @focusout="hovering = false"
        >
          <div class="relative aspect-[16/10] sm:aspect-[21/9] lg:aspect-auto lg:h-[400px]">
            <TransitionGroup name="uae-fade">
              <Link
                v-for="(slide, index) in slides"
                v-show="index === activeSlide"
                :key="slide.key"
                :href="slide.href"
                class="absolute inset-0 block"
                :aria-hidden="index !== activeSlide"
                :tabindex="index === activeSlide ? 0 : -1"
              >
                <img
                  v-if="usable(slide.image)"
                  :src="slide.image"
                  alt=""
                  class="absolute inset-0 h-full w-full object-cover"
                  width="1200"
                  height="520"
                  :loading="index === 0 ? 'eager' : 'lazy'"
                  :fetchpriority="index === 0 ? 'high' : 'auto'"
                  @error="markFailed(slide.image)"
                >
                <span v-else-if="heroCollage.length" class="absolute inset-y-0 end-0 hidden w-[44%] grid-cols-3 gap-2 p-4 lg:grid" aria-hidden="true">
                  <img
                    v-for="(src, i) in heroCollage"
                    :key="src"
                    :src="src"
                    alt=""
                    class="h-full w-full  object-cover"
                    :class="i === 1 ? 'translate-y-4' : '-translate-y-2'"
                    width="240"
                    height="360"
                    @error="markFailed(src)"
                  >
                </span>
                <span class="absolute inset-0 bg-gradient-to-r from-black/70 via-black/25 to-transparent rtl:bg-gradient-to-l" aria-hidden="true" />
                <span class="relative flex h-full max-w-[560px] flex-col justify-end gap-2 p-5 text-white sm:justify-center sm:gap-3 sm:p-10" :class="!usable(slide.image) && heroCollage.length ? 'lg:max-w-[54%]' : ''">
                  <span v-if="slide.badge" class="w-fit bg-accent px-2 py-0.5 text-xs font-bold text-ink">{{ slide.badge }}</span>
                  <span class="text-2xl font-bold leading-[1.05] tracking-tight [text-wrap:balance] sm:text-4xl lg:text-5xl">{{ slide.title }}</span>
                  <span v-if="slide.subtitle" class="hidden max-w-md text-sm text-white/85 sm:block sm:text-base">{{ slide.subtitle }}</span>
                  <span class="mt-1 inline-flex w-fit min-h-11 items-center gap-2 bg-accent px-5 text-base font-bold text-ink">
                    {{ slide.cta }}
                    <svg class="h-4 w-4 rtl:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
                  </span>
                </span>
              </Link>
            </TransitionGroup>
          </div>

          <div v-if="slides.length > 1" class="absolute bottom-0 end-0 flex items-center">
            <button type="button" class="grid h-11 w-11 place-items-center bg-white text-ink transition-colors hover:bg-ink hover:text-white" :aria-label="t('Previous slide')" @click="go(-1)">
              <svg class="h-4 w-4 rtl:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M15 6l-6 6 6 6" /></svg>
            </button>
            <button type="button" class="grid h-11 w-11 place-items-center bg-white text-ink transition-colors hover:bg-ink hover:text-white" :aria-label="paused ? t('Play slideshow') : t('Pause slideshow')" @click="paused = !paused">
              <svg v-if="paused" class="h-4 w-4" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z" /></svg>
              <svg v-else class="h-4 w-4" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 5h4v14H7zM13 5h4v14h-4z" /></svg>
            </button>
            <button type="button" class="grid h-11 w-11 place-items-center bg-white text-ink transition-colors hover:bg-ink hover:text-white" :aria-label="t('Next slide')" @click="go(1)">
              <svg class="h-4 w-4 rtl:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
            </button>
          </div>
          <div v-if="slides.length > 1" class="absolute start-5 top-5 flex gap-1.5 sm:bottom-4 sm:top-auto" aria-hidden="true">
            <span v-for="(slide, index) in slides" :key="'dot-' + slide.key" class="h-1 bg-white transition-all" :class="index === activeSlide ? 'w-6' : 'w-3 opacity-60'" />
          </div>
        </div>

        <div class="grid grid-cols-2 gap-3 lg:grid-cols-1">
          <Link
            v-for="tile in sideTiles"
            :key="tile.key"
            :href="tile.href"
            class="uae-tile group relative block min-h-[150px] overflow-hidden  bg-slate-200 lg:min-h-0"
          >
            <img v-if="usable(tile.image)" :src="$img(tile.image, 800)" alt="" class="uae-zoom absolute inset-0 h-full w-full object-cover" width="480" height="300" loading="lazy" @error="markFailed(tile.image)">
            <span class="absolute inset-0 bg-gradient-to-t from-black/70 via-black/10 to-transparent" aria-hidden="true" />
            <span class="absolute inset-x-0 bottom-0 flex flex-col gap-0.5 p-4 text-white">
              <span class="text-sm font-medium text-white">{{ tile.eyebrow }}</span>
              <span class="text-lg font-bold leading-tight">{{ tile.title }}</span>
            </span>
          </Link>
        </div>
      </section>

      <!-- 2. Service strip -->
      <section :aria-label="t('Why shop with Simbazu')" class="grid grid-cols-2 border-y border-line lg:grid-cols-4">
        <div v-for="item in services" :key="item.title" class="uae-service flex items-start gap-3 py-4 pe-3">
          <span class="mt-0.5 shrink-0">
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" v-html="item.icon" />
          </span>
          <span class="flex flex-col leading-tight">
            <span class="text-sm font-bold">{{ item.title }}</span>
            <span class="mt-0.5 text-xs text-slate-600">{{ item.text }}</span>
          </span>
        </div>
      </section>

      <!-- 3. Category circles (Noon) -->
      <section v-if="circleCategories.length" aria-labelledby="uae-cats">
        <div class="mb-3 flex items-end justify-between gap-3">
          <h2 id="uae-cats" class="text-2xl font-bold tracking-tight sm:text-3xl">{{ t('Shop by category') }}</h2>
          <Link href="/categories" class="inline-flex min-h-11 items-center px-1 text-sm font-bold text-slate-600 hover:text-ink">{{ t('View all') }}</Link>
        </div>
        <div class="uae-scroll -mx-1 flex gap-3 overflow-x-auto px-1 pb-1 sm:gap-4">
          <Link
            v-for="category in circleCategories"
            :key="category.slug || category.id"
            :href="category.href"
            class="group flex w-[96px] shrink-0 flex-col gap-2 text-start sm:w-[136px]"
          >
            <span class="relative grid aspect-square w-full place-items-center overflow-hidden bg-surface">
              <img v-if="usable(category.image)" :src="$img(category.image, 240)" alt="" class="uae-zoom h-full w-full object-cover" width="88" height="88" loading="lazy" @error="markFailed(category.image)">
              <span v-else class="text-xl font-bold text-ink/70" aria-hidden="true">{{ category.name.charAt(0) }}</span>
            </span>
            <span class="line-clamp-2 text-sm font-medium leading-tight text-ink group-hover:underline">{{ category.name }}</span>
          </Link>
        </div>
      </section>

      <!-- 4. Flash deals rail -->
      <section v-if="flashDeals.length" id="flash-deals" aria-labelledby="uae-flash" class="border-t-4 border-accent pt-4">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
          <div class="flex flex-wrap items-center gap-3">
            <h2 id="uae-flash" class="flex items-center gap-2 text-2xl font-bold tracking-tight text-ink sm:text-3xl">
              <svg class="h-5 w-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M13 2L3 14h7l-1 8 12-14h-7l-1-6z" /></svg>
              {{ t('Flash deals') }}
            </h2>
            <div v-if="dealClock" role="timer" :aria-label="t('Time left in this sale')" class="flex items-center gap-1 text-sm font-bold tabular-nums">
              <span class="text-xs font-semibold text-slate-600">{{ t('Ends in') }}</span>
              <span class="bg-ink px-1.5 py-0.5 text-white">{{ dealClock.h }}</span>:<span class="bg-ink px-1.5 py-0.5 text-white">{{ dealClock.m }}</span>:<span class="bg-accent px-1.5 py-0.5 text-ink">{{ dealClock.s }}</span>
            </div>
          </div>
          <Link :href="flashDealsViewAllHref" class="inline-flex min-h-11 items-center bg-ink px-4 text-sm font-bold text-white transition hover:bg-black">{{ t('View all deals') }}</Link>
        </div>
        <div class="uae-scroll -mx-1 flex gap-3 overflow-x-auto px-1 pb-1">
          <div v-for="(product, index) in flashDeals" :key="product.id" class="w-[150px] shrink-0 sm:w-[184px]">
            <UaeProductCard :product="product" :eager="index < 3" quick-add @quick-add="$emit('quick-add', $event)" />
          </div>
        </div>
      </section>

      <!-- 5. Promo tiles (Shein) -->
      <section v-if="promoTiles.length" :aria-label="t('Collections')" class="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Link
          v-for="(tile, index) in promoTiles"
          :key="tile.key"
          :href="tile.href"
          class="uae-tile group relative block overflow-hidden  bg-slate-200"
          :class="index === 0 ? 'col-span-2 row-span-2 min-h-[260px] md:min-h-[360px]' : 'min-h-[170px]'"
        >
          <img v-if="usable(tile.image)" :src="$img(tile.image, 800)" alt="" class="uae-zoom absolute inset-0 h-full w-full object-cover" width="600" height="600" loading="lazy" @error="markFailed(tile.image)">
          <span class="absolute inset-0 bg-gradient-to-t from-black/70 via-black/5 to-transparent" aria-hidden="true" />
          <span class="absolute inset-x-0 bottom-0 flex items-end justify-between gap-3 p-4 text-white">
            <span class="font-bold leading-tight" :class="index === 0 ? 'text-2xl sm:text-3xl' : 'text-lg'">{{ tile.title }}</span>
            <span class="shrink-0 bg-white px-3 py-1.5 text-sm font-bold text-ink">{{ t('Shop') }}</span>
          </span>
        </Link>
      </section>

      <!-- 6. Product feed with tabs (Shein density) -->
      <section v-if="feedTabs.length" aria-labelledby="uae-feed" class="space-y-3">
        <div class="sticky top-[108px] z-20 -mx-3 flex flex-wrap items-center justify-between gap-2 bg-white px-3 py-2 sm:top-[118px] sm:-mx-5 sm:px-5">
          <h2 id="uae-feed" class="text-2xl font-bold tracking-tight sm:text-3xl">{{ t('Picked for you') }}</h2>
          <div role="tablist" :aria-label="t('Product feed')" class="uae-scroll flex gap-1.5 overflow-x-auto">
            <button
              v-for="tab in feedTabs"
              :key="tab.key"
              type="button"
              role="tab"
              :aria-selected="tab.key === activeTab"
              class="min-h-11 shrink-0 px-4 text-sm font-bold transition"
              :class="tab.key === activeTab ? 'bg-ink text-white' : 'bg-surface text-slate-700 hover:text-ink'"
              @click="activeTab = tab.key"
            >
              {{ tab.label }}
            </button>
          </div>
        </div>
        <div role="tabpanel" class="grid grid-cols-2 gap-x-3 gap-y-5 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-6">
          <UaeProductCard
            v-for="product in activeProducts"
            :key="activeTab + '-' + product.id"
            :product="product"
            :badge="activeTab === 'new' ? t('New') : ''"
            quick-add
            @quick-add="$emit('quick-add', $event)"
          />
        </div>
        <div class="flex justify-center pt-2">
          <Link :href="activeTabHref" class="inline-flex min-h-12 items-center border-2 border-ink px-8 text-base font-bold transition hover:bg-ink hover:text-white">{{ t('See more products') }}</Link>
        </div>
      </section>

      <!-- 7. Trending searches -->
      <section v-if="popularSearches.length" aria-labelledby="uae-trending" >
        <h2 id="uae-trending" class="mb-3 text-2xl font-bold tracking-tight">{{ t('Trending searches') }}</h2>
        <div class="flex flex-wrap gap-2">
          <Link
            v-for="search in popularSearches.slice(0, 16)"
            :key="search.query"
            :href="search.href"
            class="inline-flex min-h-11 items-center gap-1.5 bg-surface px-3.5 text-sm font-semibold text-slate-700 transition hover:bg-accent hover:text-ink"
          >
            <svg class="h-3.5 w-3.5 opacity-60" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path d="M20 20l-3.5-3.5" /></svg>
            {{ search.query }}
          </Link>
        </div>
      </section>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { useTranslations } from '@/i18n'
import UaeProductCard from '@/Components/uae/UaeProductCard.vue'

const props = defineProps({
  heroSlides: { type: Array, default: () => [] },
  banners: { type: Object, default: () => ({}) },
  categories: { type: Array, default: () => [] },
  featuredCategories: { type: Array, default: () => [] },
  flashDeals: { type: Array, default: () => [] },
  flashDealsViewAllHref: { type: String, default: '/promotions/flash-sales' },
  homepagePromotions: { type: Array, default: () => [] },
  recommended: { type: Array, default: () => [] },
  newArrivals: { type: Array, default: () => [] },
  bestSellers: { type: Array, default: () => [] },
  trending: { type: Array, default: () => [] },
  bestValue: { type: Array, default: () => [] },
  popularSearches: { type: Array, default: () => [] },
})
defineEmits(['quick-add'])

const { t } = useTranslations()
const page = usePage()

// Images that failed to load (missing storage file, dead CDN link) are swapped for a fallback.
const failed = reactive(new Set())
const markFailed = (src) => { if (src) failed.add(src) }
const usable = (src) => (src && !failed.has(src) ? src : null)

// The UAE home only advertises products it can price in AED right now.
const priceable = (product) =>
  product && product.price != null && !product.price_unavailable &&
  product.currency && product.currency === page.props.market?.currency

const imageOf = (entry) => (typeof entry === 'string' ? entry : entry?.url || entry?.src || null)
const categoryHref = (category) => category.href || (category.slug ? `/categories/${encodeURIComponent(category.slug)}` : '/products')
const categoryImage = (category) => categoryPhoto(category)
const dedupe = (list) => {
  const seen = new Set()
  return (list || []).filter((item) => priceable(item) && !seen.has(item.id) && seen.add(item.id))
}

// Every priced product on the page, used for category photos and hero fallbacks.
const allProducts = computed(() => dedupe([...props.flashDeals, ...props.bestSellers, ...props.recommended, ...props.trending, ...props.newArrivals, ...props.bestValue]))
const productImage = (product) => usable(imageOf(product?.image) || imageOf(product?.media?.[0]))
const categoryPhoto = (category) => {
  const own = usable(imageOf(category.image || category.heroImage || category.hero_image))
  if (own) return own
  const match = allProducts.value.find((product) =>
    productImage(product) && ((category.id && product.category_id === category.id) || (category.slug && product.category_slug === category.slug)))
  return match ? productImage(match) : null
}

// ---- Hero ---------------------------------------------------------------
const slides = computed(() => {
  const fromBanners = [props.banners?.hero, ...(props.banners?.carousel || [])]
    .filter((banner) => banner && banner.image)
    .map((banner, index) => ({
      key: banner.id || `banner-${index}`,
      badge: banner.badge || '',
      title: banner.title || '',
      subtitle: banner.subtitle || '',
      image: imageOf(banner.image),
      href: banner.primary?.href || banner.href || '/products',
      cta: banner.primary?.label || t('Shop now'),
    }))
  const source = [...fromBanners, ...props.heroSlides.map((slide, index) => ({
    key: slide.key || `slide-${index}`,
    badge: slide.badge || '',
    title: slide.title || '',
    subtitle: slide.subtitle || '',
    image: imageOf(slide.image),
    href: slide.primary?.href || '/products',
    cta: slide.primary?.label || t('Shop now'),
  }))]
  return source.filter((slide) => slide.title || slide.image).slice(0, 6)
})

const heroCollage = computed(() => allProducts.value.map(productImage).filter(Boolean).slice(0, 3))

const activeSlide = ref(0)
const paused = ref(false)
const hovering = ref(false)
let slideTimer = null
const reducedMotion = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

const go = (step) => {
  const count = slides.value.length
  if (count) activeSlide.value = (activeSlide.value + step + count) % count
}

const sideTiles = computed(() => {
  const cats = (props.featuredCategories.length ? props.featuredCategories : props.categories).filter((c) => categoryImage(c))
  const firstDeal = flashDeals.value[0] || dedupe(props.bestSellers)[0]
  const tiles = []
  if (firstDeal && productImage(firstDeal)) {
    tiles.push({ key: 'deal', href: flashDeals.value.length ? '#flash-deals' : '/products?sort=best_selling', image: productImage(firstDeal), eyebrow: t('Deals'), title: flashDeals.value.length ? t('Flash deals') : t('Best sellers') })
  }
  for (const category of cats) {
    if (tiles.length >= 2) break
    tiles.push({ key: 'cat-' + (category.slug || category.id), href: categoryHref(category), image: categoryImage(category), eyebrow: t('Shop'), title: category.name })
  }
  const newest = dedupe(props.newArrivals).find((product) => productImage(product) && product.id !== firstDeal?.id)
  if (tiles.length < 2 && newest) {
    tiles.push({ key: 'new', href: '/products?sort=newest', image: productImage(newest), eyebrow: t('Just landed'), title: t('New in') })
  }
  return tiles
})

// ---- Services -----------------------------------------------------------
const services = computed(() => [
  { title: t('Delivery across the UAE'), text: t('Fees shown before you pay'), icon: '<path d="M3 7h11v9H3z"/><path d="M14 10h4l3 3v3h-7z"/><circle cx="7" cy="18" r="2"/><circle cx="17" cy="18" r="2"/>' },
  { title: t('Prices in AED'), text: t('No surprise conversion'), icon: '<circle cx="12" cy="12" r="9"/><path d="M9 9h4.5a2 2 0 0 1 0 4H9v-4zm0 4h5a2 2 0 0 1 0 4H9"/>' },
  { title: t('Secure checkout'), text: t('Encrypted card payments'), icon: '<path d="M12 3l8 3v6c0 4.5-3.4 8-8 9-4.6-1-8-4.5-8-9V6z"/><path d="M8.5 12l2.5 2.5 4.5-5"/>' },
  { title: t('Track every order'), text: t('Updates at each step'), icon: '<path d="M12 21s7-6.2 7-12a7 7 0 0 0-14 0c0 5.8 7 12 7 12z"/><circle cx="12" cy="9" r="2.5"/>' },
])

// ---- Categories ---------------------------------------------------------
const circleCategories = computed(() =>
  (props.featuredCategories.length ? props.featuredCategories : props.categories)
    .slice(0, 16)
    .map((category) => ({ ...category, name: String(category.name || ''), href: categoryHref(category), image: categoryImage(category) })),
)

const promoTiles = computed(() =>
  (props.featuredCategories.length ? props.featuredCategories : props.categories)
    .filter((category) => categoryImage(category))
    .slice(2, 7)
    .map((category) => ({ key: category.slug || category.id, href: categoryHref(category), image: categoryImage(category), title: category.name })),
)

// ---- Flash deals: countdown only from a real promotion end date ----------
const flashDeals = computed(() => dedupe(props.flashDeals).slice(0, 16))
const dealEnd = computed(() => {
  const ends = props.homepagePromotions
    .filter((promo) => promo?.type === 'flash_sale' && promo.end_at)
    .map((promo) => new Date(promo.end_at).getTime())
    .filter((time) => Number.isFinite(time) && time > Date.now())
  return ends.length ? Math.min(...ends) : null
})
const now = ref(Date.now())
const dealClock = computed(() => {
  if (!dealEnd.value) return null
  const diff = dealEnd.value - now.value
  if (diff <= 0) return null
  const pad = (n) => String(n).padStart(2, '0')
  return { h: pad(Math.floor(diff / 3600000)), m: pad(Math.floor((diff % 3600000) / 60000)), s: pad(Math.floor((diff % 60000) / 1000)) }
})

// ---- Feed tabs ----------------------------------------------------------
const tabSources = computed(() => [
  { key: 'for-you', label: t('For you'), products: dedupe(props.recommended), href: '/products' },
  { key: 'new', label: t('New in'), products: dedupe(props.newArrivals), href: '/products?sort=newest' },
  { key: 'best', label: t('Best sellers'), products: dedupe(props.bestSellers), href: '/products?sort=best_selling' },
  { key: 'trending', label: t('Trending'), products: dedupe(props.trending), href: '/products' },
  { key: 'value', label: t('Best value'), products: dedupe(props.bestValue), href: '/products?sort=price_asc' },
])
const feedTabs = computed(() => tabSources.value.filter((tab) => tab.products.length))
const activeTab = ref('for-you')
const activeSource = computed(() => feedTabs.value.find((tab) => tab.key === activeTab.value) || feedTabs.value[0])
// Fill whole rows at every breakpoint: the grid uses 2/3/4/6 columns, all divisors of 12.
const activeProducts = computed(() => {
  const list = activeSource.value?.products || []
  // 12 and 24 fill every breakpoint; below 12, a multiple of 6 still fills the 2/3/6-column rows.
  const full = list.length >= 24 ? 24 : list.length >= 12 ? 12 : list.length >= 6 ? 6 : list.length
  return list.slice(0, full)
})
const activeTabHref = computed(() => activeSource.value?.href || '/products')

// ---- Timers ---------------------------------------------------------------
let clockTimer = null
onMounted(() => {
  if (!reducedMotion && slides.value.length > 1) {
    slideTimer = setInterval(() => {
      if (!paused.value && !hovering.value && document.visibilityState === 'visible') go(1)
    }, 6000)
  } else if (reducedMotion) {
    paused.value = true
  }
  if (dealEnd.value) clockTimer = setInterval(() => { now.value = Date.now() }, 1000)
})
onBeforeUnmount(() => {
  clearInterval(slideTimer)
  clearInterval(clockTimer)
})
</script>

<style scoped>
.uae-scroll { scrollbar-width: none; }
.uae-scroll::-webkit-scrollbar { display: none; }
.bg-gradient-to-e { background-image: linear-gradient(to right, var(--tw-gradient-stops)); }
[dir='rtl'] .bg-gradient-to-e { background-image: linear-gradient(to left, var(--tw-gradient-stops)); }
.uae-fade-enter-active, .uae-fade-leave-active { transition: opacity 0.5s ease; }
.uae-fade-enter-from, .uae-fade-leave-to { opacity: 0; }
.uae-zoom { transition: transform 0.6s cubic-bezier(0.2, 0.8, 0.2, 1); }
.uae-tile { transition: transform 0.18s cubic-bezier(0.2, 0.8, 0.2, 1), box-shadow 0.18s; }
@media (hover: hover) and (pointer: fine) {
  
  .group:hover .uae-zoom { transform: scale(1.03); }
}
@media (prefers-reduced-motion: reduce) {
  .uae-fade-enter-active, .uae-fade-leave-active, .uae-zoom, .uae-tile { transition: none; }
}
.uae-service:nth-child(even) { border-inline-start: 1px solid #E2E2E5; padding-inline-start: 16px; }
.uae-service:nth-child(n + 3) { border-top: 1px solid #E2E2E5; }
@media (min-width: 1024px) {
  .uae-service:nth-child(n + 3) { border-top: 0; }
  .uae-service + .uae-service { border-inline-start: 1px solid #E2E2E5; padding-inline-start: 24px; }
}
</style>
