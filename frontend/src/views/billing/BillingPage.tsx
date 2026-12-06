import { AlertBanner, PageLayout, Text } from '@blueprint/ui-kit';
import BillingOverviewSections from './BillingOverviewSections';
import BillingReturnBanner from './BillingReturnBanner';
import React from 'react';
import { useAuth } from '../../components/layout/AppShell';
import { useBilling } from './useBilling';
import { useTranslation } from '../../i18n/I18nContext';

export default function BillingPage(): React.ReactElement {
  const { user } = useAuth();
  const { t, locale } = useTranslation();
  const { overview, loading, error, buyingPlan, buy, returnedPayment, dismissReturn } = useBilling(
    Boolean(user),
  );

  return (
    <PageLayout gridDeps={[locale]} className="billing-page">
      <div
        style={{
          padding: 'var(--ui-space-4)',
          maxWidth: '960px',
          margin: '0 auto',
          width: '100%',
          display: 'flex',
          flexDirection: 'column',
          gap: 'var(--ui-space-6)',
        }}
      >
        <Text variant="heading" weight="bold">
          {t('pages.billing.title')}
        </Text>
        {!user && <Text tone="secondary">{t('pages.billing.login_required')}</Text>}
        {returnedPayment && (
          <BillingReturnBanner payment={returnedPayment} onDismiss={dismissReturn} />
        )}
        {error && (
          <AlertBanner tone="danger" title={t('common.error')}>
            {error}
          </AlertBanner>
        )}
        {loading && <Text tone="muted">…</Text>}
        {overview && (
          <BillingOverviewSections overview={overview} buyingPlan={buyingPlan} onBuy={buy} />
        )}
      </div>
    </PageLayout>
  );
}
