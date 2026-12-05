import type { HomeFilterBar } from './useHomeFilterBar';
import HomeFilterResetButton from './HomeFilterResetButton';
import HomeFilterSelects from './HomeFilterSelects';
import HomeFilterSeparator from './HomeFilterSeparator';
import HomeFilterTags from './HomeFilterTags';
import HomeFilterToggleButton from './HomeFilterToggleButton';
import React from 'react';
import styles from './HomeFilterSection.module.css';
import { useTranslation } from '../../../i18n/I18nContext';

export interface HomeFilterExpandedBarProps {
  bar: HomeFilterBar;
  allTags: string[];
  selectedTag: string;
  onReset: () => void;
  /** Present on mobile only: collapses the bar back to its one-line summary. */
  onCollapse?: () => void;
}

/** Full filter bar: dropdown selects, #tag chips and the reset action. */
export default function HomeFilterExpandedBar({
  bar,
  allTags,
  selectedTag,
  onReset,
  onCollapse,
}: HomeFilterExpandedBarProps): React.ReactElement {
  const { t } = useTranslation();

  return (
    <div role="toolbar" aria-label={t('nav.filters_label')} className={styles.filterBar}>
      <div className={styles.controls}>
        <HomeFilterSelects selects={bar.selects} />
        {bar.selects.length > 0 && bar.hasTags && <HomeFilterSeparator />}
        {bar.hasTags && (
          <HomeFilterTags tags={allTags} selectedTag={selectedTag} onToggle={bar.toggleTag} />
        )}
      </div>

      <div className={styles.rightActions}>
        {bar.hasActiveFilter && (
          <HomeFilterResetButton onReset={onReset} compact={onCollapse !== undefined} />
        )}
        {onCollapse && <HomeFilterToggleButton isExpanded onToggle={onCollapse} />}
      </div>
    </div>
  );
}
