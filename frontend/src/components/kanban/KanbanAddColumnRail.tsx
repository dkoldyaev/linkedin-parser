import { Icon, Text } from '@blueprint/ui-kit';
import { Plus } from 'lucide-react';
import React from 'react';
import styles from './KanbanBoard.module.css';
import { useTranslation } from '../../i18n/I18nContext';

const PLUS_ICON = <Icon icon={Plus} size="xs" />;

export default function KanbanAddColumnRail({
  onOpenCreate,
}: {
  onOpenCreate: () => void;
}): React.ReactElement {
  const { t } = useTranslation();
  const addColLabel = t('kanban.add_column');

  return (
    <div data-fixed-rail className={styles.addColumnCol}>
      <button
        type="button"
        className={styles.addColumnBtn}
        onClick={onOpenCreate}
        aria-label={addColLabel}
      >
        <span className={styles.addColumnText}>
          {PLUS_ICON}
          <Text variant="mono">{addColLabel.toUpperCase()}</Text>
        </span>
      </button>
    </div>
  );
}
