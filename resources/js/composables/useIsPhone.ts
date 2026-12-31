import { useMediaQuery } from '@vueuse/core';

/** Same cut-off as Tailwind's `md`: below it the phone design is used. */
export const PHONE_QUERY = '(max-width: 767px)';

export const isPhoneNow = () => window.matchMedia(PHONE_QUERY).matches;

export function useIsPhone() {
    return useMediaQuery(PHONE_QUERY);
}
