import HomeActiveFilterChips from './HomeActiveFilterChips';
import type { HomeFilterBar } from './useHomeFilterBar';
import HomeFilterResetButton from './HomeFilterResetButton';
import HomeFilterToggleButton from './HomeFilterToggleButton';
import React from 'react';
import styles from './HomeFilterSection.module.css';
import { useTranslation } from '../../../i18n/I18nContext';

export interface HomeFilterCollapsedBarProps {
  bar: HomeFilterBar;
  selectedTag: string;
  onReset: () => void;
  onExpand: () => void;
}

/** Mobile summary in one row: active-filter chips on the left, reset + filter toggle on the right. */
export default function HomeFilterCollapsedBar({
  bar,
  selectedTag,
  onReset,
  onExpand,
}: HomeFilterCollapsedBarProps): React.ReactElement {
  const { t } = useTranslation();

  return (
    <div role="toolbar" aria-label={t('nav.filters_label')} className={styles.collapsedBar}>
      <HomeActiveFilterChips
        selects={bar.selects}
        selectedTag={selectedTag}
        onToggleTag={bar.toggleTag}
      />
      <div className={styles.rightActions}>
        {bar.hasActiveFilter && <HomeFilterResetButton onReset={onReset} compact />}
        <HomeFilterToggleButton isExpanded={false} onToggle={onExpand} />
      </div>
    </div>
  );
}
