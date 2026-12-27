import { beforeEach, describe, expect, it, vi } from 'vitest';
import { toast } from 'sonner';
import { showSaveWarnings } from '@/lib/saveWarnings';

vi.mock('sonner', () => ({ toast: { warning: vi.fn() } }));

describe('showSaveWarnings', () => {
  beforeEach(() => {
    vi.mocked(toast.warning).mockClear();
  });

  it('shows one toast per warning with the API message', () => {
    showSaveWarnings([
      { code: 'a', field: 'forward_to', message: 'First message' },
      { code: 'b', field: 'forward_to', message: 'Second message' },
    ]);

    expect(toast.warning).toHaveBeenCalledTimes(2);
    expect(toast.warning).toHaveBeenNthCalledWith(1, 'First message', expect.anything());
    expect(toast.warning).toHaveBeenNthCalledWith(2, 'Second message', expect.anything());
  });

  it('keeps each warning open until the user closes it', () => {
    showSaveWarnings([{ code: 'a', field: 'forward_to', message: 'First message' }]);

    expect(toast.warning).toHaveBeenCalledWith(
      'First message',
      expect.objectContaining({ duration: Infinity, closeButton: true })
    );
  });

  it('shows nothing for undefined', () => {
    showSaveWarnings(undefined);

    expect(toast.warning).not.toHaveBeenCalled();
  });

  it('shows nothing for an empty list', () => {
    showSaveWarnings([]);

    expect(toast.warning).not.toHaveBeenCalled();
  });
});
