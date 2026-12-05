import { Button, Icon } from '@blueprint/ui-kit';
import { Filter } from 'lucide-react';
import React from 'react';
import { useTranslation } from '../../../i18n/I18nContext';

export interface HomeFilterToggleButtonProps {
  isExpanded: boolean;
  onToggle: () => void;
}

const FILTER_ICON = <Icon icon={Filter} size="xs" />;

/** Mobile-only, icon-only switch between the one-line summary and the full filter bar. */
export default function HomeFilterToggleButton({
  isExpanded,
  onToggle,
}: HomeFilterToggleButtonProps): React.ReactElement {
  const { t } = useTranslation();
  const label = isExpanded ? t('nav.hide_filters') : t('nav.show_filters');

  return (
    <Button
      variant={isExpanded ? 'secondary' : 'ghost'}
      size="icon-sm"
      onClick={onToggle}
      title={label}
      aria-label={label}
      aria-expanded={isExpanded}
    >
      {FILTER_ICON}
    </Button>
  );
}
