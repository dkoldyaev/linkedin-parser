import { Badge } from '@blueprint/ui-kit';
import type { HomeFilterSelect } from './useHomeFilterBar';
import React from 'react';
import styles from './HomeFilterSection.module.css';
import { useTranslation } from '../../../i18n/I18nContext';

export interface HomeActiveFilterChipsProps {
  selects: HomeFilterSelect[];
  selectedTag: string;
  onToggleTag: (tag: string) => void;
}

function activeOptionLabel(select: HomeFilterSelect): string {
  const option = select.options.find((opt) => opt.value === select.value);
  return option ? option.label : select.value;
}

/** One-line, horizontally scrollable strip of the active filters; each chip clears its filter. */
export default function HomeActiveFilterChips({
  selects,
  selectedTag,
  onToggleTag,
}: HomeActiveFilterChipsProps): React.ReactElement {
  const { t } = useTranslation();
  const activeSelects = selects.filter((select) => select.value !== '');

  return (
    <div className={styles.activeChips}>
      {activeSelects.map((select) => (
        <Badge
          key={select.id}
          variant="chip"
          size="xs"
          tone="accent"
          className={styles.activeChip}
          title={select.ariaLabel}
          onRemove={() => select.onChange('')}
          removeLabel={t('nav.remove_filter')}
        >
          {activeOptionLabel(select)}
        </Badge>
      ))}
      {selectedTag && (
        <Badge
          variant="chip"
          size="xs"
          tone="accent"
          className={styles.activeChip}
          onRemove={() => onToggleTag(selectedTag)}
          removeLabel={t('nav.remove_filter')}
        >
          #{selectedTag}
        </Badge>
      )}
    </div>
  );
}
