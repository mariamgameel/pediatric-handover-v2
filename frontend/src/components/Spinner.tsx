import { Loader2 } from 'lucide-react';
import { en } from '@/i18n/en';

export function PageSpinner({ label = en.app.loading }: { label?: string }) {
  return (
    <div
      role="status"
      aria-live="polite"
      className="flex min-h-[60vh] flex-col items-center justify-center gap-3 px-4 text-slate-600 dark:text-slate-300"
    >
      <Loader2 className="h-8 w-8 animate-spin text-clinical-600 dark:text-clinical-400" aria-hidden="true" />
      <p className="text-sm font-medium">{label}</p>
    </div>
  );
}
