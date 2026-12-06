import type { BillingOverview } from '../../services/billing.types';
import BillingPaymentsSection from './BillingPaymentsSection';
import BillingPlansSection from './BillingPlansSection';
import BillingQuotaSection from './BillingQuotaSection';
import React from 'react';

export interface BillingOverviewSectionsProps {
  overview: BillingOverview;
  buyingPlan: string | null;
  onBuy: (code: string) => void;
}

export default function BillingOverviewSections({
  overview,
  buyingPlan,
  onBuy,
}: BillingOverviewSectionsProps): React.ReactElement {
  return (
    <>
      <BillingQuotaSection quota={overview.quota} />
      {overview.quota.enabled && (
        <BillingPlansSection
          plans={overview.plans}
          gateway={overview.gateway}
          buyingPlan={buyingPlan}
          onBuy={onBuy}
        />
      )}
      <BillingPaymentsSection payments={overview.payments} />
    </>
  );
}
