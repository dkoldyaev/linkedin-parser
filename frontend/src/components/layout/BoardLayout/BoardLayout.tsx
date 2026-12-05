import { useBlueprintGrid, useGridScroll } from '@blueprint/ui-kit';
import GridSnapSection from './GridSnapSection';
import React from 'react';
import styles from './BoardLayout.module.css';
import { useTranslation } from '../../../i18n/I18nContext';

export interface BoardLayoutProps {
  header: React.ReactNode;
  filterBar?: React.ReactNode;
  /** Row under the filters (bulk actions, guest banner); omitted → not rendered. */
  subbar?: React.ReactNode;
  children: React.ReactNode;
}

/** Full-viewport shell of the board page: header, filter row, optional sub-bar and a grid-snapped workspace. */
export default function BoardLayout({
  header,
  filterBar,
  subbar,
  children,
}: BoardLayoutProps): React.ReactElement {
  const { t } = useTranslation();
  const rootRef = useBlueprintGrid<HTMLDivElement>();
  const handleGridScroll = useGridScroll();

  return (
    <div ref={rootRef} className={`${styles.root} bp-page`}>
      {header}
      {filterBar !== undefined && (
        <GridSnapSection aria-label={t('nav.filters_label')} className={styles.filterBar}>
          {filterBar}
        </GridSnapSection>
      )}
      {subbar !== undefined && <GridSnapSection className={styles.subbar}>{subbar}</GridSnapSection>}
      <main
        data-bp-scroller="true"
        onScroll={(event) => handleGridScroll(event, 'y')}
        className={styles.workspace}
      >
        {children}
      </main>
    </div>
  );
}
