import { FormField, Input, Select, type SelectOption } from '@blueprint/ui-kit';
import React, { useEffect, useState } from 'react';
import { Banknote } from 'lucide-react';
import { SaveButton } from './SaveButton';
import { TitledSection } from '../common/TitledSection';
import type { TranslateFn } from '../../i18n/I18nContext';
import { useSave } from './useSave';
import { useTranslation } from '../../i18n/I18nContext';
import type { Vacancy } from '../../types/models';

export interface SalaryData {
  min: string;
  max: string;
  currency: string;
  period: string;
}

export interface VacancySalarySectionProps {
  salaryMin?: Vacancy['salary_min'];
  salaryMax?: Vacancy['salary_max'];
  salaryCurrency?: Vacancy['salary_currency'];
  salaryPeriod?: Vacancy['salary_period'];
  onSaveSalary?: (salary: SalaryData) => Promise<void>;
}

const CURRENCY_OPTIONS: readonly SelectOption[] = [
  { value: 'USD', label: 'USD ($)' },
  { value: 'EUR', label: 'EUR (€)' },
  { value: 'RUB', label: 'RUB (₽)' },
  { value: 'GBP', label: 'GBP (£)' },
];

const GRID_STYLE: React.CSSProperties = {
  display: 'grid',
  gridTemplateColumns: 'repeat(auto-fit, minmax(160px, 1fr))',
  columnGap: 'var(--ui-grid-cell)',
  rowGap: 0,
};

function formatDraftBound(val: number | null | undefined): string {
  return val != null ? String(val) : '';
}

function buildPeriodOptions(t: TranslateFn): readonly SelectOption[] {
  return [
    { value: 'month', label: t('vacancyModal.period_month') || 'В месяц' },
    { value: 'year', label: t('vacancyModal.period_year') || 'В год' },
    { value: 'hour', label: t('vacancyModal.period_hour') || 'В час' },
    { value: 'day', label: t('vacancyModal.period_day') || 'В день' },
  ];
}

export function VacancySalarySection({
  salaryMin,
  salaryMax,
  salaryCurrency = 'USD',
  salaryPeriod = 'month',
  onSaveSalary,
}: VacancySalarySectionProps): React.ReactElement {
  const { t } = useTranslation();
  const [minDraft, setMinDraft] = useState(() => formatDraftBound(salaryMin));
  const [maxDraft, setMaxDraft] = useState(() => formatDraftBound(salaryMax));
  const [currencyDraft, setCurrencyDraft] = useState(salaryCurrency || 'USD');
  const [periodDraft, setPeriodDraft] = useState(salaryPeriod || 'month');

  const [saveSalary, saveStatus] = useSave(onSaveSalary);

  useEffect(() => {
    setMinDraft(formatDraftBound(salaryMin));
    setMaxDraft(formatDraftBound(salaryMax));
    setCurrencyDraft(salaryCurrency || 'USD');
    setPeriodDraft(salaryPeriod || 'month');
  }, [salaryMin, salaryMax, salaryCurrency, salaryPeriod]);

  const handleSave = () => {
    saveSalary({
      min: minDraft,
      max: maxDraft,
      currency: currencyDraft,
      period: periodDraft,
    });
  };

  return (
    <TitledSection
      title={t('vacancyModal.salary_title')}
      icon={Banknote}
      accessory={onSaveSalary && <SaveButton status={saveStatus} onClick={handleSave} />}
    >
      <div style={GRID_STYLE}>
        <FormField label={t('vacancyModal.min')}>
          {(a11yProps) => (
            <Input
              {...a11yProps}
              type="number"
              mono
              value={minDraft}
              onChange={(e) => setMinDraft(e.target.value)}
            />
          )}
        </FormField>
        <FormField label={t('vacancyModal.max')}>
          {(a11yProps) => (
            <Input
              {...a11yProps}
              type="number"
              mono
              value={maxDraft}
              onChange={(e) => setMaxDraft(e.target.value)}
            />
          )}
        </FormField>
        <FormField label={t('vacancyModal.currency')}>
          {(a11yProps) => (
            <Select
              {...a11yProps}
              value={currencyDraft}
              onValueChange={setCurrencyDraft}
              options={CURRENCY_OPTIONS}
            />
          )}
        </FormField>
        <FormField label={t('vacancyModal.period')}>
          {(a11yProps) => (
            <Select
              {...a11yProps}
              value={periodDraft}
              onValueChange={setPeriodDraft}
              options={buildPeriodOptions(t)}
            />
          )}
        </FormField>
      </div>
    </TitledSection>
  );
}
