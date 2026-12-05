import React, { useEffect, useRef } from 'react';
import { Checkbox } from '@blueprint/ui-kit';
import { useTranslation } from '../../i18n/I18nContext';

export interface KanbanColumnSelectAllProps {
  /** Ids of the cards currently visible in the column. */
  ids: number[];
  selectedIds: number[];
  onSetSelected?: (ids: number[], selected: boolean) => void;
}

type SelectionState = 'none' | 'some' | 'all';

function resolveSelectionState(ids: number[], selectedIds: number[]): SelectionState {
  const selected = new Set(selectedIds);
  const count = ids.reduce((acc, id) => acc + (selected.has(id) ? 1 : 0), 0);
  if (count === 0) return 'none';
  return count === ids.length ? 'all' : 'some';
}

export default function KanbanColumnSelectAll({
  ids,
  selectedIds,
  onSetSelected,
}: KanbanColumnSelectAllProps): React.ReactElement {
  const { t } = useTranslation();
  const ref = useRef<HTMLInputElement | null>(null);
  const state = resolveSelectionState(ids, selectedIds);

  useEffect(() => {
    if (ref.current) ref.current.indeterminate = state === 'some';
  }, [state]);

  const label = state === 'all' ? t('kanban.deselect_column') : t('kanban.select_column');

  return (
    <Checkbox
      ref={ref}
      checked={state === 'all'}
      disabled={ids.length === 0 || !onSetSelected}
      onChange={() => onSetSelected?.(ids, state !== 'all')}
      onClick={(e) => e.stopPropagation()}
      title={label}
      aria-label={label}
    />
  );
}
