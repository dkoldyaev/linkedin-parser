import { ArrowDownWideNarrow, ArrowUpDown, GripVertical } from 'lucide-react';
import { Button, Icon, Overlay, SortButton } from '@blueprint/ui-kit';
import {
  COLUMN_SORT_FIELDS,
  type ColumnSort,
  type ColumnSortField,
  DEFAULT_SORT_DIRECTION,
} from './columnSort';
import React, { useRef, useState } from 'react';
import { useTranslation } from '../../i18n/I18nContext';

export interface KanbanColumnSortMenuProps {
  sort: ColumnSort | null;
  onChange: (sort: ColumnSort | null) => void;
}

const MENU_POPOVER_STYLE: React.CSSProperties = {
  minWidth: '200px',
  padding: 'var(--ui-space-1)',
  backgroundColor: 'var(--ui-bg-surface)',
  border: '1px solid var(--ui-border-strong)',
  boxShadow: 'var(--ui-shadow-md)',
  display: 'flex',
  flexDirection: 'column',
  gap: 'var(--ui-space-1)',
};

// Untyped literals: ui-kit resolves its own csstype, so React.CSSProperties from this package doesn't fit.
const MENU_ITEM_STYLE = { width: '100%', justifyContent: 'space-between' } as const;
const MANUAL_ITEM_STYLE = { width: '100%', justifyContent: 'flex-start' } as const;

const SORT_OFF_ICON = <Icon icon={ArrowUpDown} size="xs" />;
const SORT_ON_ICON = <Icon icon={ArrowDownWideNarrow} size="xs" tone="accent" />;
const MANUAL_ICON = <Icon icon={GripVertical} size="xs" />;

function nextSortFor(field: ColumnSortField, current: ColumnSort | null): ColumnSort {
  if (current?.field === field) {
    return { field, direction: current.direction === 'asc' ? 'desc' : 'asc' };
  }
  return { field, direction: DEFAULT_SORT_DIRECTION[field] };
}

export default function KanbanColumnSortMenu({
  sort,
  onChange,
}: KanbanColumnSortMenuProps): React.ReactElement {
  const { t } = useTranslation();
  const triggerRef = useRef<HTMLButtonElement | null>(null);
  const [isOpen, setIsOpen] = useState(false);

  const triggerLabel = sort
    ? t('kanban.sort.active', { field: t(`kanban.sort.fields.${sort.field}`) })
    : t('kanban.sort.title');

  return (
    <>
      <Button
        ref={triggerRef}
        variant="ghost"
        size="icon-sm"
        tone={sort ? 'accent' : 'neutral'}
        aria-pressed={Boolean(sort)}
        aria-haspopup="menu"
        aria-expanded={isOpen}
        onClick={(e) => {
          e.stopPropagation();
          setIsOpen((prev) => !prev);
        }}
        title={triggerLabel}
        aria-label={triggerLabel}
      >
        {sort ? SORT_ON_ICON : SORT_OFF_ICON}
      </Button>

      <Overlay
        isOpen={isOpen}
        anchorRef={triggerRef}
        placement="bottom-end"
        offsetPx={4}
        onClose={() => setIsOpen(false)}
      >
        <div role="menu" onClick={(e) => e.stopPropagation()} style={MENU_POPOVER_STYLE}>
          <Button
            role="menuitemradio"
            aria-checked={!sort}
            variant="ghost"
            size="sm"
            tone={sort ? 'neutral' : 'accent'}
            startIcon={MANUAL_ICON}
            onClick={() => {
              onChange(null);
              setIsOpen(false);
            }}
            style={MANUAL_ITEM_STYLE}
          >
            {t('kanban.sort.manual')}
          </Button>

          {COLUMN_SORT_FIELDS.map((field) => (
            <SortButton
              key={field}
              role="menuitemradio"
              aria-checked={sort?.field === field}
              direction={sort?.field === field ? sort.direction : 'none'}
              onClick={() => onChange(nextSortFor(field, sort))}
              style={MENU_ITEM_STYLE}
            >
              {t(`kanban.sort.fields.${field}`)}
            </SortButton>
          ))}
        </div>
      </Overlay>
    </>
  );
}
