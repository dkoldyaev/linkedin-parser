import { Badge, Text } from '@blueprint/ui-kit';
import { formatDateTime, formatMoney } from './billingFormat';
import type { BillingPayment } from '../../services/billing.types';
import BillingSection from './BillingSection';
import React from 'react';
import { useTranslation } from '../../i18n/I18nContext';

const STATUS_LABEL: Record<BillingPayment['status'], string> = {
  paid: 'pages.billing.status_paid',
  pending: 'pages.billing.status_pending',
  failed: 'pages.billing.status_failed',
  canceled: 'pages.billing.status_canceled',
};

const STATUS_TONE: Record<BillingPayment['status'], 'success' | 'warning' | 'danger' | 'muted'> = {
  paid: 'success',
  pending: 'warning',
  failed: 'danger',
  canceled: 'muted',
};

export interface BillingPaymentsSectionProps {
  payments: BillingPayment[];
}

export default function BillingPaymentsSection({
  payments,
}: BillingPaymentsSectionProps): React.ReactElement | null {
  const { t, locale } = useTranslation();
  if (payments.length === 0) return null;

  return (
    <BillingSection index="03" title={t('pages.billing.payments_title')}>
      {payments.map((p) => (
        <div
          key={p.id}
          style={{
            display: 'flex',
            gap: 'var(--ui-space-3)',
            alignItems: 'center',
            flexWrap: 'wrap',
          }}
        >
          <Badge tone={STATUS_TONE[p.status]}>{t(STATUS_LABEL[p.status])}</Badge>
          <Text variant="mono">{p.plan}</Text>
          <Text>{formatMoney(p.amount, p.currency, locale)}</Text>
          <Text variant="caption" tone="muted">
            {formatDateTime(p.created_at, locale)} · {p.gateway}
          </Text>
        </div>
      ))}
    </BillingSection>
  );
}
