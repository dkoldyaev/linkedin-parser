import { Button, Icon } from '@blueprint/ui-kit';
import React from 'react';
import { RotateCcw } from 'lucide-react';
import { useTranslation } from '../../../i18n/I18nContext';

export interface HomeFilterResetButtonProps {
  onReset: () => void;
  /** Icon-only, for the collapsed mobile bar. */
  compact?: boolean;
}

const RESET_ICON = <Icon icon={RotateCcw} size="xs" />;

export default function HomeFilterResetButton({
  onReset,
  compact = false,
}: HomeFilterResetButtonProps): React.ReactElement {
  const { t } = useTranslation();

  if (compact) {
    return (
      <Button
        variant="ghost"
        size="icon-sm"
        tone="danger"
        onClick={onReset}
        title={t('nav.reset_filters')}
        aria-label={t('nav.reset_filters')}
      >
        {RESET_ICON}
      </Button>
    );
  }

  return (
    <Button variant="ghost" size="sm" tone="danger" onClick={onReset} startIcon={RESET_ICON}>
      {t('nav.reset_filters')}
    </Button>
  );
}
