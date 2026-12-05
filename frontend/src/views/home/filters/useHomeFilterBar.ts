import { buildFilterSelects, hasAnyActiveFilter } from './homeFilterHelpers';
import { EVENTS, trackEvent } from '../../../utils/analytics';
import type { useHomeVacanciesData } from '../useHomeVacanciesData';
import { useTranslation } from '../../../i18n/I18nContext';

export type HomeFilterData = ReturnType<typeof useHomeVacanciesData>;
export type HomeFilterSelect = ReturnType<typeof buildFilterSelects>[number];

/** Everything the filter bar renders, shared by its expanded and collapsed (mobile) layouts. */
export function useHomeFilterBar(data: HomeFilterData) {
  const { t } = useTranslation();
  const selects = buildFilterSelects(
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

  return {
    selects,
    toggleTag,
    hasTags: data.allTags.length > 0,
    hasActiveFilter: hasAnyActiveFilter(data.filters),
  };
}

export type HomeFilterBar = ReturnType<typeof useHomeFilterBar>;
