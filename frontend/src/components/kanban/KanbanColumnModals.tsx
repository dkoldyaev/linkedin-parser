import type { BoardColumn, Vacancy } from '../../types/models';
import ColumnCreateModal from '../columns/ColumnCreateModal';
import ColumnDeleteModal from '../columns/ColumnDeleteModal';
import ColumnEditModal from '../columns/ColumnEditModal';
import React from 'react';
import type { useColumnCrudModals } from './useColumnCrudModals';

export interface KanbanColumnModalsProps {
  modals: ReturnType<typeof useColumnCrudModals>;
  funnelColumns: BoardColumn[];
  vacancies: Vacancy[];
}

export default function KanbanColumnModals({
  modals,
  funnelColumns,
  vacancies,
}: KanbanColumnModalsProps): React.ReactElement {
  const deletingVacanciesCount = modals.deletingColumn
    ? vacancies.filter((v) => v.status === modals.deletingColumn?.id).length
    : 0;

  return (
    <>
      <ColumnCreateModal
        isOpen={modals.isCreateOpen}
        onClose={() => modals.setIsCreateOpen(false)}
        onCreate={modals.handleCreateColumn}
      />
      <ColumnEditModal
        isOpen={Boolean(modals.editingColumn)}
        column={modals.editingColumn}
        onClose={() => modals.setEditingColumn(null)}
        onSave={modals.handleSaveColumn}
      />
      <ColumnDeleteModal
        isOpen={Boolean(modals.deletingColumn)}
        column={modals.deletingColumn}
        availableColumns={funnelColumns}
        vacanciesCount={deletingVacanciesCount}
        onClose={() => modals.setDeletingColumn(null)}
        onDelete={modals.handleDeleteColumn}
      />
    </>
  );
}
