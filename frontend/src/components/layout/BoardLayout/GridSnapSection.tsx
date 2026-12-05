import React from 'react';
import { useBlueprintGrid } from '@blueprint/ui-kit';

export interface GridSnapSectionProps {
  className: string;
  'aria-label'?: string;
  children: React.ReactNode;
}

/**
 * `<section>` whose height grows with its content and is rounded up to whole grid cells.
 * Owns its own grid hook, so it snaps correctly even when mounted after the page.
 */
export default function GridSnapSection({
  className,
  children,
  ...rest
}: GridSnapSectionProps): React.ReactElement {
  const ref = useBlueprintGrid<HTMLElement>({ observeSubtree: true });

  return (
    <section ref={ref} className={`${className} bp-snap`} data-min-grids="1" {...rest}>
      {children}
    </section>
  );
}
