import { Button, Icon, Text } from '@blueprint/ui-kit';
import AppHeaderAvatar from './AppHeaderAvatar';
import AppHeaderLoginButton from './AppHeaderLoginButton';
import { LogOut } from 'lucide-react';
import React from 'react';
import styles from './AppHeader.module.css';
import type { User } from '../../../types/models';
import { useTranslation } from '../../../i18n/I18nContext';

export interface AppHeaderUserMenuProps {
  user: User;
  onLogin?: () => void;
  onLogout?: () => void;
}

/** Signed-in user badge (avatar, name, sign-out) or a sign-in button for anonymous users. */
export default function AppHeaderUserMenu({
  user,
  onLogin,
  onLogout,
}: AppHeaderUserMenuProps): React.ReactElement | null {
  const { t } = useTranslation();

  if (user.is_anonymous) {
    return onLogin ? <AppHeaderLoginButton onLogin={onLogin} /> : null;
  }

  const logoutLabel = t('auth.logout');

  return (
    <span className={styles.userBadge}>
      <AppHeaderAvatar user={user} />
      <Text as="span" variant="mono" className={styles.userName} title={user.email ?? user.name}>
        {user.name || user.email}
      </Text>
      {onLogout && (
        <Button
          variant="ghost"
          size="icon"
          tone="danger"
          onClick={onLogout}
          title={logoutLabel}
          aria-label={logoutLabel}
        >
          <Icon icon={LogOut} size="xs" />
        </Button>
      )}
    </span>
  );
}
