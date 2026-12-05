import type { BoardColumn, Vacancy } from '../../types/models';
import { resolveRejectedStatusId } from '../../components/kanban/KanbanCard/kanbanCardHelpers';

/** Closed vacancies on the board that are not in the “Rejected” column yet. */
export function countClosedNotRejected(
  vacancies: Vacancy[],
  columns: BoardColumn[],
  hiddenVacancyIds: Set<number>,
): number {
  const rejectedStatusId = resolveRejectedStatusId(columns);
  return vacancies.filter(
    (v) => Boolean(v.is_closed) && v.status !== rejectedStatusId && !hiddenVacancyIds.has(v.id),
  ).length;
}

/**
 * How many vacancies “Move all to Rejected” would move; 0 hides the action.
 * It is offered only under the “closed only” filter.
 */
export function countClosedToReject(
  selectedClosed: string,
  vacancies: Vacancy[],
  columns: BoardColumn[],
  hiddenVacancyIds: Set<number>,
): number {
  return selectedClosed === 'true'
    ? countClosedNotRejected(vacancies, columns, hiddenVacancyIds)
    : 0;
}
