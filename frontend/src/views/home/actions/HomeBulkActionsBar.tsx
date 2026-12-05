import { Badge, Button, Icon, Input } from '@blueprint/ui-kit';
import { Trash2, X } from 'lucide-react';
import React from 'react';
import styles from './HomeBulkActionsBar.module.css';
import { useTranslation } from '../../../i18n/I18nContext';
import type { useVacancyBoardActions } from '../useVacancyBoardActions';

export interface HomeBulkActionsBarProps {
  actions: ReturnType<typeof useVacancyBoardActions>;
}

const CLOSE_ICON = <Icon icon={X} size="xs" />;
const TRASH_ICON = <Icon icon={Trash2} size="xs" />;

/** Actions for the selected cards: clear selection, add / remove a tag, delete. */
export default function HomeBulkActionsBar({
  actions,
}: HomeBulkActionsBarProps): React.ReactElement {
  const { t } = useTranslation();
  const hasTag = actions.bulkTagInput.trim() !== '';

  return (
    <div className={styles.selection}>
      <div className={styles.group}>
        <Badge variant="solid" tone="primary" size="sm">
          {t('kanban.selected_count', { count: actions.selectedIds.length })}
        </Badge>
        <Button
          variant="ghost"
          size="icon-sm"
          onClick={() => actions.setSelectedIds([])}
          title={t('kanban.clear_selection')}
          aria-label={t('kanban.clear_selection')}
        >
          {CLOSE_ICON}
        </Button>
      </div>

      <div className={styles.group}>
        <Input
          size="sm"
          className={styles.tagInput}
          placeholder={t('kanban.bulk_tag_placeholder')}
          aria-label={t('kanban.bulk_tag_placeholder')}
          value={actions.bulkTagInput}
          onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
            actions.setBulkTagInput(e.target.value)
          }
          onKeyDown={(e: React.KeyboardEvent<HTMLInputElement>) => {
            if (e.key === 'Enter') void actions.handleBulkAddTag();
          }}
        />
        <Button
          variant="secondary"
          size="sm"
          disabled={!hasTag}
          onClick={() => void actions.handleBulkAddTag()}
        >
          {t('kanban.bulk_add_tag')}
        </Button>
        <Button
          variant="secondary"
          size="sm"
          tone="danger"
          disabled={!hasTag}
          onClick={() => void actions.handleBulkRemoveTag()}
        >
          {t('kanban.bulk_remove_tag')}
        </Button>
        <span className={styles.divider} aria-hidden="true" />
        <Button
          variant="ghost"
          size="icon-sm"
          tone="danger"
          onClick={() => void actions.handleBulkDeleteSelected()}
          title={t('kanban.bulk_delete_title')}
          aria-label={t('kanban.bulk_delete_title')}
        >
          {TRASH_ICON}
        </Button>
      </div>
    </div>
  );
}
