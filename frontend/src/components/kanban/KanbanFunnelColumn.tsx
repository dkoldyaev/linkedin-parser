import {
  Badge,
  EmptyState,
  Icon,
  StatusDot,
  TableBody,
  TableCol,
  TableHeader,
  Text,
} from '@blueprint/ui-kit';
import type { BoardColumn, Vacancy } from '../../types/models';
import { type ColumnSort, type SalaryContext, sortVacanciesBy } from './columnSort';
import { BASE_STATUSES } from '../../constants/columns';
import { Inbox } from 'lucide-react';
import KanbanCard from './KanbanCard/KanbanCard';
import KanbanColumnMenu from './KanbanColumnMenu';
import KanbanColumnSelectAll from './KanbanColumnSelectAll';
import KanbanColumnSortMenu from './KanbanColumnSortMenu';
import type { KanbanFunnelColumnProps } from './kanban.types';
import KanbanLanesDropOverlay from './KanbanLanesDropOverlay';
import React from 'react';
import { resolveToneFromHex } from '../columns/columnPalette';
import { sortByManualOrder } from './kanbanBoardHelpers';
import { useTranslation } from '../../i18n/I18nContext';

export type { KanbanFunnelColumnProps };

const INBOX_ICON = <Icon icon={Inbox} size="md" />;

interface ColumnOrderOptions {
  isLaneColumn: boolean;
  sort: ColumnSort | null;
  salaryCtx: SalaryContext;
}

function prepareColumnVacancies(
  vacancies: Vacancy[],
  colId: string,
  { isLaneColumn, sort, salaryCtx }: ColumnOrderOptions,
): Vacancy[] {
  const inColumn = vacancies.filter((v) => v.status === colId);
  const filtered = sort ? sortVacanciesBy(inColumn, sort, salaryCtx) : sortByManualOrder(inColumn);
  if (isLaneColumn) {
    filtered.sort((a, b) => (b.lane ?? 0) - (a.lane ?? 0));
  }
  return filtered;
}

function buildCardsWithIndicator(
  columnVacancies: Vacancy[],
  showIndicator: boolean,
  props: KanbanFunnelColumnProps,
): React.ReactNode[] {
  const cardsWithIndicator: React.ReactNode[] = [];
  const hiddenVacancyIds = props.hiddenVacancyIds || new Set<number>();
  let visibleIndex = 0;
  const pushIndicator = () =>
    cardsWithIndicator.push(<div key="drop-indicator" className="drop-indicator" />);

  columnVacancies.forEach((vacancy) => {
    const isDragged = vacancy.id === props.draggingId;
    const isHidden = hiddenVacancyIds.has(vacancy.id);
    if (showIndicator && !isDragged && !isHidden && props.dropIndex === visibleIndex) {
      pushIndicator();
    }
    cardsWithIndicator.push(
      <KanbanCard
        key={vacancy.id}
        vacancy={vacancy}
        onClick={props.onCardClick}
        onStatusChange={props.onStatusChange}
        isSelected={props.selectedIds.includes(vacancy.id)}
        onToggleSelect={props.onToggleSelect}
        columns={props.boardColumns}
        laneColumns={props.laneColumnIds}
        isHidden={isHidden}
      />,
    );
    if (!isDragged && !isHidden) visibleIndex += 1;
  });

  if (showIndicator && (props.dropIndex ?? 0) >= visibleIndex) {
    pushIndicator();
  }
  return cardsWithIndicator;
}

interface FunnelColumnVisibilityArgs {
  isLaneColumn: boolean;
  isSorted: boolean;
  isDragOverThis: boolean;
  dropIndex: number | null;
  draggingId: number | null;
}

function computeFunnelColumnVisibility({
  isLaneColumn,
  isSorted,
  isDragOverThis,
  dropIndex,
  draggingId,
}: FunnelColumnVisibilityArgs) {
  // A sorted column has no manual order, so there is no drop position to show.
  const showIndicator = !isLaneColumn && !isSorted && isDragOverThis && dropIndex !== null;
  const showLanesOverlay = isLaneColumn && draggingId !== null && isDragOverThis;
  return { showIndicator, showLanesOverlay };
}

function resolveColumnName(col: BoardColumn, t: (path: string) => string): string {
  if (col.is_base) {
    const key = `kanban.columns.${col.id}`;
    const translated = t(key);
    if (translated && translated !== key) return translated;
  }
  return col.name || col.id;
}

function renderHeaderActions(
  props: KanbanFunnelColumnProps,
  sort: ColumnSort | null,
): React.ReactElement {
  const { col } = props;
  return (
    <div style={{ display: 'flex', alignItems: 'center' }}>
      <KanbanColumnSortMenu sort={sort} onChange={(next) => props.onSortChange?.(col.id, next)} />
      <KanbanColumnMenu
        col={col}
        isBase={BASE_STATUSES.includes(col.id)}
        isMenuOpen={props.activeMenuColId === col.id}
        onToggleMenu={props.onToggleMenu}
        onEdit={props.onEditColumn}
        onDelete={props.onDeleteColumn}
      />
    </div>
  );
}

export default function KanbanFunnelColumn(props: KanbanFunnelColumnProps): React.ReactElement {
  const { t, exchangeRates } = useTranslation();
  const { col, laneColumnIds, dragOverColumn, draggingId, dropIndex } = props;
  const sort = props.sort ?? null;

  const isLaneColumn = laneColumnIds.has(col.id);
  const columnVacancies = prepareColumnVacancies(props.vacancies, col.id, {
    isLaneColumn,
    sort,
    salaryCtx: { exchangeRates },
  });
  const hiddenVacancyIds = props.hiddenVacancyIds || new Set<number>();
  const visibleIds = columnVacancies.filter((v) => !hiddenVacancyIds.has(v.id)).map((v) => v.id);
  const isDragOverThis = dragOverColumn === col.id;
  const { showIndicator, showLanesOverlay } = computeFunnelColumnVisibility({
    isLaneColumn,
    isSorted: sort !== null,
    isDragOverThis,
    dropIndex,
    draggingId,
  });
  const showEmptyState = columnVacancies.length === 0 && !showIndicator;
  const cardsWithIndicator = buildCardsWithIndicator(columnVacancies, showIndicator, props);
  const columnName = resolveColumnName(col, t);

  const menuSlot = renderHeaderActions(props, sort);

  return (
    <TableCol
      className="kanban-column"
      onDragOver={(e) => props.onDragOver(e, col.id)}
      onDragLeave={(e) => props.onDragLeave(e, col.id)}
      onDrop={(e) => props.onDrop(e, col.id)}
    >
      <TableHeader size="sm" actions={menuSlot}>
        <div style={{ display: 'flex', alignItems: 'center', gap: 'var(--ui-space-2)' }}>
          <KanbanColumnSelectAll
            ids={visibleIds}
            selectedIds={props.selectedIds}
            onSetSelected={props.onSetSelected}
          />
          <StatusDot tone={resolveToneFromHex(col.color)} size="sm" />
          <Text variant="mono" weight="bold">
            {columnName}
          </Text>
          <Badge variant="subtle" size="sm">
            {visibleIds.length}
          </Badge>
        </div>
      </TableHeader>

      <TableBody
        snapScroll
        onScroll={(event) => props.snapScroll(event, 'y')}
        className="kanban-cards-lane"
      >
        {showEmptyState ? (
          <EmptyState icon={INBOX_ICON} title={t('kanban.no_vacancies')} />
        ) : (
          cardsWithIndicator
        )}

        {showLanesOverlay && (
          <KanbanLanesDropOverlay
            colId={col.id}
            columnVacancies={columnVacancies}
            dragOverLane={props.dragOverLane}
            onLaneDragOver={(e, lane) => props.onLaneDragOver(e, col.id, lane)}
            onDrop={props.onDrop}
          />
        )}
      </TableBody>
    </TableCol>
  );
}
