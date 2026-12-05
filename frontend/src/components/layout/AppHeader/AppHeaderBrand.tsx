import { Link } from 'react-router-dom';
import React from 'react';
import styles from './AppHeader.module.css';
import { Text } from '@blueprint/ui-kit';
import { useTranslation } from '../../../i18n/I18nContext';

/** Logo mark with the product title; links to the board. */
export default function AppHeaderBrand(): React.ReactElement {
  const { t } = useTranslation();

  return (
    <Link to="/" className={styles.brand}>
      <span className={styles.brandIcon}>
        <span className={styles.brandMark} aria-hidden="true" />
      </span>
      <span className={styles.brandText}>
        <Text as="h1" variant="mono-label" className={styles.brandTitle}>
          {t('nav.title')}
        </Text>
        <Text as="p" variant="caption" tone="muted" className={styles.brandSubtitle}>
          {t('nav.subtitle')}
        </Text>
      </span>
    </Link>
  );
}
