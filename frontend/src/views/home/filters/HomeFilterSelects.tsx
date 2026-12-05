import type { buildFilterSelects } from './homeFilterHelpers';
import HomeFilterSeparator from './HomeFilterSeparator';
import React from 'react';
import { Select } from '@blueprint/ui-kit';

export interface HomeFilterSelectsProps {
  selects: ReturnType<typeof buildFilterSelects>;
}

/** Compact dropdown filters separated by “/”. */
export default function HomeFilterSelects({ selects }: HomeFilterSelectsProps): React.ReactElement {
  return (
    <>
      {selects.map((filter, index) => (
        <React.Fragment key={filter.id}>
          {index > 0 && <HomeFilterSeparator />}
          <Select
            variant="filter"
            value={filter.value}
            onValueChange={filter.onChange}
            options={filter.options}
            placeholder={filter.placeholder}
            ariaLabel={filter.ariaLabel}
          />
        </React.Fragment>
      ))}
    </>
  );
}
