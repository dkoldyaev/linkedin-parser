import { buildFilterSelects, hasAnyActiveFilter } from './homeFilterHelpers';
import { Button, Icon } from '@blueprint/ui-kit';
import { EVENTS, trackEvent } from '../utils/analytics';
import HomeFilterSelects from './HomeFilterSelects';
import HomeFilterSeparator from './HomeFilterSeparator';
import HomeFilterTags from './HomeFilterTags';
import React from 'react';
import { RotateCcw } from 'lucide-react';
import styles from './HomeFilterSection.module.css';
import type { useHomeVacanciesData } from './useHomeVacanciesData';
import { useTranslation } from '../i18n/I18nContext';

export interface HomeFilterSectionProps {
  data: ReturnType<typeof useHomeVacanciesData>;
}

const RESET_ICON = <Icon icon={RotateCcw} size="xs" />;

export default function HomeFilterSection({ data }: HomeFilterSectionProps): React.ReactElement {
  const { t } = useTranslation();
  const filterSelects = buildFilterSelects(
    data.filters,
    {
      allTags: data.allTags,
      allCountries: data.allCountries,
      allCities: data.allCities,
      allSources: data.allSources,
    },
    {
      onCountryChange: data.handleCountryChange,
      onCityChange: data.handleCityChange,
      onWorkplaceChange: data.handleWorkplaceChange,
      onSourceChange: data.handleSourceChange,
      onClosedChange: data.handleClosedChange,
    },
    t,
  );

  const toggleTag = (tag: string) => {
    const next = data.selectedTag === tag ? '' : tag;
    trackEvent(EVENTS.FILTER_TAG, { tag: next ? next : 'all' });
    data.handleTagChange(next);
  };

  const hasTags = data.allTags.length > 0;

  return (
    <div role="toolbar" aria-label={t('nav.filters_label')} className={styles.filterBar}>
      <div className={styles.controls}>
        <HomeFilterSelects selects={filterSelects} />
        {filterSelects.length > 0 && hasTags && <HomeFilterSeparator />}
        {hasTags && (
          <HomeFilterTags tags={data.allTags} selectedTag={data.selectedTag} onToggle={toggleTag} />
        )}
      </div>

      <div className={styles.rightActions}>
        {hasAnyActiveFilter(data.filters) && (
          <Button
            variant="ghost"
            size="sm"
            tone="danger"
            onClick={data.resetAllFilters}
            startIcon={RESET_ICON}
          >
            {t('nav.reset_filters')}
          </Button>
        )}
      </div>
    </div>
  );
}
