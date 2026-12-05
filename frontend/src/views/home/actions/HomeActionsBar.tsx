import HomeBulkActionsBar from './HomeBulkActionsBar';
import HomeMoveClosedButton from './HomeMoveClosedButton';
import React from 'react';
import styles from './HomeActionsBar.module.css';
import { useTranslation } from '../../../i18n/I18nContext';
import type { useVacancyBoardActions } from '../useVacancyBoardActions';

export interface HomeActionsBarProps {
  actions: ReturnType<typeof useVacancyBoardActions>;
  /** Closed vacancies not yet in “Rejected”; > 0 shows “Move all to Rejected”. */
  closedToReject: number;
}

/** Board actions row: selected-cards actions on the left, filter-driven actions on the right. */
export default function HomeActionsBar({
  actions,
  closedToReject,
}: HomeActionsBarProps): React.ReactElement {
  const { t } = useTranslation();

  return (
    <div role="toolbar" aria-label={t('kanban.bulk_actions_label')} className={styles.bar}>
      {actions.selectedIds.length > 0 && <HomeBulkActionsBar actions={actions} />}
      {closedToReject > 0 && (
        <div className={styles.trailing}>
          <HomeMoveClosedButton
            nonRejectedClosedCount={closedToReject}
            isMovingAllRejected={actions.isMovingAllRejected}
            onMoveAllClosedToRejected={actions.handleMoveAllClosedToRejected}
          />
        </div>
      )}
    </div>
  );
}
