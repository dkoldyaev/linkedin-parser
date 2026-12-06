import type { BillingQuota } from '../../services/billing.types';
import BillingSection from './BillingSection';
import { formatDateTime } from './billingFormat';
import React from 'react';
import { Text } from '@blueprint/ui-kit';
import { useTranslation } from '../../i18n/I18nContext';

export interface BillingQuotaSectionProps {
  quota: BillingQuota;
}

export default function BillingQuotaSection({
  quota,
}: BillingQuotaSectionProps): React.ReactElement {
  const { t, locale } = useTranslation();

  if (quota.unlimited) {
    return (
      <BillingSection index="01" title={t('pages.billing.quota_title')}>
        <Text>
          {quota.enabled ? t('pages.billing.unlimited_admin') : t('pages.billing.billing_disabled')}
        </Text>
      </BillingSection>
    );
  }

  return (
    <BillingSection index="01" title={t('pages.billing.quota_title')}>
      <Text variant="display" weight="bold">
        {quota.remaining ?? '∞'}
      </Text>
      <Text tone="secondary">{t('pages.billing.remaining_total')}</Text>
      <Text>
        {t('pages.billing.free_today', {
          left: quota.free_remaining_today,
          total: quota.free_per_day,
        })}
      </Text>
      <Text variant="caption" tone="muted">
        {t('pages.billing.free_resets', { date: formatDateTime(quota.free_resets_at, locale) })}
      </Text>
      {quota.grants.map((g) => (
        <Text key={`${g.plan}-${g.valid_until}`}>
          {t('pages.billing.grant_line', {
            plan: g.plan,
            left: g.scorings_remaining,
            total: g.scorings_total,
            date: formatDateTime(g.valid_until, locale),
          })}
        </Text>
      ))}
    </BillingSection>
  );
}
