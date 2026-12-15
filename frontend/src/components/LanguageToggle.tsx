import { Languages } from 'lucide-react';
import { useI18n } from '@/i18n/I18nContext';

export function LanguageToggle() {
  const { locale, t, toggleLocale } = useI18n();
  const isArabic = locale === 'ar';

  return (
    <button
      type="button"
      onClick={toggleLocale}
      aria-label={
        isArabic
          ? t.app.language.ariaSwitchToEnglish
          : t.app.language.ariaSwitchToArabic
      }
      className="inline-flex h-10 min-w-[44px] items-center justify-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 text-xs font-semibold text-slate-700 transition-colors hover:bg-slate-100 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800"
    >
      <Languages className="h-4 w-4 shrink-0" aria-hidden="true" />
      <span>{isArabic ? t.app.language.switchToEnglish : t.app.language.switchToArabic}</span>
    </button>
  );
}
