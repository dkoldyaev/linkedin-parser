import { Button, Icon } from '@blueprint/ui-kit';
import { Menu, X } from 'lucide-react';
import React from 'react';
import styles from './AppHeader.module.css';
import { useMenu } from '../menuContext';
import { useTranslation } from '../../../i18n/I18nContext';

/** Burger button that opens and closes the navigation drawer. */
export default function AppHeaderMenuToggle(): React.ReactElement {
  const { t } = useTranslation();
  const { open, toggle } = useMenu();

  return (
    <Button
      variant="ghost"
      size="icon"
      onClick={toggle}
      className={open ? `${styles.burger} ${styles.burgerOpen}` : styles.burger}
      aria-expanded={open}
      aria-label={t('nav.toggle_menu')}
    >
      <Icon icon={open ? X : Menu} size="md" />
    </Button>
  );
}
