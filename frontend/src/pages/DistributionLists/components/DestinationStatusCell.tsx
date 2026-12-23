import { Badge } from '@/components/ui/badge';
import type { ListDestination } from '@/types';

const REFUSAL_TEXT: Record<string, string> = {
  not_whitelisted: 'No whitelist rule for this number',
};

interface DestinationStatusCellProps {
  destination: Pick<ListDestination, 'status' | 'status_label' | 'last_error'>;
  className?: string;
}

/** Status badge; an Invalid destination also shows why it was refused. */
export function DestinationStatusCell({ destination, className }: DestinationStatusCellProps) {
  const reason =
    destination.status === 'invalid' && destination.last_error
      ? (REFUSAL_TEXT[destination.last_error] ?? destination.last_error)
      : null;

  return (
    <div>
      <Badge className={className}>{destination.status_label}</Badge>
      {reason && <p className="mt-1 text-xs text-muted-foreground">{reason}</p>}
    </div>
  );
}
