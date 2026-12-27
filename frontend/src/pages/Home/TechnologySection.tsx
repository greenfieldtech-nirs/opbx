import { Code, Compass, GitPullRequest, ShieldCheck } from 'lucide-react';
import { GithubIcon } from '@/components/icons/GithubIcon';
import { Button } from '@/components/ui/button';
import { AiGuideScene, SafetyNetScene, ShareScene } from './TechnologyScenes';
import { SectionLabel } from './SectionLabel';
import { type StoryCard, StoryCards } from './StoryCards';

const REPO = 'https://github.com/greenfieldtech-nirs/OPBX';

export const developerBenefits: StoryCard[] = [
  {
    icon: Compass,
    title: 'Your AI Knows the Way',
    description:
      'Open the project in Claude Code, Codex or Cursor and describe your feature. Developers set the architecture and wrote it down for AI, with a guide and a map of every module, so your agent follows the design instead of guessing.',
    result: 'Start building on day one',
    Scene: AiGuideScene,
  },
  {
    icon: ShieldCheck,
    title: 'Vibe Code Without Fear',
    description:
      'Try the bold idea. About 500 test files cover the system, and tests and code checks run on every pull request, so you and your AI find a mistake before your callers do.',
    result: 'Mistakes caught before callers notice',
    Scene: SafetyNetScene,
  },
  {
    icon: GitPullRequest,
    title: 'Share What You Build',
    description:
      'Fork OPBX, build what your business needs, and keep it or give it back. Send a pull request, get a review from the maintainers, and your feature can ship to everyone who runs OPBX.',
    result: 'Your name in the project',
    Scene: ShareScene,
  },
];

export const freedoms = [
  { title: 'Read it', description: 'Every line is public, so you never have to trust a black box with your calls.' },
  { title: 'Run it', description: 'On your own server, with your own data, for as many users as you like.' },
  { title: 'Change it', description: 'Add, replace or remove anything. You need no permission and no roadmap vote.' },
  { title: 'Keep it', description: 'The MIT license lets you use, sell and share your version, with no lock-in.' },
];

const STACK = ['Laravel', 'React', 'TypeScript', 'Go', 'Java', 'Node.js', 'MySQL', 'Redis', 'Docker'];

export function TechnologySection() {
  return (
    <section id="developers" className="py-20 md:py-32">
      <div className="container mx-auto px-4">
        <div className="text-center mb-16">
          <SectionLabel icon={Code}>Built for Developers</SectionLabel>
          <h2 className="text-3xl md:text-[2.5rem] md:leading-tight font-bold mb-4 text-foreground">
            Architected by Developers, Built by AI
          </h2>
          <p className="text-lg text-muted-foreground max-w-3xl mx-auto">
            OPBX itself was built this way: developers design it, AI writes the code, and tests keep it honest. Your next feature can be built the same way.
          </p>
        </div>

        <StoryCards cards={developerBenefits} />

        <div className="mx-auto mt-8 max-w-7xl rounded-2xl border border-brand/40 bg-brand/10 p-6 md:p-10">
          <div className="grid items-center gap-10 lg:grid-cols-2">
            <div>
              <GithubIcon className="mb-5 h-12 w-12 text-foreground" />
              <h3 className="mb-4 font-display text-2xl font-bold leading-tight tracking-tight text-foreground md:text-[2rem]">
                Open Source, Down to the Last Line
              </h3>
              <p className="mb-8 text-lg text-muted-foreground">
                A phone system is too important to rent on someone else&apos;s terms. OPBX is MIT licensed, with no paid edition and no locked features. What you see on GitHub is the whole product.
              </p>
              <div className="flex flex-col gap-4 sm:flex-row">
                <Button size="lg" asChild className="h-11 px-5 text-[0.9375rem] font-semibold">
                  <a href={REPO} target="_blank" rel="noopener noreferrer">
                    <GithubIcon className="mr-2 h-5 w-5" />
                    Explore the Code
                  </a>
                </Button>
                <Button size="lg" variant="outline" asChild className="h-11 px-5 text-[0.9375rem] font-semibold">
                  <a href={`${REPO}/blob/main/CONTRIBUTING.md`} target="_blank" rel="noopener noreferrer">
                    Start Contributing
                  </a>
                </Button>
              </div>
            </div>
            <dl className="grid gap-4 sm:grid-cols-2">
              {freedoms.map(({ title, description }) => (
                <div key={title} className="rounded-xl border border-border bg-card p-5">
                  <dt className="mb-2 text-xl font-semibold text-brand-light">{title}</dt>
                  <dd className="text-base text-muted-foreground">{description}</dd>
                </div>
              ))}
            </dl>
          </div>
        </div>

        <div className="mx-auto mt-12 max-w-4xl text-center">
          <ul aria-label="Technology stack" className="mb-6 flex flex-wrap justify-center gap-2">
            {STACK.map((name) => (
              <li key={name} className="rounded-full border border-border bg-card px-3 py-1 font-mono text-sm text-muted-foreground">
                {name}
              </li>
            ))}
          </ul>
          <p className="text-base text-muted-foreground">
            A stack you and your AI already know. <span className="font-semibold text-foreground">Cloudonix carries the calls</span>, so you write features, not SIP code.
          </p>
        </div>
      </div>
    </section>
  );
}
