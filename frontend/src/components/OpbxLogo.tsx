import { cn } from '@/lib/utils';

/** The 16 voice-level bars of the brand book. They are uneven on purpose. */
const VOICE_RING =
  'M60 36V26M69.2 37.8L76.8 19.3M77 43L86.9 33.1M82.2 50.8L108 40.1M84 60H96M82.2 69.2L102.5 77.6M77 77L99.6 99.6M69.2 82.2L75.3 97M60 84V94M50.8 82.2L41.6 104.3M43 77L30.3 89.7M37.8 69.2L10.1 80.7M36 60H24M37.8 50.8L19.3 43.2M43 43L24.6 24.6M50.8 37.8L45.5 24.9';

/** The ring on its own, `size` pixels tall. The favicon has a simpler ring for small sizes. */
export function OpbxMark({ size = 34, className }: { size?: number; className?: string }) {
  return (
    <svg
      // Cropped to the bars, so the ring fills its height.
      viewBox="6 15 106 93"
      height={size}
      width={(size * 106) / 93}
      fill="none"
      stroke="currentColor"
      strokeWidth={size < 50 ? 8 : size < 68 ? 7 : 6}
      strokeLinecap="round"
      aria-hidden="true"
      className={cn('shrink-0 text-brand', className)}
    >
      <path d={VOICE_RING} />
    </svg>
  );
}

/** Ring and wordmark, both `size` pixels tall. The wordmark takes the text color around it. */
export function OpbxLogo({ size = 34, className, markClassName }: { size?: number; className?: string; markClassName?: string }) {
  return (
    <span
      role="img"
      aria-label="OPBX"
      className={cn('inline-flex items-center font-display font-extrabold leading-none tracking-[-0.02em]', className)}
      // Sora's O is 0.772em tall and sits 0.026em above the middle of its line.
      style={{ fontSize: size / 0.772, gap: size * 0.22 }}
    >
      <OpbxMark size={size} className={markClassName} />
      <span className="relative top-[0.026em]">OPBX</span>
    </span>
  );
}
