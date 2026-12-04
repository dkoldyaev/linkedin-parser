import { Button, Icon } from '@blueprint/ui-kit';
import AppHeaderBrand from './AppHeaderBrand';
import AppHeaderMenuToggle from './AppHeaderMenuToggle';
import AppHeaderUserMenu from './AppHeaderUserMenu';
import React from 'react';
import { Settings } from 'lucide-react';
import styles from './AppHeader.module.css';
import ThemeToggle from '../ThemeToggle';
import type { User } from '../../types/models';
import { useTranslation } from '../../i18n/I18nContext';

export interface AppHeaderProps {
  user?: User | null;
  /** Centered search slot; on narrow screens it takes the whole bar while focused. */
  search?: React.ReactNode;
  /** Page-specific controls rendered before the common ones (theme, settings, user, menu). */
  actions?: React.ReactNode;
  onSettingsClick?: () => void;
  settingsLabel?: string;
  /** Shown as a sign-in button for anonymous users; omitted → no button. */
  onLogin?: () => void;
  onLogout?: () => void;
}

/** Application top bar: brand, optional search, page actions, theme, settings, user and drawer toggle. */
export default function AppHeader({
  user,
  search,
  actions,
  onSettingsClick,
  settingsLabel,
  onLogin,
  onLogout,
}: AppHeaderProps): React.ReactElement {
  const { t } = useTranslation();
  const resolvedSettingsLabel = settingsLabel ?? t('nav.settings');

  return (
    <header className={styles.header}>
      <AppHeaderBrand />

      {search !== undefined && <div className={styles.center}>{search}</div>}

      <div className={styles.actions}>
        {actions}

        <ThemeToggle variant="ghost" />

        {onSettingsClick !== undefined && (
          <Button
            variant="ghost"
            size="icon"
            onClick={onSettingsClick}
            className={styles.settingsBtn}
            title={resolvedSettingsLabel}
            aria-label={resolvedSettingsLabel}
          >
            <Icon icon={Settings} size="sm" />
          </Button>
        )}

        {user && <AppHeaderUserMenu user={user} onLogin={onLogin} onLogout={onLogout} />}

        <AppHeaderMenuToggle />
      </div>
    </header>
  );
}
