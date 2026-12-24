import { Link } from 'react-router-dom';
import { ArrowRight, Rocket } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { ConnectScene, LiveScene, StartScene } from './HowItWorksScenes';
import { type StoryCard, StoryCards } from './StoryCards';

export const steps: StoryCard[] = [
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

      <StoryCards cards={steps} />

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
