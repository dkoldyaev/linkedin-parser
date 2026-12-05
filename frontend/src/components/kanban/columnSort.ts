import { useCallback, useMemo, useState } from 'react';
import { getMonthlySalaryUsd } from '../../utils/salary';
import type { Vacancy } from '../../types/models';

export type ColumnSortField = 'created_at' | 'salary' | 'score' | 'company' | 'title';
export type ColumnSortDirection = 'asc' | 'desc';

export interface ColumnSort {
  field: ColumnSortField;
  direction: ColumnSortDirection;
}

export type ColumnSortMap = Record<string, ColumnSort>;

export interface SalaryContext {
  exchangeRates?: Record<string, number> | null;
}

export const COLUMN_SORT_FIELDS: ColumnSortField[] = [
  'created_at',
  'salary',
  'score',
  'company',
  'title',
];

/** Direction applied when a field is picked for the first time. */
export const DEFAULT_SORT_DIRECTION: Record<ColumnSortField, ColumnSortDirection> = {
  created_at: 'desc',
  salary: 'desc',
  score: 'desc',
  company: 'asc',
  title: 'asc',
};

const STORAGE_KEY = 'app_kanban_column_sort';

type SortKey = number | string | null;

function resolveDateKey(v: Vacancy): SortKey {
  if (!v.created_at) return null;
  const ts = Date.parse(v.created_at);
  return Number.isNaN(ts) ? null : ts;
}

function resolveScoreKey(v: Vacancy): SortKey {
  return v.calculated_score ?? v.match_score ?? null;
}

/** Always compared as USD per month, regardless of the user's display currency. */
function resolveSalaryKey(v: Vacancy, ctx: SalaryContext): SortKey {
  return getMonthlySalaryUsd(v, ctx.exchangeRates);
}

function resolveTextKey(value?: string): SortKey {
  const trimmed = value?.trim();
  return trimmed ? trimmed.toLocaleLowerCase() : null;
}

function resolveSortKey(v: Vacancy, field: ColumnSortField, ctx: SalaryContext): SortKey {
  switch (field) {
    case 'created_at':
      return resolveDateKey(v);
    case 'salary':
      return resolveSalaryKey(v, ctx);
    case 'score':
      return resolveScoreKey(v);
    case 'company':
      return resolveTextKey(v.company);
    case 'title':
      return resolveTextKey(v.title);
  }
}

function compareValues(a: string | number, b: string | number): number {
  if (typeof a === 'number' && typeof b === 'number') return a - b;
  return String(a).localeCompare(String(b));
}

function compareKeys(a: SortKey, b: SortKey, direction: ColumnSortDirection): number {
  // Cards without a value always go to the bottom, regardless of direction.
  if (a === null || b === null) return Number(a === null) - Number(b === null);
  const diff = compareValues(a, b);
  return direction === 'asc' ? diff : -diff;
}

export function sortVacanciesBy(
  list: Vacancy[],
  sort: ColumnSort,
  ctx: SalaryContext = {},
): Vacancy[] {
  const keyed = list.map((v) => ({ v, key: resolveSortKey(v, sort.field, ctx) }));
  keyed.sort((a, b) => compareKeys(a.key, b.key, sort.direction) || b.v.id - a.v.id);
  return keyed.map((item) => item.v);
}

function isValidSort(value: unknown): value is ColumnSort {
  if (!value || typeof value !== 'object') return false;
  const { field, direction } = value as Partial<ColumnSort>;
  return (
    COLUMN_SORT_FIELDS.includes(field as ColumnSortField) &&
    (direction === 'asc' || direction === 'desc')
  );
}

function readStoredSorts(): ColumnSortMap {
  if (typeof window === 'undefined') return {};
  try {
    const raw = window.localStorage.getItem(STORAGE_KEY);
    const parsed: unknown = raw ? JSON.parse(raw) : {};
    if (!parsed || typeof parsed !== 'object') return {};
    return Object.fromEntries(
      Object.entries(parsed as Record<string, unknown>).filter(([, s]) => isValidSort(s)),
    ) as ColumnSortMap;
  } catch {
    return {};
  }
}

function writeStoredSorts(sorts: ColumnSortMap): void {
  try {
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(sorts));
  } catch {
    // storage unavailable (private mode / quota) — sorting still works for the session
  }
}

/** Per-column sort state, persisted in localStorage. */
export function useColumnSorts() {
  const [sorts, setSorts] = useState<ColumnSortMap>(readStoredSorts);
  const sortedColumnIds = useMemo(() => new Set(Object.keys(sorts)), [sorts]);

  const setColumnSort = useCallback((colId: string, sort: ColumnSort | null) => {
    setSorts((prev) => {
      const next = { ...prev };
      if (sort) next[colId] = sort;
      else delete next[colId];
      writeStoredSorts(next);
      return next;
    });
  }, []);

  return { sorts, sortedColumnIds, setColumnSort };
}
