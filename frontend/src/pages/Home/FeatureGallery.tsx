import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Card } from '@/components/ui/card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { cn } from '@/lib/utils';
import {
  BarChart3,
  Bot,
  BrainCircuit,
  ChevronLeft,
  ChevronRight,
  Clock,
  KeyRound,
  Mic,
  MonitorSmartphone,
  Network,
  Pause,
  Phone,
  PhoneCall,
  Play,
  Radio,
  Settings,
  Shield,
  Users,
  Voicemail,
  Workflow,
  Zap,
  ZoomIn,
} from 'lucide-react';
import { usePauseOffScreen } from './usePauseOffScreen';
import styles from './FeatureGallery.module.css';
import { SectionLabel } from './SectionLabel';

type FeatureStatus = 'production' | 'development';

type Feature = {
  icon: typeof Bot;
  title: string;
  description: string;
  /** File name in src/assets/features, without the extension. */
  screenshot: string;
  status: FeatureStatus;
};

export const features: Feature[] = [
  {
    icon: Bot,
    title: 'AI Voice Agents',
    description:
      'Give callers an answer day and night without adding headcount. Connect voice agents from more than 70 platforms, or host your own with Dograh, and let them take the routine calls while your team handles the ones that need a person.',
    screenshot: 'ai-voice-agents',
    status: 'production',
  },
  {
    icon: Phone,
    title: 'Auto Dialer',
    description:
      'Reach more customers with the team you already have. Load your lists, set the calling hours and the pace, and OPBX dials for you, can retry unanswered numbers, and connects live answers to an AI agent or your staff.',
    screenshot: 'auto-dialer',
    status: 'production',
  },
  {
    icon: BarChart3,
    title: 'Call Tracking',
    description:
      'Find out which marketing makes the phone ring, so you can put your budget where it works. Call Tracking will link calls to campaigns through tracking numbers, website snippets, and analytics.',
    screenshot: 'call-tracking',
    status: 'development',
  },
  {
    icon: Workflow,
    title: 'AI Load Balancers',
    description:
      'Keep your AI service running when a provider has a bad day. Share calls across several agents, try a new one on a small part of your traffic, and fall back to your own people if every agent fails.',
    screenshot: 'ai-load-balancers',
    status: 'production',
  },
  {
    icon: PhoneCall,
    title: 'Smart Call Routing',
    description:
      'Stop losing customers to wrong transfers. Send each number straight to the right person, team, menu, queue, or AI agent, and change the route yourself in minutes when the business changes.',
    screenshot: 'smart-call-routing',
    status: 'production',
  },
  {
    icon: Users,
    title: 'Ring Groups',
    description:
      'Turn more incoming calls into conversations. Ring the whole team at once, take turns, or follow a set order, and send unanswered calls to a backup so a sales opportunity never just rings out.',
    screenshot: 'ring-groups',
    status: 'production',
  },
  {
    icon: Mic,
    title: 'IVR Menus',
    description:
      'Let callers reach the right team on their own and free your staff from acting as a switchboard. Build menus with your own recordings or text-to-speech, and send each choice to a person, a queue, or an AI agent.',
    screenshot: 'ivr-menus',
    status: 'production',
  },
  {
    icon: Clock,
    title: 'Business Hours',
    description:
      'Keep winning business after the office closes. Set weekly hours, import public holidays, and send after-hours callers to an AI agent or an on-call team instead of an unanswered phone.',
    screenshot: 'business-hours',
    status: 'production',
  },
  {
    icon: Radio,
    title: 'Real-Time Monitoring',
    description:
      'Catch a call that is going wrong while you can still save it. See live calls as they happen, then listen in, coach your agent privately, or join the conversation.',
    screenshot: 'real-time-monitoring',
    status: 'production',
  },
  {
    icon: Voicemail,
    title: 'Voicemail',
    description:
      'Hear from the callers you missed. When nobody picks up, callers can leave a message for the extension, and its user gets it by email with the recording attached and can play it in OPBX.',
    screenshot: 'voicemail',
    status: 'production',
  },
  {
    icon: Settings,
    title: 'Call Recording',
    description:
      'Settle disputes with facts and coach your team with real calls. Record calls automatically, play them back from the call log, and decide by role who can listen.',
    screenshot: 'call-recording',
    status: 'production',
  },
  {
    icon: Network,
    title: 'Trunk Management',
    description:
      'Choose your carriers and keep control of what your calls cost. Connect the SIP providers you prefer, manage inbound and outbound trunks in one place, and set them up faster with the built-in configuration cheatsheet.',
    screenshot: 'trunk-management',
    status: 'production',
  },
  {
    icon: MonitorSmartphone,
    title: 'Web Phone',
    description:
      'Get your team on calls from any browser, with no desk phones to buy. Staff can call, transfer, and add a third person, and you can embed the dialer in your CRM so they never leave the customer record.',
    screenshot: 'web-phone',
    status: 'production',
  },
  {
    icon: BrainCircuit,
    title: 'MCP Server for AI Agents',
    description:
      'Spend less time and money on phone system administration. Tell Claude, Codex, Cursor, or another AI agent what you need, and 112 tools let it do the work, with a confirmation step before risky changes.',
    screenshot: 'mcp-server',
    status: 'production',
  },
  {
    icon: KeyRound,
    title: 'Scoped API Keys',
    description:
      'Connect your CRM, reports, and automations without opening up the whole phone system. Give each integration read or write access to only what it needs, and revoke its key at any time.',
    screenshot: 'scoped-api-keys',
    status: 'production',
  },
  {
    icon: Shield,
    title: 'Enterprise Security',
    description:
      'Lower your risk of toll fraud, nuisance calls, and exposed customer data. Control access by role, keep each organization isolated, block unwanted callers, allow only approved destinations, and audit platform changes.',
    screenshot: 'enterprise-security',
    status: 'production',
  },
];

const screenshots = import.meta.glob<string>('../../assets/features/*.webp', { eager: true, import: 'default' });

export function FeatureGallery() {
  const [index, setIndex] = useState(0);
  const [zoomed, setZoomed] = useState(false);
  const [playing, setPlaying] = useState(() => !window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  const galleryRef = usePauseOffScreen<HTMLDivElement>();
  const zoomButtonRef = useRef<HTMLButtonElement>(null);
  const listRef = useRef<HTMLDivElement>(null);

  const step = (by: number) => setIndex((i) => (i + by + features.length) % features.length);
  /** The visitor takes over: show what they picked and stop the slideshow. */
  const pick = (show: () => void) => {
    show();
    setPlaying(false);
  };

  // Keeps the current feature in view in the sideways strip of small screens, without scrolling the page.
  useEffect(() => {
    const list = listRef.current;
    const tab = list?.children[index] as HTMLElement | undefined;
    if (list && tab) list.scrollLeft = tab.offsetLeft - (list.clientWidth - tab.offsetWidth) / 2;
  }, [index]);

  return (
    <section id="features" className="container mx-auto px-4 py-20 md:py-32">
      <div className="text-center mb-16">
        <SectionLabel icon={Zap}>Features</SectionLabel>
        <h2 className="text-3xl md:text-[2.5rem] md:leading-tight font-bold mb-4 text-foreground">Everything You Need</h2>
        <p className="text-lg text-muted-foreground max-w-3xl mx-auto">
          A complete business PBX solution with powerful features that scale with your organization
        </p>
      </div>

      <Card className="max-w-7xl mx-auto bg-card border-border p-4 md:p-6">
        <Tabs
          ref={galleryRef}
          data-offscreen=""
          value={features[index].screenshot}
          onValueChange={(value) => pick(() => setIndex(features.findIndex((f) => f.screenshot === value)))}
          orientation="vertical"
          className="grid gap-6 lg:grid-cols-[19rem_minmax(0,1fr)]"
        >
          {/* A sideways-scrolling strip on small screens, a list on the left from lg up. */}
          <TabsList
            ref={listRef}
            aria-label="Features"
            className="relative flex h-auto w-full min-w-0 items-stretch justify-start gap-1 overflow-x-auto scroll-smooth bg-transparent p-1 text-muted-foreground lg:flex-col lg:overflow-visible"
          >
            {features.map((feature) => (
              <TabsTrigger
                key={feature.screenshot}
                value={feature.screenshot}
                // Also pauses on a click on the feature that is already showing.
                onClick={() => setPlaying(false)}
                className="shrink-0 justify-start gap-3 rounded-md px-3 py-2 text-[0.9375rem] hover:bg-brand/10 hover:text-foreground focus-visible:ring-brand focus-visible:ring-offset-0 data-[state=active]:bg-brand/20 data-[state=active]:text-foreground"
              >
                <feature.icon className="h-5 w-5 shrink-0 text-brand-light" />
                {feature.title}
              </TabsTrigger>
            ))}
          </TabsList>

          <div className="min-w-0">
            {/* All panels stay mounted in one grid cell, so screenshots are loaded before they are picked and the height never jumps.
                The new screenshot fades in over the old one; the old text fades out before the new text fades in. */}
            <div className="grid min-w-0">
              {features.map((feature) => (
                <TabsContent
                  key={feature.screenshot}
                  value={feature.screenshot}
                  forceMount
                  className="group col-start-1 row-start-1 mt-0 min-w-0 rounded-lg transition-[visibility] duration-250 focus-visible:ring-brand focus-visible:ring-offset-0 data-[state=active]:z-10 data-[state=inactive]:invisible"
                >
                  <div className="relative overflow-hidden rounded-lg border border-border transition-opacity duration-250 group-data-[state=inactive]:opacity-0 group-data-[state=inactive]:delay-250 group-data-[state=inactive]:duration-0">
                    <img
                      src={screenshots[`../../assets/features/${feature.screenshot}.webp`]}
                      alt={`${feature.title} in OPBX`}
                      loading="lazy"
                      decoding="sync"
                      className="aspect-[1400/847] w-full object-cover object-top"
                    />
                    <span
                      className={cn(
                        'absolute right-2 top-2 rounded-full px-3 py-1 text-sm font-bold shadow-lg md:right-4 md:top-4 md:px-4 md:py-2 md:text-base',
                        feature.status === 'development' ? 'bg-amber-400 text-black' : 'bg-green-700 text-white'
                      )}
                    >
                      {feature.status === 'development' ? 'Under Development' : 'Production Ready'}
                    </span>
                    <Button
                      size="icon"
                      aria-label={`Enlarge the ${feature.title} screenshot`}
                      onClick={(event) => {
                        zoomButtonRef.current = event.currentTarget;
                        pick(() => setZoomed(true));
                      }}
                      className="absolute bottom-2 right-2 h-11 w-11 rounded-full shadow-lg md:bottom-4 md:right-4"
                    >
                      <ZoomIn className="h-5 w-5" />
                    </Button>
                  </div>
                  <div className="mt-6 transition-opacity delay-150 duration-150 group-data-[state=inactive]:opacity-0 group-data-[state=inactive]:delay-0">
                    <h3 className="text-[1.375rem] font-semibold leading-snug text-foreground">{feature.title}</h3>
                    <p className="mt-2 text-base text-muted-foreground">{feature.description}</p>
                  </div>
                </TabsContent>
              ))}
            </div>
            <div role="group" aria-label="Slideshow controls" className="mt-6 flex items-center gap-3 border-t border-border pt-4">
              <Button variant="outline" size="icon" className="shrink-0" aria-label="Previous feature" onClick={() => pick(() => step(-1))}>
                <ChevronLeft className="h-5 w-5" />
              </Button>
              <Button
                size="icon"
                className="shrink-0"
                aria-label={playing ? 'Pause slideshow' : 'Play slideshow'}
                onClick={() => setPlaying(!playing)}
              >
                {playing ? <Pause className="h-5 w-5" /> : <Play className="h-5 w-5" />}
              </Button>
              <Button variant="outline" size="icon" className="shrink-0" aria-label="Next feature" onClick={() => pick(() => step(1))}>
                <ChevronRight className="h-5 w-5" />
              </Button>
              <div className="h-1.5 grow overflow-hidden rounded-full bg-brand/20">
                <div
                  key={index}
                  data-testid="slideshow-clock"
                  data-paused={playing ? undefined : ''}
                  onAnimationEnd={() => step(1)}
                  className={`${styles.clock} h-full bg-brand`}
                />
              </div>
              <span className="shrink-0 font-mono text-sm tabular-nums text-muted-foreground">
                {index + 1} / {features.length}
              </span>
            </div>
          </div>
        </Tabs>
      </Card>

      <Dialog open={zoomed} onOpenChange={setZoomed}>
        {/* As large as the window allows, but never narrower than 80% of it: a low window scrolls instead. */}
        <DialogContent
          aria-describedby={undefined}
          onCloseAutoFocus={(event) => {
            event.preventDefault();
            zoomButtonRef.current?.focus();
          }}
          className="home-dark max-h-[96vh] w-[max(80vw,min(94vw,calc((92vh-3rem)*1400/847)))] max-w-none gap-0 overflow-y-auto border-border p-0 text-foreground"
        >
          <DialogTitle className="flex h-12 items-center px-4 pr-12">{features[index].title}</DialogTitle>
          <img
            src={screenshots[`../../assets/features/${features[index].screenshot}.webp`]}
            alt={`${features[index].title} in OPBX`}
            className="w-full"
          />
        </DialogContent>
      </Dialog>
    </section>
  );
}
