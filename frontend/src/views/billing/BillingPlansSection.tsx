import { AlertBanner, Button, Text } from '@blueprint/ui-kit';
import { billingCardStyle, formatMoney } from './billingFormat';
import type { BillingPlan } from '../../services/billing.types';
import BillingSection from './BillingSection';
import React from 'react';
import { useTranslation } from '../../i18n/I18nContext';

export interface BillingPlansSectionProps {
  plans: BillingPlan[];
  gateway: string;
  buyingPlan: string | null;
  onBuy: (code: string) => void;
}

export default function BillingPlansSection({
  plans,
  gateway,
  buyingPlan,
  onBuy,
}: BillingPlansSectionProps): React.ReactElement {
  const { t, locale } = useTranslation();

  return (
    <BillingSection index="02" title={t('pages.billing.plans_title')}>
      {gateway === 'mock' && (
        <AlertBanner tone="warning" title={t('pages.billing.test_mode_title')}>
          {t('pages.billing.test_mode_text')}
        </AlertBanner>
      )}
      {plans.length === 0 && <Text tone="secondary">{t('pages.billing.no_plans')}</Text>}
      <div
        style={{
          display: 'grid',
          gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))',
          gap: 'var(--ui-space-3)',
        }}
      >
        {plans.map((plan) => (
          <div
            key={plan.code}
            style={{ ...billingCardStyle, padding: 'var(--ui-space-4)', gap: 'var(--ui-space-2)' }}
          >
            <Text variant="heading" weight="bold">
              {plan.title}
            </Text>
            <Text variant="title" weight="semibold">
              {formatMoney(plan.price, plan.currency, locale)}
            </Text>
            <Text tone="secondary">
              {t('pages.billing.plan_terms', { scorings: plan.scorings, days: plan.period_days })}
            </Text>
            <Text variant="caption" tone="muted">
              {t('pages.billing.plan_unit_price', {
                price: formatMoney(Math.round(plan.price / plan.scorings), plan.currency, locale),
              })}
            </Text>
            <Button
              variant="primary"
              loading={buyingPlan === plan.code}
              disabled={buyingPlan !== null}
              onClick={() => onBuy(plan.code)}
            >
              {t('pages.billing.buy')}
            </Button>
          </div>
        ))}
      </div>
    </BillingSection>
  );
}
