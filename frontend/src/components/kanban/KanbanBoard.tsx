import React, { useRef, useState } from 'react';
import { resolveBoardColumnsConfig, sortByManualOrder } from './kanbanBoardHelpers';
import { DEFAULT_COLUMNS as DEFAULT_BOARD_COLUMNS } from '../../constants/columns';
import type { KanbanBoardProps } from './kanban.types';
import KanbanColumnModals from './KanbanColumnModals';
import KanbanFunnelSection from './KanbanFunnelSection';
import KanbanRejectedSection from './KanbanRejectedSection';
import { useBoardHeight } from './useBoardHeight';
import { useColumnCrudModals } from './useColumnCrudModals';
import { useColumnSorts } from './columnSort';
import { useGridScroll } from '../../utils/useGridScroll';
import { useKanbanDragAndDrop } from './useKanbanDragAndDrop';

export type { KanbanBoardProps };

const WRAPPER_STYLE: React.CSSProperties = {
  display: 'flex',
  flexDirection: 'column',
  width: '100%',
  height: '100%',
  overflow: 'hidden',
};

export default function KanbanBoard(props: KanbanBoardProps): React.ReactElement {
  const {
    vacancies,
    columns = DEFAULT_BOARD_COLUMNS,
    onColumnsChange,
    selectedIds = [],
    hiddenVacancyIds = new Set<number>(),
  } = props;
  const snapScroll = useGridScroll();
  const wrapperRef = useRef<HTMLDivElement | null>(null);
  const boardRef = useRef<HTMLDivElement | null>(null);
  const rejectedRef = useRef<HTMLDivElement | null>(null);
  const [isRejectedCollapsed, setIsRejectedCollapsed] = useState(true);

  const boardHeight = useBoardHeight(wrapperRef, rejectedRef);
  const colCfg = resolveBoardColumnsConfig(columns);
  const sorting = useColumnSorts();
  const dnd = useKanbanDragAndDrop(props, {
    rejectedStatusId: colCfg.rejectedStatusId,
    laneColumnIds: colCfg.laneColumnIds,
    sortedColumnIds: sorting.sortedColumnIds,
  });
  const modals = useColumnCrudModals(onColumnsChange);
  const rejectedVacancies = sortByManualOrder(
    vacancies.filter((v) => v.status === colCfg.rejectedStatusId),
  );

  return (
    <div className="kanban-wrapper" ref={wrapperRef} style={WRAPPER_STYLE}>
      <KanbanFunnelSection
        boardRef={boardRef}
        boardHeight={boardHeight}
        funnelColumns={colCfg.funnelColumns}
        boardColumns={colCfg.boardColumns}
        laneColumnIds={colCfg.laneColumnIds}
        vacancies={vacancies}
        selectedIds={selectedIds}
        dnd={dnd}
        activeMenuColId={modals.activeMenuColId}
        onToggleMenu={modals.handleToggleMenu}
        onEditColumn={modals.handleEditCol}
        onDeleteColumn={modals.handleDeleteCol}
        onCardClick={props.onCardClick}
        onStatusChange={props.onStatusChange}
        onToggleSelect={props.onToggleSelect}
        onSetSelected={props.onSetSelected}
        sorts={sorting.sorts}
        onSortChange={sorting.setColumnSort}
        onOpenCreate={() => modals.setIsCreateOpen(true)}
        snapScroll={snapScroll}
        hiddenVacancyIds={hiddenVacancyIds}
      />

      <KanbanRejectedSection
        ref={rejectedRef}
        rejectedColumn={colCfg.rejectedColumn}
        rejectedStatusId={colCfg.rejectedStatusId}
        rejectedVacancies={rejectedVacancies}
        boardColumns={colCfg.boardColumns}
        laneColumnIds={colCfg.laneColumnIds}
        selectedIds={selectedIds}
        isRejectedCollapsed={isRejectedCollapsed}
        onToggleCollapse={() => setIsRejectedCollapsed((prev) => !prev)}
        onCardClick={props.onCardClick}
        onStatusChange={props.onStatusChange}
        onDragOver={dnd.handleDragOver}
        onDragLeave={dnd.handleDragLeave}
        onDrop={dnd.handleDrop}
        hiddenVacancyIds={hiddenVacancyIds}
      />

      <KanbanColumnModals
        modals={modals}
        funnelColumns={colCfg.funnelColumns}
        vacancies={vacancies}
      />
    </div>
  );
}
