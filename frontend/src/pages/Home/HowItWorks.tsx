import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, CheckCircle2, Rocket } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { ConnectScene, LiveScene, StartScene } from './HowItWorksScenes';
import styles from './HowItWorks.module.css';

export const steps = [
  {
    title: 'Start Free Today',
    description:
      'Open an account in our cloud, or install on your own server with one guided command. The software costs $0 a month either way, so you can prove the value before you ask for a budget.',
    result: 'Your phone system, up and running',
    Scene: StartScene,
  },
  {
    title: 'Add Your Team and AI',
    description:
      'Connect your Cloudonix account and phone numbers, invite your team, and add AI agents from more than 70 platforms. There are no desk phones to buy, because a browser is all your staff need.',
    result: 'One system for your team and your AI',
    Scene: ConnectScene,
  },
  {
    title: 'Turn Calls Into Business',
    description:
      'AI takes the routine calls, your people take the ones that matter, and you see it all live. When the business changes, change the routing yourself in minutes, or ask your AI tool to do it.',
    result: 'More calls won, fewer missed',
    Scene: LiveScene,
  },
];

export function HowItWorks() {
  const [active, setActive] = useState(0);
  const listRef = useRef<HTMLOListElement>(null);

  // The steps play only while on screen; CSS does the rest.
  useEffect(() => {
    const list = listRef.current;
    if (!list) return;
    const observer = new IntersectionObserver((entries) =>
      list.classList.toggle(styles.paused, !entries[entries.length - 1].isIntersecting)
    );
    observer.observe(list);
    return () => observer.disconnect();
  }, []);

  return (
    <section id="how-it-works" className="container mx-auto px-4 py-20 md:py-32">
      <div className="text-center mb-16">
        <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full border border-border bg-card/50 mb-6">
          <Rocket className="h-4 w-4 text-primary" />
          <span className="text-xl font-medium text-muted-foreground">How It Works</span>
        </div>
        <h2 className="text-3xl md:text-5xl font-bold mb-4 text-foreground">
          From Sign-Up to Answered Calls in Three Steps
        </h2>
        <p className="text-2xl text-muted-foreground max-w-3xl mx-auto">
          No phone hardware to buy, no per-user license, and no waiting for a vendor. Start small, see it work, and grow from there.
        </p>
      </div>

      <ol ref={listRef} className={cn('grid grid-cols-1 lg:grid-cols-3 gap-8 max-w-7xl mx-auto', styles.paused)}>
        {steps.map(({ title, description, result, Scene }, i) => (
          <li
            key={title}
            onMouseEnter={() => setActive(i)}
            className={cn(
              'flex flex-col overflow-hidden rounded-2xl border bg-card transition-[border-color,box-shadow] duration-500',
              i === active ? `${styles.playing} border-primary shadow-xl shadow-primary/20` : 'border-border',
              i < active && styles.done
            )}
          >
            <div className="h-1.5 bg-primary/15">
              {/* The bar is the clock: when it is full, the next step plays. */}
              <div className={`${styles.bar} h-full bg-primary`} onAnimationEnd={() => setActive((i + 1) % steps.length)} />
            </div>
            <div className="border-b border-border bg-background/40 p-4">
              <Scene />
            </div>
            <div className="flex grow flex-col p-6 md:p-8">
              <h3 className="mb-3 flex items-center gap-3 text-3xl font-bold text-foreground">
                <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-primary text-2xl text-primary-foreground">
                  {i + 1}
                </span>
                {title}
              </h3>
              <p className="mb-6 text-xl text-muted-foreground">{description}</p>
              <p className="mt-auto flex items-center gap-3 border-t border-border pt-5 text-xl font-bold text-foreground">
                <CheckCircle2 className="h-6 w-6 shrink-0 text-green-400" />
                {result}
              </p>
            </div>
          </li>
        ))}
      </ol>

      <div className="mt-12 text-center">
        <div className="flex flex-col items-center justify-center gap-4 sm:flex-row">
          <Button size="lg" asChild className="bg-primary text-primary-foreground hover:bg-primary/90">
            <Link to="/ui/register">
              Get Started Free
              <ArrowRight className="ml-2 h-5 w-5" />
            </Link>
          </Button>
          <Button size="lg" variant="outline" asChild>
            <Link to="/install">Install It Yourself</Link>
          </Button>
        </div>
        <p className="mt-4 text-xl text-muted-foreground">Cloudonix usage billed separately.</p>
      </div>
    </section>
  );
}
