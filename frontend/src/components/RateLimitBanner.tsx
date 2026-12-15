import { en, formatMessage } from '@/i18n/en';
import { Alert } from './Alert';

export interface RateLimitBannerProps {
  secondsRemaining: number;
  className?: string;
}

export function RateLimitBanner({
  secondsRemaining,
  className,
}: RateLimitBannerProps) {
  if (secondsRemaining <= 0) {
    return null;
  }

  return (
    <Alert variant="warning" className={className}>
      {formatMessage(en.errors.too_many_requests_countdown, {
        seconds: secondsRemaining,
      })}
    </Alert>
  );
}
