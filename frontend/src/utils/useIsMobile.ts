import { useMediaQuery } from "@blueprint/ui-kit";

export function useIsMobile() {
  return useMediaQuery<boolean>(false, { mobile: true });
}