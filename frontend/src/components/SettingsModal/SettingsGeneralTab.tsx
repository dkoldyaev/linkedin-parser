import { Button, ButtonGroup, Form, FormField, Icon, Label, Select, useMediaQuery } from '@blueprint/ui-kit';
import { Check } from 'lucide-react';
import React from 'react';
import { SectionStack } from '../common/SectionStack';
import { TitledSection } from '../common/TitledSection';
import { useTranslation } from '../../i18n/I18nContext';

export interface SettingsGeneralTabProps {
  selectedLocale: string;
  onSelectLocale: (loc: string) => void;
  selectedSalaryFormat: string;
  onSelectSalaryFormat: (fmt: string) => void;
  selectedCurrency: string;
  onSelectCurrency: (curr: string) => void;
  savedSuccess: boolean;
  onSubmit: (e: React.FormEvent) => void;
}

function buildSalaryFormatOptions(t: (key: string) => string) {
  return [
    { value: 'month', label: t('settingsModal.salary_format_month') },
    { value: 'hour', label: t('settingsModal.salary_format_hour') },
    { value: 'year', label: t('settingsModal.salary_format_year') },
    { value: 'day', label: t('settingsModal.salary_format_day') },
    { value: 'original', label: t('settingsModal.salary_format_original') },
  ];
}

function buildCurrencyOptions(t: (key: string) => string) {
  return [
    { value: '', label: t('settingsModal.salary_currency_auto') },
    { value: 'USD', label: 'USD ($)' },
    { value: 'EUR', label: 'EUR (€)' },
    { value: 'RUB', label: 'RUB (₽)' },
  ];
}

const CHECK_ICON = <Icon icon={Check} size="xs" />;

export default function SettingsGeneralTab({
  selectedLocale,
  onSelectLocale,
  selectedSalaryFormat,
  onSelectSalaryFormat,
  selectedCurrency,
  onSelectCurrency,
  savedSuccess,
  onSubmit,
}: SettingsGeneralTabProps): React.ReactElement {
  const { t } = useTranslation();
  const isRu = selectedLocale === 'ru';
  const isEn = selectedLocale === 'en';
  const isVertical = useMediaQuery<boolean>(false, { mobile: true });

  return (
    <Form
      id="settings-general-form"
      onSubmit={onSubmit}
      successMessage={savedSuccess ? t('settingsModal.saved_notification') : undefined}
    >
      <SectionStack>
        <TitledSection title={<Label>{t('settingsModal.language_section_title')}</Label>}>
          <FormField>
            <ButtonGroup vertical={isVertical}>
              <Button
                type="button"
                variant={isRu ? 'primary' : 'secondary'}
                onClick={() => onSelectLocale('ru')}
                endIcon={isRu ? CHECK_ICON : undefined}
                startIcon='🇷🇺'
                aria-pressed={isRu}
              >
                {t('settingsModal.language_ru')}
              </Button>
              <Button
                type="button"
                variant={isEn ? 'primary' : 'secondary'}
                onClick={() => onSelectLocale('en')}
                endIcon={isEn ? CHECK_ICON : undefined}
                startIcon='🇬🇧'
                aria-pressed={isEn}
              >
                {t('settingsModal.language_en')}
              </Button>
            </ButtonGroup>
          </FormField>
        </TitledSection>

        <TitledSection title={<Label>{t('settingsModal.salary_format_title')}</Label>}>
          <FormField>
            {(a11yProps) => (
              <Select
                {...a11yProps}
                value={selectedSalaryFormat}
                onValueChange={onSelectSalaryFormat}
                options={buildSalaryFormatOptions(t)}
              />
            )}
          </FormField>
        </TitledSection>

        <TitledSection title={<Label>{t('settingsModal.salary_currency_title')}</Label>}>
          <FormField hint={t('settingsModal.salary_currency_hint')}>
            {(a11yProps) => (
              <Select
                {...a11yProps}
                value={selectedCurrency}
                onValueChange={onSelectCurrency}
                options={buildCurrencyOptions(t)}
              />
            )}
          </FormField>
        </TitledSection>
      </SectionStack>
    </Form>
  );
}
