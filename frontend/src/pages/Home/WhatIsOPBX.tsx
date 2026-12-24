import { Link } from 'react-router-dom';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { ArrowRight, Bot, BrainCircuit, Check, Users } from 'lucide-react';
import { PlatformRing } from './PlatformRing';

const highlights = [
  {
    icon: Bot,
    title: 'AI Answers the Calls',
    description:
      'Connect voice agents from 70+ AI platforms and route calls to them like any extension. Share the load between several agents, with your team as the fallback.',
    points: ['AI voice agents', 'AI load balancers', 'AI outbound campaigns'],
  },
  {
    icon: BrainCircuit,
    title: 'AI Runs the System',
    description:
      'The built-in MCP server gives Claude, Codex and other AI tools 112 tools to work with. Ask for a change in plain language. Risky actions need a second, confirming step.',
    points: ['Numbers, routing and IVR', 'Campaigns and live calls', 'Scoped API keys'],
  },
  {
    icon: Users,
    title: 'Humans Stay in Charge',
    description:
      'Your team gets a complete phone system and call center, all managed from a web interface. Supervisors can listen in, whisper or join a live call.',
    points: ['Browser web phone', 'Ring groups and call queues', 'Live call monitoring'],
  },
];

export function WhatIsOPBX() {
  return (
    <section id="what-is-opbx" className="container mx-auto px-4 py-20 md:py-32">
      <div className="max-w-6xl mx-auto">
        <div className="text-center mb-16">
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full border border-border bg-card/50 mb-6">
            <span className="text-xl font-medium text-muted-foreground">AI-First Open Source PBX</span>
          </div>
          <h2 className="text-3xl md:text-5xl font-bold mb-6 text-foreground">What is OPBX?</h2>
          <p className="text-xl text-muted-foreground max-w-3xl mx-auto leading-relaxed">
            OPBX is an open-source business phone system and call center, built for AI and humans
            to work side by side. AI voice agents answer calls next to your team, and you can run
            the system by talking to Claude, Codex or any other AI tool that supports MCP. Host it
            yourself or use our cloud, built on Cloudonix.
          </p>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-3 gap-8 mb-12">
          {highlights.map((item, idx) => (
            <Card
              key={idx}
              className="bg-card border-border hover:border-primary/50 transition-all h-full"
            >
              <CardHeader>
                <div className="h-12 w-12 rounded-lg bg-primary/10 flex items-center justify-center mb-4">
                  <item.icon className="h-6 w-6 text-primary" />
                </div>
                <CardTitle className="text-3xl text-foreground">{item.title}</CardTitle>
              </CardHeader>
              <CardContent>
                <p className="text-muted-foreground mb-4">{item.description}</p>
                <ul className="space-y-2 text-xl text-muted-foreground">
                  {item.points.map((point) => (
                    <li key={point} className="flex items-center gap-2">
                      <Check className="h-5 w-5 shrink-0 text-primary" />
                      {point}
                    </li>
                  ))}
                </ul>
              </CardContent>
            </Card>
          ))}
        </div>

        <div className="max-w-4xl mx-auto mb-12">
          <PlatformRing />
        </div>

        <div className="text-center">
          <Button size="lg" asChild className="bg-primary text-primary-foreground hover:bg-primary/90">
            <Link to="/ui/register">
              Get Started Free
              <ArrowRight className="ml-2 h-5 w-5" />
            </Link>
          </Button>
        </div>
      </div>
    </section>
  );
}
