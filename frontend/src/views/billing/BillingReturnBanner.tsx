import { AlertBanner } from '@blueprint/ui-kit';
import type { BillingPayment } from '../../services/billing.types';
import React from 'react';
import { useTranslation } from '../../i18n/I18nContext';

const RETURN_TITLE: Record<BillingPayment['status'], string> = {
  paid: 'pages.billing.return_paid',
  pending: 'pages.billing.return_pending',
  failed: 'pages.billing.return_failed',
  canceled: 'pages.billing.return_canceled',
};

const RETURN_TONE: Record<BillingPayment['status'], 'success' | 'info' | 'danger'> = {
  paid: 'success',
  pending: 'info',
  failed: 'danger',
  canceled: 'danger',
};

export interface BillingReturnBannerProps {
  payment: BillingPayment;
  onDismiss: () => void;
}

export default function BillingReturnBanner({
  payment,
  onDismiss,
}: BillingReturnBannerProps): React.ReactElement {
  const { t } = useTranslation();

  return (
    <AlertBanner
      tone={RETURN_TONE[payment.status]}
      title={t(RETURN_TITLE[payment.status])}
      onDismiss={onDismiss}
      dismissLabel="×"
    >
      {payment.status === 'paid'
        ? t('pages.billing.return_paid_text', { scorings: payment.scorings })
        : null}
    </AlertBanner>
  );
}
