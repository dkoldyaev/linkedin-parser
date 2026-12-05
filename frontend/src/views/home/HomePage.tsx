import { type HomePageControllerProps, useHomePageController } from './useHomePageController';
import type { BoardColumn } from '../../types/models';
import BoardLayout from '../../components/layout/BoardLayout/BoardLayout';
import { countClosedToReject } from './homeClosedVacancies';
import HomeActionsBar from './actions/HomeActionsBar';
import HomeFilterSection from './filters/HomeFilterSection';
import HomeGuestBanner from './HomeGuestBanner';
import HomeHeaderSection from './header/HomeHeaderSection';
import HomeModalsContainer from './HomeModalsContainer';
import HomeToastNotification from './HomeToastNotification';
import { isGuestBannerVisible } from './homeGuestBannerVisibility';
import KanbanBoard from '../../components/kanban/KanbanBoard';
import NotFoundPage from '../NotFoundPage';
import React from 'react';
import { useTranslation } from '../../i18n/I18nContext';

export type HomePageProps = HomePageControllerProps;

export default function HomePage(props: HomePageProps): React.ReactElement {
  const { t } = useTranslation();
  const { user, onLogout, onUserUpdated, data, modals, actions } = useHomePageController(props, t);

  if (modals.isVacancyNotFound) {
    return <NotFoundPage showHeader />;
  }

  const handleColumnsUpdated = (newCols: BoardColumn[]) => {
    data.setColumns(newCols);
    void data.fetchVacancies();
  };

  const closedToReject = countClosedToReject(
    data.selectedClosed,
    data.vacancies,
    data.columns,
    data.hiddenVacancyIds,
  );
  const hasActions = actions.selectedIds.length > 0 || closedToReject > 0;
  const showGuestBanner = isGuestBannerVisible(
    user,
    data.vacancies.length,
    modals.guestBannerDismissed,
  );
  const subbar =
    hasActions || showGuestBanner ? (
      <>
        {hasActions && <HomeActionsBar actions={actions} closedToReject={closedToReject} />}
        <HomeGuestBanner
          user={user}
          vacancyCount={data.vacancies.length}
          guestBannerDismissed={modals.guestBannerDismissed}
          onDismiss={modals.dismissGuestBanner}
          onOpenAuth={() => modals.setIsGuestAuthModalOpen(true)}
        />
      </>
    ) : undefined;

  return (
    <BoardLayout
      header={
        <HomeHeaderSection
          user={user}
          search={data.search}
          onSearchChange={data.handleSearchChange}
          queueRemaining={data.queueRemaining}
          onOpenQueue={() => modals.setIsQueueOpen(true)}
          onAddVacanciesClick={modals.handleAddVacanciesClick}
          onRefresh={actions.handleRefreshVacancies}
          hasSelectedIds={actions.selectedIds.length > 0}
          onOpenGuestAuth={() => modals.setIsGuestAuthModalOpen(true)}
          onLogout={onLogout}
          vacancies={data.vacancies}
          onColumnsUpdated={handleColumnsUpdated}
          onUserUpdated={onUserUpdated}
        />
      }
      filterBar={<HomeFilterSection data={data} />}
      subbar={subbar}
    >
      <KanbanBoard
        vacancies={data.vacancies}
        columns={data.columns}
        onColumnsChange={handleColumnsUpdated}
        onCardClick={modals.handleCardClick}
        onStatusChange={actions.handleStatusChange}
        selectedIds={actions.selectedIds}
        onToggleSelect={actions.toggleSelect}
        onSetSelected={actions.setSelected}
        onStatusChangeMulti={actions.handleStatusChangeMulti}
        onReorder={actions.handleReorder}
        hiddenVacancyIds={data.hiddenVacancyIds}
      />

      <HomeModalsContainer
        modals={modals}
        data={data}
        actions={actions}
        onUserUpdated={onUserUpdated}
      />

      <HomeToastNotification toast={modals.toast} onDismiss={() => modals.setToast(null)} />
    </BoardLayout>
  );
}
