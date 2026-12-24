import { type ComponentType, useState } from 'react';
import { CheckCircle2, type LucideIcon } from 'lucide-react';
import { cn } from '@/lib/utils';
import { usePauseOffScreen } from './usePauseOffScreen';
import styles from './StoryCards.module.css';

export type StoryCard = {
  /** Shown in front of the title; without one the card shows its number. */
  icon?: LucideIcon;
  title: string;
  description: string;
  result: string;
  Scene: ComponentType;
};

/** A row of cards whose animated scenes play one after another. */
export function StoryCards({ cards }: { cards: StoryCard[] }) {
  const [active, setActive] = useState(0);
  // The cards play only while on screen; CSS does the rest.
  const listRef = usePauseOffScreen<HTMLOListElement>();

  return (
    <ol ref={listRef} data-offscreen="" className="grid grid-cols-1 lg:grid-cols-3 gap-8 max-w-7xl mx-auto">
      {cards.map(({ icon: Icon, title, description, result, Scene }, i) => (
        <li
          key={title}
          onMouseEnter={() => setActive(i)}
          className={cn(
            'flex flex-col overflow-hidden rounded-2xl border bg-card transition-[border-color,box-shadow] duration-500',
            i === active ? `${styles.playing} border-brand shadow-xl shadow-brand/20` : 'border-border',
            i < active && styles.done
          )}
        >
          <div className="h-1.5 bg-brand/15">
            {/* The bar is the clock: when it is full, the next card plays. */}
            <div className={`${styles.bar} h-full bg-brand`} onAnimationEnd={() => setActive((i + 1) % cards.length)} />
          </div>
          <div className="border-b border-border bg-background/40 p-4">
            <Scene />
          </div>
          <div className="flex grow flex-col p-6 md:p-8">
            <h3 className="mb-3 flex items-center gap-3 text-[1.375rem] font-semibold leading-snug text-foreground">
              <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-primary text-lg text-primary-foreground">
                {Icon ? <Icon className="h-6 w-6" /> : i + 1}
              </span>
              {title}
            </h3>
            <p className="mb-6 text-base text-muted-foreground">{description}</p>
            <p className="mt-auto flex items-center gap-3 border-t border-border pt-5 text-base font-semibold text-foreground">
              <CheckCircle2 className="h-6 w-6 shrink-0 text-green-400" />
              {result}
            </p>
          </div>
        </li>
      ))}
    </ol>
  );
}
