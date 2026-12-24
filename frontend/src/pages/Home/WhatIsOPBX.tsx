import { Link } from 'react-router-dom';
import { Button } from '@/components/ui/button';
import { ArrowRight, Bot, BrainCircuit, Users } from 'lucide-react';
import { PlatformRing } from './PlatformRing';
import { SectionLabel } from './SectionLabel';
import { type StoryCard, StoryCards } from './StoryCards';
import { ApprovalScene, CoverageScene, SupervisorScene } from './WhatIsOPBXScenes';

export const outcomes: StoryCard[] = [
  {
    icon: Bot,
    title: 'Scale Calls, Not Payroll',
    description:
      'Be there for customers day and night, without hiring for every peak. AI agents from 70+ platforms take the routine calls and share the load, with your team as the fallback.',
    result: 'More capacity from the same team',
    Scene: CoverageScene,
  },
  {
    icon: BrainCircuit,
    title: 'Just Ask for Changes',
    description:
      'Stop paying for a specialist every time the business changes. Tell Claude, Codex or any AI tool that supports MCP what you need, and 112 built-in tools do the work. Risky actions wait for a second, confirming step.',
    result: 'Lower running costs, faster changes',
    Scene: ApprovalScene,
  },
  {
    icon: Users,
    title: 'People Stay in Charge',
    description:
      'Save your best people for the calls that win and keep customers. Supervisors see calls live, coach an agent privately or step in, so service quality never depends on AI alone.',
    result: 'AI speed with human judgment',
    Scene: SupervisorScene,
  },
];

export const businessCase = [
  {
    title: 'Lower total cost',
    description: 'The software costs $0 a month, with no per-user license and no desk phones to buy. You pay for the calls and the AI you use.',
  },
  {
    title: 'Lower risk',
    description: 'It is open source under the MIT license. You can read it, host it and keep it, so no vendor can lock you in.',
  },
  {
    title: 'Faster time to value',
    description: 'Start free in our cloud, prove it on one phone number, then roll it out team by team.',
  },
  {
    title: 'Future-ready AI',
    description: 'When a better AI agent comes along, connect it and keep your numbers, your routing and your team as they are.',
  },
];

export function WhatIsOPBX() {
  return (
    <section id="what-is-opbx" className="py-20 md:py-32">
      <div className="container mx-auto px-4">
        <div className="text-center mb-16">
          <SectionLabel>AI-First Open Source PBX</SectionLabel>
          <h2 className="text-3xl md:text-[2.5rem] md:leading-tight font-bold mb-4 text-foreground">What is OPBX?</h2>
          <p className="text-lg text-muted-foreground max-w-3xl mx-auto">
            OPBX is the open-source phone system and call center where AI agents and your people work as one team.
            Answer more customers, spend less on running the system, and own the platform your business talks on.
          </p>
        </div>

        <StoryCards cards={outcomes} />

        <div className="max-w-4xl mx-auto my-12">
          <PlatformRing />
        </div>

        <div className="mx-auto max-w-7xl rounded-2xl border border-brand/40 bg-brand/10 p-6 md:p-10">
          <div className="mb-8 text-center">
            <h3 className="mb-4 font-display text-2xl font-bold leading-tight tracking-tight text-foreground md:text-[2rem]">
              The Business Case, Ready to Share
            </h3>
            <p className="text-lg text-muted-foreground max-w-3xl mx-auto">
              You see why it works. Here is what to tell the people who sign off on it.
            </p>
          </div>
          <dl className="mb-8 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            {businessCase.map(({ title, description }) => (
              <div key={title} className="rounded-xl border border-border bg-card p-5">
                <dt className="mb-2 text-xl font-semibold text-brand-light">{title}</dt>
                <dd className="text-base text-muted-foreground">{description}</dd>
              </div>
            ))}
          </dl>
          <div className="text-center">
            <Button size="lg" asChild className="h-11 px-5 text-[0.9375rem] font-semibold">
              <Link to="/ui/register">
                Get Started Free
                <ArrowRight className="ml-2 h-5 w-5" />
              </Link>
            </Button>
          </div>
        </div>
      </div>
    </section>
  );
}
