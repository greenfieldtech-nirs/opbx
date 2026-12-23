import { toast } from 'sonner';

/** A non-blocking warning the API returns next to a successful save. */
export interface SaveWarning {
  code: string;
  field: string;
  message: string;
}

/** A save response body that may carry warnings. */
export type WithWarnings<T> = T & { warnings?: SaveWarning[] };

/** Stays on screen until the user closes it, so the problem is not lost after a page change. */
export function showSaveWarnings(warnings?: SaveWarning[]): void {
  warnings?.forEach((warning) =>
    toast.warning(warning.message, { duration: Infinity, closeButton: true })
  );
}
