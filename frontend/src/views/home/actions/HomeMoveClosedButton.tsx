import { Button, Icon } from '@blueprint/ui-kit';
import React from 'react';
import { useTranslation } from '../../../i18n/I18nContext';
import { XCircle } from 'lucide-react';

export interface HomeMoveClosedButtonProps {
  nonRejectedClosedCount: number;
  isMovingAllRejected: boolean;
  onMoveAllClosedToRejected: () => void;
}

const X_CIRCLE_ICON = <Icon icon={XCircle} size="xs" />;

/** Moves every closed vacancy that is not rejected yet into the “Rejected” column. */
export default function HomeMoveClosedButton({
  nonRejectedClosedCount,
  isMovingAllRejected,
  onMoveAllClosedToRejected,
}: HomeMoveClosedButtonProps): React.ReactElement {
  const { t } = useTranslation();

  return (
    <Button
      variant="secondary"
      size="sm"
      onClick={onMoveAllClosedToRejected}
      disabled={isMovingAllRejected}
      loading={isMovingAllRejected}
      title={t('nav.move_all_to_rejected_confirm', { count: nonRejectedClosedCount })}
      startIcon={X_CIRCLE_ICON}
    >
      {t('nav.move_all_to_rejected')} [{nonRejectedClosedCount}]
    </Button>
  );
}
