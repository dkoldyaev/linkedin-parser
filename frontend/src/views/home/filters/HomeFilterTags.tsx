import { Badge, TokenList } from '@blueprint/ui-kit';
import React from 'react';
import styles from './HomeFilterSection.module.css';

export interface HomeFilterTagsProps {
  tags: string[];
  selectedTag: string;
  onToggle: (tag: string) => void;
}

/** Clickable #tag chips; the selected one is highlighted. */
export default function HomeFilterTags({
  tags,
  selectedTag,
  onToggle,
}: HomeFilterTagsProps): React.ReactElement {
  return (
    <TokenList fullWidth={false} className={styles.tags}>
      {tags.map((tag) => {
        const isSelected = selectedTag === tag;
        return (
          <Badge
            key={tag}
            variant="chip"
            size="xs"
            tone={isSelected ? 'accent' : 'neutral'}
            interactive
            active={isSelected}
            onClick={() => onToggle(tag)}
          >
            #{tag}
          </Badge>
        );
      })}
    </TokenList>
  );
}
