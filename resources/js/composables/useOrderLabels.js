import { useTranslations } from '@/i18n'

const ORDER = {
  pending: 'Pending',
  paid: 'Paid',
  fulfilling: 'Preparing',
  fulfilled: 'Delivered',
  cancelled: 'Cancelled',
  refunded: 'Refunded',
}

const PAYMENT = {
  unpaid: 'Not paid',
  pending: 'Pending',
  paid: 'Paid',
  failed: 'Failed',
  refunded: 'Refunded',
  partially_refunded: 'Partly refunded',
}

// Raw status codes come from the server; customers see them in their language.
export const useOrderLabels = () => {
  const { t } = useTranslations()
  const label = (map, value) => t(map[value] ?? String(value ?? '').replaceAll('_', ' '))

  return {
    orderStatusLabel: (value) => label(ORDER, value),
    paymentStatusLabel: (value) => label(PAYMENT, value),
  }
}
