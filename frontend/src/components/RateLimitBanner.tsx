import { useI18n } from '@/i18n/I18nContext';
import { Alert } from './Alert';

export interface RateLimitBannerProps {
  secondsRemaining: number;
  className?: string;
}

export function RateLimitBanner({
  secondsRemaining,
  className,
}: RateLimitBannerProps) {
  const { t, formatMessage } = useI18n();

  if (secondsRemaining <= 0) {
    return null;
  }

  return (
    <Alert variant="warning" className={className}>
      {formatMessage(t.errors.too_many_requests_countdown, {
        seconds: secondsRemaining,
      })}
    </Alert>
  );
}
