import { Button, Icon } from '@blueprint/ui-kit';
import { LogIn } from 'lucide-react';
import React from 'react';
import styles from './AppHeader.module.css';
import { useTranslation } from '../../../i18n/I18nContext';

export interface AppHeaderLoginButtonProps {
  onLogin: () => void;
}

/** Sign-in button shown to anonymous users; the label collapses on narrow screens. */
export default function AppHeaderLoginButton({
  onLogin,
}: AppHeaderLoginButtonProps): React.ReactElement {
  const { t } = useTranslation();
  const label = t('auth.login_btn');

  return (
    <Button
      variant="secondary"
      size="md"
      onClick={onLogin}
      title={label}
      startIcon={<Icon icon={LogIn} size="sm" />}
    >
      <span className={styles.collapsibleText}>{label}</span>
    </Button>
  );
}
