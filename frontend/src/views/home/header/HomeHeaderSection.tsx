import type { BoardColumn, User, Vacancy } from '../../../types/models';
import React, { useState } from 'react';
import AppHeader from '../../../components/layout/AppHeader/AppHeader';
import HomeExtensionDownloadButton from '../../../components/common/HomeExtensionDownloadButton';
import HomeGuestPromotionButton from './HomeGuestPromotionButton';
import HomePrimaryActions from './HomePrimaryActions';
import HomeSearchBar from './HomeSearchBar';
import SettingsModal from '../../../components/SettingsModal/SettingsModal';
import { useTranslation } from '../../../i18n/I18nContext';

export interface HomeHeaderSectionProps {
  user?: User | null;
  search: string;
  onSearchChange: (val: string) => void;
  onSearchSubmit?: (val: string) => void;
  queueRemaining?: number;
  onOpenQueue: () => void;
  onAddVacanciesClick: () => void;
  onRefresh: () => void;
  hasSelectedIds: boolean;
  onOpenGuestAuth: () => void;
  onLogout?: () => void;
  vacancies: Vacancy[];
  onColumnsUpdated: (columns: BoardColumn[]) => void;
  onUserUpdated?: (user: User) => void;
}

export default function HomeHeaderSection(props: HomeHeaderSectionProps): React.ReactElement {
  const { t } = useTranslation();
  const [isSettingsOpen, setIsSettingsOpen] = useState(false);

  return (
    <>
      <AppHeader
        user={props.user}
        search={
          <HomeSearchBar
            search={props.search}
            onSearchChange={props.onSearchChange}
            onSearchSubmit={props.onSearchSubmit}
          />
        }
        actions={
          <>
            <HomeGuestPromotionButton
              isAnonymous={props.user?.is_anonymous}
              onOpenGuestAuth={props.onOpenGuestAuth}
            />
            <HomeExtensionDownloadButton />
            <HomePrimaryActions
              onRefresh={props.onRefresh}
              queueRemaining={props.queueRemaining}
              onOpenQueue={props.onOpenQueue}
              onAddVacanciesClick={props.onAddVacanciesClick}
            />
          </>
        }
        onSettingsClick={() => setIsSettingsOpen(true)}
        settingsLabel={t('nav.settings')}
        onLogout={props.onLogout}
      />

      <SettingsModal
        isOpen={isSettingsOpen}
        onClose={() => setIsSettingsOpen(false)}
        vacancies={props.vacancies}
        onColumnsUpdated={props.onColumnsUpdated}
        onUserUpdated={props.onUserUpdated}
      />
    </>
  );
}
