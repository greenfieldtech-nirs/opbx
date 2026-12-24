import { Card } from '@/components/ui/card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { cn } from '@/lib/utils';
import {
  BarChart3,
  Bot,
  BrainCircuit,
  Clock,
  KeyRound,
  Mic,
  MonitorSmartphone,
  Network,
  Phone,
  PhoneCall,
  Radio,
  Settings,
  Shield,
  Users,
  Workflow,
  Zap,
} from 'lucide-react';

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
    description: 'Cloud and OSS Dograh integration plus generic AI assistant support.',
    screenshot: 'ai-voice-agents',
    status: 'production',
  },
  {
    icon: Phone,
    title: 'Auto Dialer',
    description: 'Outbound campaign manager with distribution lists and scheduling.',
    screenshot: 'auto-dialer',
    status: 'production',
  },
  {
    icon: BarChart3,
    title: 'Call Tracking',
    description: 'Campaign tracking, DNI snippets, and analytics.',
    screenshot: 'call-tracking',
    status: 'development',
  },
  {
    icon: Workflow,
    title: 'AI Load Balancers',
    description: 'Distribute inbound calls across AI assistants.',
    screenshot: 'ai-load-balancers',
    status: 'production',
  },
  {
    icon: PhoneCall,
    title: 'Smart Call Routing',
    description: 'Route calls to extensions, ring groups, IVR, or AI assistants.',
    screenshot: 'smart-call-routing',
    status: 'production',
  },
  {
    icon: Users,
    title: 'Ring Groups',
    description: 'Simultaneous, round-robin, and weighted ringing strategies.',
    screenshot: 'ring-groups',
    status: 'production',
  },
  {
    icon: Mic,
    title: 'IVR Menus',
    description: 'Interactive voice response with custom routing logic.',
    screenshot: 'ivr-menus',
    status: 'production',
  },
  {
    icon: Clock,
    title: 'Business Hours',
    description: 'Time-of-day, holiday, and custom schedule routing.',
    screenshot: 'business-hours',
    status: 'production',
  },
  {
    icon: Radio,
    title: 'Real-Time Monitoring',
    description: 'Live call dashboard with presence and session updates.',
    screenshot: 'real-time-monitoring',
    status: 'production',
  },
  {
    icon: Settings,
    title: 'Call Recording',
    description: 'Automatic recording with secure storage and compliance.',
    screenshot: 'call-recording',
    status: 'production',
  },
  {
    icon: Network,
    title: 'Trunk Management',
    description: 'Create and manage inbound and outbound SIP trunks, with a built-in configuration cheatsheet.',
    screenshot: 'trunk-management',
    status: 'production',
  },
  {
    icon: MonitorSmartphone,
    title: 'Web Phone',
    description: 'Browser-based softphone with dialer, call log, and supervisor coaching.',
    screenshot: 'web-phone',
    status: 'production',
  },
  {
    icon: BrainCircuit,
    title: 'MCP Server for AI Agents',
    description: '112 tools let Claude, Cursor, and other AI agents manage the PBX via the Model Context Protocol.',
    screenshot: 'mcp-server',
    status: 'production',
  },
  {
    icon: KeyRound,
    title: 'Scoped API Keys',
    description: 'Fine-grained, per-resource API keys for safe automation and integrations.',
    screenshot: 'scoped-api-keys',
    status: 'production',
  },
  {
    icon: Shield,
    title: 'Enterprise Security',
    description: 'RBAC, multi-tenant isolation, inbound blacklist, outbound whitelist, and audit logging.',
    screenshot: 'enterprise-security',
    status: 'production',
  },
];

const screenshots = import.meta.glob<string>('../../assets/features/*.webp', { eager: true, import: 'default' });

export function FeatureGallery() {
  return (
    <section id="features" className="container mx-auto px-4 py-20 md:py-32">
      <div className="text-center mb-16">
        <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full border border-border bg-card/50 mb-6">
          <Zap className="h-4 w-4 text-primary" />
          <span className="text-xl font-medium text-muted-foreground">Features</span>
        </div>
        <h2 className="text-3xl md:text-5xl font-bold mb-4 text-foreground">Everything You Need</h2>
        <p className="text-2xl text-muted-foreground max-w-3xl mx-auto">
          A complete business PBX solution with powerful features that scale with your organization
        </p>
      </div>

      <Card className="max-w-7xl mx-auto bg-card border-border p-4 md:p-6">
        <Tabs
          defaultValue={features[0].screenshot}
          orientation="vertical"
          className="grid gap-6 lg:grid-cols-[19rem_minmax(0,1fr)]"
        >
          {/* A sideways-scrolling strip on small screens, a list on the left from lg up. */}
          <TabsList
            aria-label="Features"
            className="flex h-auto w-full min-w-0 items-stretch justify-start gap-1 overflow-x-auto bg-transparent p-1 text-muted-foreground lg:flex-col lg:overflow-visible"
          >
            {features.map((feature) => (
              <TabsTrigger
                key={feature.screenshot}
                value={feature.screenshot}
                className="shrink-0 justify-start gap-3 rounded-md px-3 py-2 text-lg hover:bg-primary/10 hover:text-foreground focus-visible:ring-primary focus-visible:ring-offset-0 data-[state=active]:bg-primary/20 data-[state=active]:text-foreground"
              >
                <feature.icon className="h-5 w-5 shrink-0 text-primary" />
                {feature.title}
              </TabsTrigger>
            ))}
          </TabsList>

          {features.map((feature) => (
            <TabsContent
              key={feature.screenshot}
              value={feature.screenshot}
              className="mt-0 min-w-0 rounded-lg focus-visible:ring-primary focus-visible:ring-offset-0"
            >
              <div className="relative overflow-hidden rounded-lg border border-border">
                <img
                  src={screenshots[`../../assets/features/${feature.screenshot}.webp`]}
                  alt={`${feature.title} in OPBX`}
                  loading="lazy"
                  className="aspect-[1400/847] w-full object-cover object-top"
                />
                <span
                  className={cn(
                    'absolute right-2 top-2 rounded-full px-3 py-1 text-sm font-bold shadow-lg md:right-4 md:top-4 md:px-5 md:py-2 md:text-xl',
                    feature.status === 'development' ? 'bg-amber-400 text-black' : 'bg-green-700 text-white'
                  )}
                >
                  {feature.status === 'development' ? 'Under Development' : 'Production Ready'}
                </span>
              </div>
              <h3 className="mt-6 text-3xl font-bold text-foreground">{feature.title}</h3>
              <p className="mt-2 text-xl text-muted-foreground">{feature.description}</p>
            </TabsContent>
          ))}
        </Tabs>
      </Card>
    </section>
  );
}
