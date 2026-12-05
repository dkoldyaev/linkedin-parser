import { EVENTS, trackEvent } from '../../../utils/analytics';
import { APP_HEADER_COMPACT_QUERY } from '../../../components/layout/AppHeader/appHeaderMedia';
import React from 'react';
import { SearchBar } from '@blueprint/ui-kit';
import { useMatchMedia } from '../../../utils/useMatchMedia';
import { useTranslation } from '../../../i18n/I18nContext';

export interface HomeSearchBarProps {
  search: string;
  onSearchChange: (value: string) => void;
  onSearchSubmit?: (value: string) => void;
}

export default function HomeSearchBar({
  search,
  onSearchChange,
  onSearchSubmit,
}: HomeSearchBarProps): React.ReactElement {
  const { t } = useTranslation();
  const isCompact = useMatchMedia(APP_HEADER_COMPACT_QUERY);

  return (
    <SearchBar
      value={search}
      onValueChange={(val: string) => {
        onSearchChange(val);
        onSearchSubmit?.(val);
      }}
      onClear={() => {
        trackEvent(EVENTS.SEARCH_APPLIED, { query_length: 0 });
        onSearchChange('');
        onSearchSubmit?.('');
      }}
      placeholder={t('nav.search_placeholder')}
      expandOnFocus={isCompact}
      onKeyDown={(e: React.KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'Escape') {
          e.currentTarget.blur();
        }
      }}
    />
  );
}
