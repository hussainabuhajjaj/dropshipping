<template>
  <StorefrontLayout>
    <div class="space-y-10 pb-10">
      <PageHeader :title="user.name ? t('Hello, :name', { name: user.name }) : t('Account')" :text="user.email">
        <Link :href="route('logout')" method="post" as="button" class="btn-ghost -mx-4">{{ t('Sign out') }}</Link>
      </PageHeader>

      <p v-if="flashSuccess" role="status" class="border-s-4 border-emerald-600 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ flashSuccess }}</p>

      <div class="grid gap-10 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)] lg:gap-16">
        <nav :aria-label="t('Account')">
          <Link
            v-for="item in links"
            :key="item.href"
            :href="item.href"
            class="group flex min-h-14 items-center justify-between gap-4 border-b border-line text-base font-semibold text-ink"
          >
            <span class="group-hover:underline">{{ item.label }}</span>
            <span class="flex items-center gap-3">
              <span v-if="item.count" class="tabular-nums text-slate-600">{{ item.count }}</span>
              <svg viewBox="0 0 24 24" class="h-4 w-4 text-slate-500 rtl:rotate-180" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
            </span>
          </Link>
        </nav>

        <div class="space-y-12">
          <section v-if="orders.length" aria-labelledby="recent-orders">
            <h2 id="recent-orders" class="text-xl font-bold text-ink">{{ t('Recent orders') }}</h2>
            <Link
              v-for="order in orders.slice(0, 3)"
              :key="order.id"
              :href="`/orders/${order.id}`"
              class="group flex min-h-16 items-center justify-between gap-4 border-b border-line py-3"
            >
              <span class="min-w-0">
                <span class="block truncate font-semibold text-ink group-hover:underline" dir="ltr">#{{ order.number }}</span>
                <span class="block text-sm text-slate-600">{{ formatDate(order.placed_at) }} · {{ orderStatusLabel(order.status) }}</span>
              </span>
              <span class="shrink-0 font-bold tabular-nums text-ink">{{ formatCurrency(Number(order.grand_total), order.currency) }}</span>
            </Link>
          </section>

          <section aria-labelledby="profile-details">
            <h2 id="profile-details" class="text-xl font-bold text-ink">{{ t('Profile details') }}</h2>
            <form class="mt-4 grid gap-4 sm:grid-cols-2" @submit.prevent="updateProfile">
              <div>
                <label for="profile-name" class="text-sm font-medium text-slate-700">{{ t('Name') }}</label>
                <input id="profile-name" v-model="profileForm.name" type="text" autocomplete="name" class="input-base mt-1" />
                <p v-if="profileForm.errors.name" class="mt-1 text-sm text-red-700">{{ profileForm.errors.name }}</p>
              </div>
              <div>
                <label for="profile-email" class="text-sm font-medium text-slate-700">{{ t('Email') }}</label>
                <input id="profile-email" v-model="profileForm.email" type="email" autocomplete="email" class="input-base mt-1" />
                <p v-if="profileForm.errors.email" class="mt-1 text-sm text-red-700">{{ profileForm.errors.email }}</p>
              </div>
              <button type="submit" class="btn-primary justify-self-start" :disabled="profileForm.processing">
                {{ profileForm.processing ? t('Saving...') : t('Save profile') }}
              </button>
            </form>
          </section>

          <section aria-labelledby="guest-orders">
            <h2 id="guest-orders" class="text-xl font-bold text-ink">{{ t('Link past guest orders') }}</h2>
            <p class="mt-1 text-sm text-slate-600">{{ t('We look for orders placed with :email before you had an account.', { email: claimOrdersForm.email }) }}</p>
            <form class="mt-4 space-y-3" @submit.prevent="claimOrders">
              <div class="max-w-xs">
                <label for="claim-phone" class="text-sm font-medium text-slate-700">{{ t('Last 4 digits of your phone (optional)') }}</label>
                <input id="claim-phone" v-model="claimOrdersForm.phone_last4" type="text" inputmode="numeric" maxlength="4" class="input-base mt-1" />
              </div>
              <p v-for="error in claimOrdersForm.errors" :key="error" class="text-sm text-red-700">{{ error }}</p>
              <button type="submit" class="btn-secondary" :disabled="claimOrdersForm.processing">
                {{ claimOrdersForm.processing ? t('Linking...') : t('Link orders') }}
              </button>
            </form>
          </section>

          <section id="delete-account" aria-labelledby="delete-title" class="border-t border-line pt-8">
            <h2 id="delete-title" class="text-xl font-bold text-ink">{{ t('Delete account') }}</h2>
            <p class="mt-1 text-sm text-slate-600">{{ t('Your name, email address and phone number are erased and you are signed out. Orders and payments are kept for accounting. This cannot be undone.') }}</p>
            <form class="mt-4 space-y-3" @submit.prevent="deleteAccount">
              <label for="delete-confirm-email" class="block text-sm font-medium text-slate-700">{{ t('Type your email address to confirm') }}</label>
              <input id="delete-confirm-email" v-model="deleteForm.confirm_email" type="email" autocomplete="off" :placeholder="user.email" class="input-base" />
              <p v-if="deleteForm.errors.confirm_email" class="text-sm text-red-700">{{ deleteForm.errors.confirm_email }}</p>
              <button type="submit" class="btn-secondary text-red-700" :disabled="deleteForm.processing || ! deleteForm.confirm_email">{{ t('Delete my account') }}</button>
            </form>
          </section>
        </div>
      </div>
    </div>
  </StorefrontLayout>
</template>

<script setup>
import { Link, useForm, usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import { useTranslations } from '@/i18n'
import { useOrderLabels } from '@/composables/useOrderLabels.js'
import { useUserPreferences } from '@/composables/useUserPreferences.js'
import PageHeader from '@/Components/PageHeader.vue'
import StorefrontLayout from '@/Layouts/StorefrontLayout.vue'

const props = defineProps({
  user: { type: Object, required: true },
  addresses: { type: Array, default: () => [] },
  paymentMethods: { type: Array, default: () => [] },
  orders: { type: Array, default: () => [] },
  refunds: { type: Array, default: () => [] },
  giftCards: { type: Array, default: () => [] },
  savedCoupons: { type: Array, default: () => [] },
  availableCoupons: { type: Array, default: () => [] },
})

const page = usePage()
const { t } = useTranslations()
const { formatCurrency } = useUserPreferences()
const { orderStatusLabel } = useOrderLabels()
const flashSuccess = computed(() => page.props.flash?.success || null)

const links = computed(() => [
  { href: '/account/orders', label: t('My orders'), count: props.orders.length },
  { href: '/orders/track', label: t('Track order') },
  { href: '/account/addresses', label: t('Addresses'), count: props.addresses.length },
  { href: '/account/payments', label: t('Payment methods'), count: props.paymentMethods.length },
  { href: '/account/wallet', label: t('Gift cards and coupons'), count: props.giftCards.length + props.savedCoupons.length },
  { href: '/account/wishlist', label: t('Wishlist'), count: Number(page.props.wishlist?.count ?? 0) },
  { href: '/account/refunds', label: t('Refunds'), count: props.refunds.length },
  { href: '/account/notifications', label: t('Notifications') },
  { href: '/support', label: t('Support') },
])

const profileForm = useForm({
  name: props.user.name || '',
  email: props.user.email || '',
})

const claimOrdersForm = useForm({
  email: props.user.email || '',
  phone_last4: '',
})

const updateProfile = () => {
  profileForm.patch('/profile', { preserveScroll: true })
}

const claimOrders = () => {
  claimOrdersForm.post('/account/claim-orders', {
    preserveScroll: true,
    onSuccess: () => claimOrdersForm.reset('phone_last4'),
  })
}

// Typed email instead of a password: customers who sign in with Google, Facebook or Apple never set one.
const deleteForm = useForm({
  confirm_email: '',
})

const deleteAccount = () => {
  if (! window.confirm(t('Delete your account permanently?'))) {
    return
  }
  deleteForm.delete('/profile', { preserveScroll: true })
}

const formatDate = (value) => (value ? new Date(value).toLocaleDateString(page.props.locale) : '-')
</script>
