import { toast } from 'sonner';

/** A non-blocking warning the API returns next to a successful save. */
export interface SaveWarning {
  code: string;
  field: string;
  message: string;
}

/** A save response body that may carry warnings. */
export type WithWarnings<T> = T & { warnings?: SaveWarning[] };

const WARNING_DURATION_MS = 10000;

export function showSaveWarnings(warnings?: SaveWarning[]): void {
  warnings?.forEach((warning) => toast.warning(warning.message, { duration: WARNING_DURATION_MS }));
}
