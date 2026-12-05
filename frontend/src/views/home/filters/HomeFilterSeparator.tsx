import React from 'react';
import styles from './HomeFilterSection.module.css';
import { Text } from '@blueprint/ui-kit';

/** Decorative “/” between filter groups. */
export default function HomeFilterSeparator(): React.ReactElement {
  return (
    <Text as="span" variant="mono" tone="muted" className={styles.separator} aria-hidden="true">
      /
    </Text>
  );
}
