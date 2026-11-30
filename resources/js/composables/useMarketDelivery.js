import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { useTranslations } from '@/i18n'

/**
 * Delivery facts for the storefront market the customer chose.
 *
 * Source: config/markets.php → markets.<id>.delivery, shared as page.props.market.delivery.
 *
 * - `isCi` is true for Côte d'Ivoire. CI components keep their original wording
 *   (and its French translations) exactly as before.
 * - Any other market (UAE today) gets copy built from its config. A missing
 *   window means "not promised yet": callers fall back to "confirmed at checkout"
 *   wording instead of inventing a delivery time.
 * - `hasMarket` is false while the customer has not chosen a market.
 */
export function useMarketDelivery() {
  const page = usePage()
  const { t } = useTranslations()

  const marketId = computed(() => page.props.market?.id ?? null)
  const config = computed(() => page.props.market?.delivery ?? null)

  const hasMarket = computed(() => marketId.value !== null)
  const isCi = computed(() => marketId.value === 'ci')
  // Any chosen market other than CI uses config-driven copy.
  const usesMarketCopy = computed(() => hasMarket.value && !isCi.value)

  const region = computed(() => (config.value?.region ? t(config.value.region) : ''))

  const dispatchWindow = computed(() => {
    const value = config.value?.dispatch_window
    return value ? t(value) : ''
  })

  const deliveryWindow = computed(() => {
    // CI keeps honouring the storefront "delivery_window" site setting.
    const value = isCi.value
      ? (page.props.site?.delivery_window || config.value?.delivery_window)
      : config.value?.delivery_window
    return value ? t(value) : ''
  })

  const customsApplies = computed(() => Boolean(config.value?.customs))

  return {
    marketId,
    hasMarket,
    isCi,
    usesMarketCopy,
    region,
    dispatchWindow,
    deliveryWindow,
    customsApplies,
  }
}
