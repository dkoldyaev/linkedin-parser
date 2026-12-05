import React from 'react';
import styles from './AppHeader.module.css';
import type { User } from '../../../types/models';

export interface AppHeaderAvatarProps {
  user: User;
}

/** User picture, or the first letter of the name / email when there is none. */
export default function AppHeaderAvatar({ user }: AppHeaderAvatarProps): React.ReactElement {
  const displayName = user.name || user.email || '';

  if (user.picture) {
    return <img src={user.picture} alt={displayName} className={styles.avatar} />;
  }

  return (
    <span className={styles.avatarPlaceholder} aria-hidden="true">
      {displayName.charAt(0).toUpperCase() || 'U'}
    </span>
  );
}
