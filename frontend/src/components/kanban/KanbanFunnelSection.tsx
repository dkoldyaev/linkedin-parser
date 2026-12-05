import type { BoardColumn, Vacancy } from '../../types/models';
import type { ColumnSort, ColumnSortMap } from './columnSort';
import KanbanAddColumnRail from './KanbanAddColumnRail';
import KanbanFunnelColumn from './KanbanFunnelColumn';
import React from 'react';
import { Table } from '@blueprint/ui-kit';
import type { useKanbanDragAndDrop } from './useKanbanDragAndDrop';

export interface KanbanFunnelSectionProps {
  boardRef: React.RefObject<HTMLDivElement | null>;
  boardHeight: number | null;
  funnelColumns: BoardColumn[];
  boardColumns: BoardColumn[];
  laneColumnIds: Set<string>;
  vacancies: Vacancy[];
  selectedIds: number[];
  dnd: ReturnType<typeof useKanbanDragAndDrop>;
  activeMenuColId: string | null;
  onToggleMenu: (colId: string) => void;
  onEditColumn: (col: BoardColumn) => void;
  onDeleteColumn: (col: BoardColumn) => void;
  onCardClick: (vacancy: Vacancy) => void;
  onStatusChange: (vacancyId: number, newStatus: string, lane?: number) => void;
  onToggleSelect?: (vacancyId: number) => void;
  onSetSelected?: (vacancyIds: number[], selected: boolean) => void;
  sorts: ColumnSortMap;
  onSortChange: (colId: string, sort: ColumnSort | null) => void;
  onOpenCreate: () => void;
  snapScroll: (event: React.UIEvent<HTMLElement>, axis?: 'x' | 'y') => void;
  hiddenVacancyIds?: Set<number>;
}

export default function KanbanFunnelSection({
  boardRef,
  boardHeight,
  funnelColumns,
  boardColumns,
  laneColumnIds,
  vacancies,
  selectedIds,
  dnd,
  activeMenuColId,
  onToggleMenu,
  onEditColumn,
  onDeleteColumn,
  onCardClick,
  onStatusChange,
  onToggleSelect,
  onSetSelected,
  sorts,
  onSortChange,
  onOpenCreate,
  snapScroll,
  hiddenVacancyIds,
}: KanbanFunnelSectionProps): React.ReactElement {
  return (
    <Table
      ref={boardRef}
      layout="columns"
      bordered
      snapScroll
      fullHeight={!boardHeight}
      quantizeColumns
      style={boardHeight ? { height: boardHeight, flex: 'none' } : undefined}
      onScroll={(event) => snapScroll(event, 'x')}
      onDragStart={(e) => dnd.setDraggingId(Number(e.dataTransfer.getData('text/plain')) || null)}
      onDragEnd={dnd.resetDragState}
    >
      {funnelColumns.map((col, colIndex) => (
        <KanbanFunnelColumn
          key={col.id}
          col={col}
          colIndex={colIndex}
          vacancies={vacancies}
          boardColumns={boardColumns}
          laneColumnIds={laneColumnIds}
          selectedIds={selectedIds}
          draggingId={dnd.draggingId}
          dragOverColumn={dnd.dragOverColumn}
          dropIndex={dnd.dropIndex}
          dragOverLane={dnd.dragOverLane}
          activeMenuColId={activeMenuColId}
          onToggleMenu={onToggleMenu}
          onEditColumn={onEditColumn}
          onDeleteColumn={onDeleteColumn}
          onCardClick={onCardClick}
          onStatusChange={onStatusChange}
          onToggleSelect={onToggleSelect}
          onSetSelected={onSetSelected}
          sort={sorts[col.id] ?? null}
          onSortChange={onSortChange}
          onDragOver={dnd.handleDragOver}
          onDragLeave={dnd.handleDragLeave}
          onDrop={dnd.handleDrop}
          onLaneDragOver={dnd.handleLaneDragOver}
          snapScroll={snapScroll}
          hiddenVacancyIds={hiddenVacancyIds}
        />
      ))}

      <KanbanAddColumnRail onOpenCreate={onOpenCreate} />
    </Table>
  );
}
