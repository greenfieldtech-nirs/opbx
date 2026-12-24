import { Bot, Brain, Sparkles } from 'lucide-react';
import { AskAiScene, BlueprintScene, PipelineScene } from './BuiltDifferentScenes';
import { type StoryCard, StoryCards } from './StoryCards';
import { SectionLabel } from './SectionLabel';

export const pillars: StoryCard[] = [
  {
    icon: Brain,
    title: 'Human Architected',
    description:
      'Trust your calls to people who know phone systems. Architects with decades of telecom experience decide how OPBX scales, stays secure, and keeps working, so your customers are never the test.',
    result: 'A foundation you can rely on',
    Scene: BlueprintScene,
  },
  {
    icon: Sparkles,
    title: 'Vibe Coded',
    description:
      'Get the features you need sooner. Our team builds with AI at its side, so a good idea becomes a working feature faster, and people and automated tests check the work along the way.',
    result: 'Faster progress, with checks built in',
    Scene: PipelineScene,
  },
  {
    icon: Bot,
    title: 'AI Coding Ready',
    description:
      'Make the phone system fit your business, not the other way round. The code is open and documented for AI tools like Claude and Codex, so you can add what you need without waiting for a vendor.',
    result: 'Your phone system, your rules',
    Scene: AskAiScene,
  },
];

export function BuiltDifferent() {
  return (
    <section id="built-different" className="bg-card/30 border-y border-border py-20 md:py-32">
      <div className="container mx-auto px-4">
        <div className="text-center mb-16">
          <SectionLabel icon={Sparkles}>Built Different</SectionLabel>
          <h2 className="text-3xl md:text-[2.5rem] md:leading-tight font-bold mb-4 text-foreground">
            Decades of Telecom Experience, at the Speed of AI
          </h2>
          <p className="text-lg text-muted-foreground max-w-3xl mx-auto">
            Most phone systems make you choose between proven and modern. OPBX is designed by experts and built with AI, so your business gets both.
          </p>
        </div>

        <StoryCards cards={pillars} />
      </div>
    </section>
  );
}
