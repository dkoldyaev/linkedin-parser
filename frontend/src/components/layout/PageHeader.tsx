import React, { useState } from 'react';
import AppHeader from './AppHeader/AppHeader';
import HomeExtensionDownloadButton from '../common/HomeExtensionDownloadButton';
import LoginModal from '../LoginModal/LoginModal';
import SettingsModal from '../SettingsModal/SettingsModal';
import type { User } from '../../types/models';
import { useTranslation } from '../../i18n/I18nContext';

export interface PageHeaderProps {
  user?: User | null;
  onLogout?: () => void;
  onUserUpdated?: (user: User) => void;
}

/** Header for pages other than the board (the board renders its own header with search). */
export default function PageHeader({
  user,
  onLogout,
  onUserUpdated,
}: PageHeaderProps): React.ReactElement {
  const { t } = useTranslation();
  const [isSettingsOpen, setIsSettingsOpen] = useState(false);
  const [isLoginModalOpen, setIsLoginModalOpen] = useState(false);

  const handleLoginSuccess = (updatedUser: User) => {
    setIsLoginModalOpen(false);
    onUserUpdated?.(updatedUser);
  };

  return (
    <>
      <AppHeader
        user={user}
        actions={user ? <HomeExtensionDownloadButton /> : null}
        onSettingsClick={user ? () => setIsSettingsOpen(true) : undefined}
        settingsLabel={t('nav.settings_btn')}
        onLogin={() => setIsLoginModalOpen(true)}
        onLogout={onLogout}
      />
      {user && (
        <>
          <SettingsModal
            isOpen={isSettingsOpen}
            onClose={() => setIsSettingsOpen(false)}
            onUserUpdated={onUserUpdated}
          />
          {isLoginModalOpen && (
            <LoginModal
              isOpen={isLoginModalOpen}
              onClose={() => setIsLoginModalOpen(false)}
              onLoginSuccess={handleLoginSuccess}
              isGuestPromotion
            />
          )}
        </>
      )}
    </>
  );
}
