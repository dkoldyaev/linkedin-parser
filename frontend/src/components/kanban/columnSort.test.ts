import { describe, expect, it } from 'vitest';
import { getMonthlySalaryUsd, resolveConversionRate } from '../../utils/salary';
import type { Vacancy } from '../../types/models';
import { sortVacanciesBy } from './columnSort';

const RATES = { USD_RUB: 90, EUR_USD: 1.1, GBP_EUR: 1.2 };

const vac = (id: number, extra: Partial<Vacancy> = {}): Vacancy => ({
  id,
  title: `t${id}`,
  status: 'new',
  ...extra,
});

describe('resolveConversionRate', () => {
  it('uses direct, inverse and pivot rates', () => {
    expect(resolveConversionRate('EUR', 'USD', RATES)).toBeCloseTo(1.1);
    expect(resolveConversionRate('₽', 'USD', RATES)).toBeCloseTo(1 / 90);
    expect(resolveConversionRate('GBP', 'USD', RATES)).toBeCloseTo(1.32);
    expect(resolveConversionRate('JPY', 'USD', RATES)).toBeNull();
  });
});

describe('getMonthlySalaryUsd', () => {
  it('normalizes period and currency to USD per month', () => {
    expect(getMonthlySalaryUsd({ salary_max: 120000, salary_period: 'year' }, RATES)).toBe(10000);
    expect(getMonthlySalaryUsd({ salary_min: 450000, salary_currency: 'RUB' }, RATES)).toBeCloseTo(
      5000,
    );
  });
});

describe('sortVacanciesBy salary', () => {
  it('compares in USD and keeps cards without salary last', () => {
    const list = [
      vac(1),
      vac(2, { salary_max: 450000, salary_currency: 'RUB' }), // ~5000 $
      vac(3, { salary_max: 6000, salary_currency: 'USD' }),
      vac(4, { salary_max: 4000, salary_currency: 'EUR' }), // 4400 $
    ];
    const ctx = { exchangeRates: RATES };
    const desc = sortVacanciesBy(list, { field: 'salary', direction: 'desc' }, ctx);
    expect(desc.map((v) => v.id)).toEqual([3, 2, 4, 1]);
    const asc = sortVacanciesBy(list, { field: 'salary', direction: 'asc' }, ctx);
    expect(asc.map((v) => v.id)).toEqual([4, 2, 3, 1]);
  });
});
