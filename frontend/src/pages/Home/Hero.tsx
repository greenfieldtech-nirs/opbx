import { Link } from 'react-router-dom';
import { Button } from '@/components/ui/button';
import { ArrowRight } from 'lucide-react';
import { GithubIcon } from '@/components/icons/GithubIcon';
import { CallFlowAnimation } from './CallFlowAnimation';

function DiscordIcon({ className }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
      <path d="M20.317 4.37a19.791 19.791 0 0 0-4.885-1.515.074.074 0 0 0-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 0 0-5.487 0 12.64 12.64 0 0 0-.617-1.25.077.077 0 0 0-.079-.037A19.736 19.736 0 0 0 3.677 4.37a.07.07 0 0 0-.032.027C.533 9.046-.32 13.58.099 18.057a.082.082 0 0 0 .031.057 19.9 19.9 0 0 0 5.993 3.03.078.078 0 0 0 .084-.028 14.09 14.09 0 0 0 1.226-1.994.076.076 0 0 0-.041-.106 13.107 13.107 0 0 1-1.872-.892.077.077 0 0 1-.008-.128 10.2 10.2 0 0 0 .372-.292.074.074 0 0 1 .077-.01c3.928 1.793 8.18 1.793 12.062 0a.074.074 0 0 1 .078.01c.12.098.246.198.373.292a.077.077 0 0 1-.006.127 12.299 12.299 0 0 1-1.873.892.076.076 0 0 0-.041.105c.36.698.772 1.362 1.225 1.993a.076.076 0 0 0 .084.028 19.839 19.839 0 0 0 6.002-3.03.077.077 0 0 0 .032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 0 0-.031-.03zM8.02 15.33c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.956-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.956 2.418-2.157 2.418zm7.975 0c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.955-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.946 2.418-2.157 2.418z" />
    </svg>
  );
}

export function Hero() {
  return (
    <section className="relative overflow-hidden bg-background">
      <div className="absolute inset-0 bg-[linear-gradient(rgba(255,255,255,0.03)_1px,transparent_1px),linear-gradient(90deg,rgba(255,255,255,0.03)_1px,transparent_1px)] bg-[size:60px_60px]" />
      <div className="container mx-auto px-4 py-24 md:py-32 relative">
        <div className="grid grid-cols-1 lg:grid-cols-[60%_minmax(0,1fr)] min-[112.5rem]:grid-cols-[56%_minmax(0,1fr)] gap-12 items-center">
          {/* On wide screens the text is sized to stand 80% as tall as the animation. */}
          <div className="text-center lg:text-left">
            <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full border border-border bg-brand/10 backdrop-blur-sm mb-6 min-[112.5rem]:mb-10">
              <span className="relative flex h-2 w-2">
                <span className="animate-ring-pulse absolute inline-flex h-full w-full rounded-full bg-primary" />
                <span className="relative inline-flex rounded-full h-2 w-2 bg-primary" />
              </span>
              <span className="font-mono text-xs min-[112.5rem]:text-base font-medium tracking-[1px] text-brand-light">AI-First Open Source PBX Platform</span>
            </div>

            <h1 className="text-4xl sm:text-5xl xl:text-[3.5rem] min-[112.5rem]:text-[4.75rem] font-extrabold mb-6 min-[112.5rem]:mb-10 text-foreground leading-[1.1] min-[112.5rem]:leading-[1.2]">
              A Phone System Built
              <br />
              <span className="text-brand">For AI and Humans</span>
            </h1>
            <p className="text-lg min-[112.5rem]:text-[2.125rem] text-muted-foreground mb-10 min-[112.5rem]:mb-16 max-w-3xl min-[112.5rem]:max-w-none mx-auto lg:mx-0 leading-relaxed">
              Use Claude, Codex, or any other AI to build, deploy and manage your business phone system
              and call center. Built on Cloudonix.
            </p>
            <div className="flex flex-col sm:flex-row flex-wrap gap-4 justify-center lg:justify-start items-center min-[112.5rem]:[&>a]:h-16 min-[112.5rem]:[&>a]:text-lg">
              <Button size="lg" asChild className="h-12 px-6 text-[0.9375rem] font-semibold">
                <Link to="/ui/register">
                  Try For Free
                  <ArrowRight className="ml-2 h-5 w-5" />
                </Link>
              </Button>
              <Button size="lg" variant="outline" asChild className="h-12 px-6 text-[0.9375rem] font-semibold border-border hover:bg-card">
                <a
                  href="https://github.com/greenfieldtech-nirs/OPBX"
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  <GithubIcon className="mr-2 h-5 w-5" />
                  View on GitHub
                </a>
              </Button>
              <Button size="lg" variant="outline" asChild className="h-12 px-6 text-[0.9375rem] font-semibold border-border hover:bg-card">
                <a
                  href="https://discord.gg/etCGgNh9VV"
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  <DiscordIcon className="mr-2 h-5 w-5" />
                  Join Discord
                </a>
              </Button>
            </div>
          </div>

          <div className="w-full max-w-[640px] mx-auto">
            <CallFlowAnimation />
          </div>
        </div>
      </div>
    </section>
  );
}
