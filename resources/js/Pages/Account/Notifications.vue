<template>
  <StorefrontLayout>
    <div class="space-y-5 pb-10 sm:space-y-8">
      <PageHeader :title="t('Notifications')" :text="t('Order, payment and delivery updates.')" back-href="/account" :back-label="t('Account')" />

      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="text-sm text-slate-500">
          {{ unreadCount ? t(':count unread', { count: unreadCount }) : t('You are up to date.') }}
        </div>
        <div class="flex items-center gap-2">
          <button
            type="button"
            class="inline-flex min-h-11 items-center justify-center rounded-lg bg-ink px-4 text-xs font-bold text-white transition hover:bg-ink"
            :class="{ 'cursor-not-allowed opacity-60': !unreadCount }"
            :disabled="!unreadCount"
            @click="markAllRead"
          >
            Mark all read
          </button>
        </div>
      </div>

      <div v-if="notifications.length" class="space-y-3">
        <article
          v-for="notification in notifications"
          :key="notification.id"
          class="flex flex-wrap items-start justify-between gap-4 rounded-xl border p-4 text-sm sm:p-5"
          :class="notification.read_at ? 'border-line bg-white' : 'border-line bg-surface'"
        >
          <div class="min-w-0 flex-1 space-y-2">
            <div class="flex flex-wrap items-center gap-2">
              <span
                class="rounded-lg px-2.5 py-1 text-xs font-bold"
                :class="notification.read_at ? 'bg-slate-100 text-slate-500' : 'bg-ink text-white'"
              >
                {{ notification.read_at ? t('Read') : t('New') }}
              </span>
              <span class="text-xs font-semibold text-slate-400">{{ formatDate(notification.created_at) }}</span>
            </div>
            <p class="text-base font-bold tracking-tight text-slate-900">{{ notification.title }}</p>
            <p class="text-sm leading-6 text-slate-600">{{ notification.body }}</p>
            <a
              v-if="notification.action_url"
              :href="notification.action_url"
              class="inline-flex min-h-10 items-center gap-1 rounded-lg border border-line bg-white px-3 text-xs font-semibold text-slate-900 transition hover:border-slate-300"
            >
              {{ notification.action_label || t('View details') }}
              <svg viewBox="0 0 20 20" class="h-3.5 w-3.5" fill="currentColor">
                <path d="M7 5l5 5-5 5" />
              </svg>
            </a>
          </div>

          <div class="flex items-center gap-2">
            <button
              v-if="!notification.read_at"
              type="button"
              class="inline-flex min-h-10 items-center justify-center rounded-lg border border-line bg-white px-3 text-xs font-semibold text-slate-700 transition hover:border-slate-300 hover:text-slate-900"
              @click="markRead(notification.id)"
            >
              Mark read
            </button>
          </div>
        </article>
      </div>
      <div v-else class="rounded-xl border border-line bg-surface p-6 text-sm text-slate-500">
        {{ t('No notifications yet. We will alert you when something needs attention.') }}
      </div>
    </div>
  </StorefrontLayout>
</template>

<script setup>
import PageHeader from '@/Components/PageHeader.vue'
import { useTranslations } from '@/i18n'

const { t } = useTranslations()
import { Link, router } from '@inertiajs/vue3'
import StorefrontLayout from '@/Layouts/StorefrontLayout.vue'

const props = defineProps({
  notifications: { type: Array, default: () => [] },
  unreadCount: { type: Number, default: 0 },
})

const markRead = (id) => {
  router.post(`/account/notifications/${id}/read`, {}, { preserveScroll: true })
}

const markAllRead = () => {
  router.post('/account/notifications/read-all', {}, { preserveScroll: true })
}

const formatDate = (value) => {
  if (! value) {
    return ''
  }
  return new Date(value).toLocaleString()
}
</script>
