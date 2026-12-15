import type { ReactNode } from 'react';
import { AlertCircle, CheckCircle2, Info, AlertTriangle } from 'lucide-react';

export type AlertVariant = 'info' | 'success' | 'warning' | 'error';

export interface AlertProps {
  variant?: AlertVariant;
  title?: string;
  children: ReactNode;
  className?: string;
}

const VARIANT_STYLES: Record<
  AlertVariant,
  { container: string; icon: typeof Info; role: 'alert' | 'status' }
> = {
  info: {
    container:
      'border-clinical-200 bg-clinical-50 text-clinical-950 dark:border-clinical-800 dark:bg-clinical-950/60 dark:text-clinical-100',
    icon: Info,
    role: 'status',
  },
  success: {
    container:
      'border-emerald-200 bg-emerald-50 text-emerald-950 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-100',
    icon: CheckCircle2,
    role: 'status',
  },
  warning: {
    container:
      'border-amber-200 bg-amber-50 text-amber-950 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-100',
    icon: AlertTriangle,
    role: 'status',
  },
  error: {
    container:
      'border-red-200 bg-red-50 text-red-950 dark:border-red-800 dark:bg-red-950/60 dark:text-red-100',
    icon: AlertCircle,
    role: 'alert',
  },
};

export function Alert({
  variant = 'info',
  title,
  children,
  className = '',
}: AlertProps) {
  const { container, icon: Icon, role } = VARIANT_STYLES[variant];

  return (
    <div
      role={role}
      aria-live={role === 'alert' ? 'assertive' : 'polite'}
      className={[
        'flex items-start gap-3 rounded-lg border px-4 py-3 text-sm',
        container,
        className,
      ]
        .filter(Boolean)
        .join(' ')}
    >
      <Icon className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
      <div className="min-w-0 flex-1 space-y-1">
        {title && <p className="font-semibold">{title}</p>}
        <div className="leading-relaxed">{children}</div>
      </div>
    </div>
  );
}
