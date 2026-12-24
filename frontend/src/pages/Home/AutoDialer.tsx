import { Headset, ListChecks, PhoneOutgoing, TrendingUp } from 'lucide-react';
import { AnswerScene, DialListScene, LiveCampaignScene } from './AutoDialerScenes';
import { type StoryCard, StoryCards } from './StoryCards';
import { SectionLabel } from './SectionLabel';

export const dialerBenefits: StoryCard[] = [
  {
    icon: ListChecks,
    title: 'Call the Whole List',
    description:
      'Win back the hours your team spends dialing. Upload your numbers, choose the days, the hours and the pace, and OPBX works through the list for you, up to 50 calls at a time in each campaign.',
    result: 'Every lead gets a call',
    Scene: DialListScene,
  },
  {
    icon: Headset,
    title: 'Put Answers to Work',
    description:
      'Reach people while they are on the line. Answered calls go straight to an AI agent, a ring group or a call queue, and OPBX can wait for a free agent before it dials the next number.',
    result: 'More talking, less waiting',
    Scene: AnswerScene,
  },
  {
    icon: TrendingUp,
    title: 'Improve as You Go',
    description:
      'See what works while there is still time to act. Watch results live, pause and resume when you like, rotate your caller IDs, and let OPBX retry busy and unanswered numbers later.',
    result: 'More answers from the same list',
    Scene: LiveCampaignScene,
  },
];

export function AutoDialer() {
  return (
    <section id="auto-dialer" className="bg-card/30 border-y border-border py-20 md:py-32">
      <div className="container mx-auto px-4">
        <div className="text-center mb-16">
          <SectionLabel icon={PhoneOutgoing}>Auto Dialer</SectionLabel>
          <h2 className="text-3xl md:text-[2.5rem] md:leading-tight font-bold mb-4 text-foreground">
            Your Team Does the Talking, OPBX Does the Dialing
          </h2>
          <p className="text-lg text-muted-foreground max-w-3xl mx-auto">
            Your next customers are on a list that nobody has time to call. OPBX calls them for you, and hands each answer to an AI agent or your team.
          </p>
        </div>

        <StoryCards cards={dialerBenefits} />
      </div>
    </section>
  );
}
