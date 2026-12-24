import { useEffect } from 'react';
import { Navigate, useLocation } from 'react-router-dom';
import { useConfig } from '@/context/ConfigContext';
import { usePageTitle } from '@/hooks/usePageTitle';
import { HOME_PAGE } from '@/publicPages';
import { HomeHeader } from './Home/HomeHeader';
import { AnnouncementBanner } from './Home/AnnouncementBanner';
import { Hero } from './Home/Hero';
import { WhatIsOPBX } from './Home/WhatIsOPBX';
import { BuiltDifferent } from './Home/BuiltDifferent';
import { HowItWorks } from './Home/HowItWorks';
import { AutoDialer } from './Home/AutoDialer';
import { FeatureGallery } from './Home/FeatureGallery';
// import { ProjectStats } from './Home/ProjectStats'; // uncomment when real stats are ready
import { TechnologySection } from './Home/TechnologySection';
import { Pricing } from './Home/Pricing';
import { FAQSection } from './Home/FAQSection';
import { FinalCTA } from './Home/FinalCTA';
import { Footer } from './Home/Footer';

export default function Home() {
  const { hash } = useLocation();
  const { config, isLoading } = useConfig();
  usePageTitle(HOME_PAGE.title);

  // Arriving from another page (e.g. /status -> /#pricing) the browser looks for the anchor before
  // the sections render, so scroll once they exist and again once web fonts settle the layout.
  useEffect(() => {
    if (!hash) return;
    const scroll = () => document.getElementById(decodeURIComponent(hash.slice(1)))?.scrollIntoView();
    const frame = requestAnimationFrame(scroll);
    document.fonts?.ready.then(scroll);
    return () => cancelAnimationFrame(frame);
  }, [hash]);

  // OPBX_FRONT_PAGE=login: /ui sends visitors to sign in, or to the dashboard when signed in.
  if (isLoading) return null;
  if (config?.front_page === 'login') return <Navigate to="/ui" replace />;

  return (
    <div className="min-h-screen bg-background text-foreground home-dark">
      <AnnouncementBanner />
      <HomeHeader />
      <main>
        <Hero />
        <WhatIsOPBX />
        <BuiltDifferent />
        <FeatureGallery />
        {/* <ProjectStats /> — hidden until real statistics content is provided */}
        <HowItWorks />
        <AutoDialer />
        <TechnologySection />
        <Pricing />
        <FAQSection />
        <FinalCTA />
      </main>
      <Footer />
    </div>
  );
}
