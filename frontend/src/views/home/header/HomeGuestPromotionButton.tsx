import { Button, Icon } from '@blueprint/ui-kit';
import { APP_HEADER_MOBILE_QUERY } from '../../../components/layout/AppHeader/appHeaderMedia';
import { LogIn } from 'lucide-react';
import React from 'react';
import { useMatchMedia } from '../../../utils/useMatchMedia';
import { useTranslation } from '../../../i18n/I18nContext';

export interface HomeGuestPromotionButtonProps {
  isAnonymous?: boolean;
  onOpenGuestAuth: () => void;
}

const LOGIN_ICON = <Icon icon={LogIn} size="xs" />;

export default function HomeGuestPromotionButton({
  isAnonymous,
  onOpenGuestAuth,
}: HomeGuestPromotionButtonProps): React.ReactElement | null {
  const { t } = useTranslation();
  const isMobile = useMatchMedia(APP_HEADER_MOBILE_QUERY);

  if (!isAnonymous) return null;

  if (isMobile) {
    return (
      <Button
        variant="secondary"
        size="icon"
        onClick={onOpenGuestAuth}
        title={t('auth.save_progress_btn')}
        aria-label={t('auth.save_progress_btn')}
      >
        {LOGIN_ICON}
      </Button>
    );
  }

  return (
    <Button variant="secondary" size="md" onClick={onOpenGuestAuth} startIcon={LOGIN_ICON}>
      {t('auth.save_progress_btn')}
    </Button>
  );
}
