import { useEffect } from 'react';
import { APP_TITLE } from '@/publicPages';

/** Sets the browser title when a public page is reached by an in-app link, and gives the app its own title back on leaving. */
export function usePageTitle(title: string) {
  useEffect(() => {
    document.title = title;
    return () => {
      document.title = APP_TITLE;
    };
  }, [title]);
}
