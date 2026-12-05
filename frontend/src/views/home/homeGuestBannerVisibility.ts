import type { User } from '../../types/models';

/** The “save your progress” banner is for guests who already collected a couple of vacancies. */
export function isGuestBannerVisible(
  user: User | null | undefined,
  vacancyCount: number,
  dismissed: boolean,
): boolean {
  return Boolean(user?.is_anonymous) && vacancyCount >= 2 && !dismissed;
}
