import { StatusDot, TableHeader, Text } from '@blueprint/ui-kit';
import { billingCardStyle } from './billingFormat';
import React from 'react';

export interface BillingSectionProps {
  index: string;
  title: string;
  children: React.ReactNode;
}

export default function BillingSection({
  index,
  title,
  children,
}: BillingSectionProps): React.ReactElement {
  return (
    <section style={billingCardStyle}>
      <TableHeader size="sm">
        <Text as="span" variant="mono" weight="semibold" tone="accent">
          [ {index} ]
        </Text>
        <StatusDot tone="accent" size="md" />
        <Text as="span" variant="mono-label" weight="semibold" tone="primary" truncate>
          {title}
        </Text>
      </TableHeader>
      <div
        style={{
          padding: 'var(--ui-space-4)',
          display: 'flex',
          flexDirection: 'column',
          gap: 'var(--ui-space-3)',
        }}
      >
        {children}
      </div>
    </section>
  );
}
