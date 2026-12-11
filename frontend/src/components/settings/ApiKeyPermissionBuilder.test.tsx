import { createContext, useContext, type ReactNode } from 'react';
import { describe, it, expect, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import { ApiKeyPermissionBuilder } from './ApiKeyPermissionBuilder';
import type { ApiKeyPermission } from '@/services/apiKeys.service';

// Radix Select is not drivable in jsdom; a native select keeps the test on our onChange logic.
vi.mock('@/components/ui/select', () => {
  const Ctx = createContext<{ value: string; onValueChange: (v: string) => void }>({
    value: '',
    onValueChange: () => {},
  });
  return {
    Select: ({
      value,
      onValueChange,
      children,
    }: {
      value: string;
      onValueChange: (v: string) => void;
      children: ReactNode;
    }) => <Ctx.Provider value={{ value, onValueChange }}>{children}</Ctx.Provider>,
    SelectTrigger: ({ 'aria-label': label }: { 'aria-label': string }) => {
      const { value, onValueChange } = useContext(Ctx);
      return (
        <select aria-label={label} value={value} onChange={(e) => onValueChange(e.target.value)}>
          <option value="none">No Access</option>
          <option value="read">Read</option>
          <option value="write">Write</option>
        </select>
      );
    },
    SelectValue: () => null,
    SelectContent: () => null,
    SelectItem: () => null,
  };
});

const RESOURCES = ['extensions', 'queues', 'call-originations', 'call-originations-external'];

const ORIGINATION_SLUGS = ['call-originations', 'call-originations-external'];
const BULK_BUTTONS = [
  ['Grant Read-Only All', 'read'],
  ['Grant Write All', 'write'],
] as const;

function setup(value: ApiKeyPermission[] = []) {
  const onChange = vi.fn();
  render(<ApiKeyPermissionBuilder resources={RESOURCES} value={value} onChange={onChange} />);
  return onChange;
}

describe('ApiKeyPermissionBuilder set all', () => {
  it('grants write on every resource except the origination ones', () => {
    const onChange = setup();

    fireEvent.click(screen.getByRole('button', { name: 'Grant Write All' }));

    expect(onChange).toHaveBeenCalledWith([
      { resource: 'extensions', level: 'write' },
      { resource: 'queues', level: 'write' },
    ]);
  });

  it('grants read on every resource except the origination ones', () => {
    const onChange = setup();

    fireEvent.click(screen.getByRole('button', { name: 'Grant Read-Only All' }));

    expect(onChange).toHaveBeenCalledWith([
      { resource: 'extensions', level: 'read' },
      { resource: 'queues', level: 'read' },
    ]);
  });

  // On purpose: an earlier explicit grant survives set-all; the backend refuses unknown slugs on save.
  it.each(ORIGINATION_SLUGS.flatMap((slug) => BULK_BUTTONS.map((b) => [slug, ...b] as const)))(
    'keeps an earlier explicit grant of %s on %s',
    (slug, buttonName, level) => {
      const onChange = setup([{ resource: slug, level: 'write' }]);

      fireEvent.click(screen.getByRole('button', { name: buttonName }));

      expect(onChange).toHaveBeenCalledWith([
        { resource: 'extensions', level },
        { resource: 'queues', level },
        { resource: slug, level: 'write' },
      ]);
    },
  );

  it('clears every slug on disable all', () => {
    const onChange = setup([{ resource: 'call-originations-external', level: 'read' }]);

    fireEvent.click(screen.getByRole('button', { name: 'Disable All' }));

    expect(onChange).toHaveBeenCalledWith([]);
  });

  it.each([
    ['call-originations', 'Call Originations access level'],
    ['call-originations-external', 'Call Originations External access level'],
  ])('grants %s on its own through its select', (slug, label) => {
    const onChange = setup();

    fireEvent.change(screen.getByLabelText(label), { target: { value: 'write' } });

    expect(onChange).toHaveBeenCalledWith([{ resource: slug, level: 'write' }]);
  });
});
