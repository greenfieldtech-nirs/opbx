import type { ReactNode } from 'react';
import type { LucideIcon } from 'lucide-react';

/** The small pill above a section heading. */
export function SectionLabel({ icon: Icon, children }: { icon?: LucideIcon; children: ReactNode }) {
  return (
    <div className="mb-6 inline-flex items-center gap-2 rounded-full border border-border bg-brand/10 px-3 py-1.5 font-mono text-xs font-medium uppercase tracking-[2px] text-brand-light">
      {Icon && <Icon className="h-4 w-4" />}
      {children}
    </div>
  );
}
