import { type HomeFilterData, useHomeFilterBar } from './useHomeFilterBar';
import { APP_HEADER_MOBILE_QUERY } from '../../../components/layout/AppHeader/appHeaderMedia';
import HomeFilterCollapsedBar from './HomeFilterCollapsedBar';
import HomeFilterExpandedBar from './HomeFilterExpandedBar';
import React from 'react';
import { useMatchMedia } from '../../../utils/useMatchMedia';

export interface HomeFilterSectionProps {
  data: HomeFilterData;
}

/**
 * Filter selects + #tag chips. On phones the bar starts collapsed to one line:
 * compact chips for the active filters plus icon-only reset / show-filters buttons.
 */
export default function HomeFilterSection({ data }: HomeFilterSectionProps): React.ReactElement {
  const isMobile = useMatchMedia(APP_HEADER_MOBILE_QUERY);
  const [isExpanded, setExpanded] = React.useState(false);
  const bar = useHomeFilterBar(data);

  if (isMobile && !isExpanded) {
    return (
      <HomeFilterCollapsedBar
        bar={bar}
        selectedTag={data.selectedTag}
        onReset={data.resetAllFilters}
        onExpand={() => setExpanded(true)}
      />
    );
  }

  return (
    <HomeFilterExpandedBar
      bar={bar}
      allTags={data.allTags}
      selectedTag={data.selectedTag}
      onReset={data.resetAllFilters}
      onCollapse={isMobile ? () => setExpanded(false) : undefined}
    />
  );
}
