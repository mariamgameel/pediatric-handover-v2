import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from 'react';
import { ar } from './ar';
import { en, formatMessage, type TranslationDictionary } from './en';

export type Locale = 'en' | 'ar';

const LOCALE_STORAGE_KEY = 'pedi_handover_locale';

const DICTIONARIES: Record<Locale, TranslationDictionary> = {
  en,
  ar,
};

let currentLocaleState: Locale = 'en';

function readStoredLocale(): Locale {
  try {
    const stored = window.localStorage.getItem(LOCALE_STORAGE_KEY);
    if (stored === 'ar' || stored === 'en') {
      return stored;
    }
  } catch {
    // Ignore storage access errors
  }
  return 'en';
}

function applyLocaleToDocument(locale: Locale): void {
  if (typeof document === 'undefined') {
    return;
  }
  const root = document.documentElement;
  root.lang = locale;
  root.dir = locale === 'ar' ? 'rtl' : 'ltr';
  document.title = DICTIONARIES[locale].app.name;
}

export function getCurrentLocale(): Locale {
  return currentLocaleState;
}

export function getCurrentDictionary(): TranslationDictionary {
  return DICTIONARIES[currentLocaleState];
}

export interface I18nContextValue {
  locale: Locale;
  dir: 'ltr' | 'rtl';
  isRtl: boolean;
  t: TranslationDictionary;
  setLocale: (next: Locale) => void;
  toggleLocale: () => void;
  formatMessage: typeof formatMessage;
}

const I18nContext = createContext<I18nContextValue>({
  locale: 'en',
  dir: 'ltr',
  isRtl: false,
  t: en,
  setLocale: () => {},
  toggleLocale: () => {},
  formatMessage,
});

export function I18nProvider({ children }: { children: ReactNode }) {
  const [locale, setLocaleState] = useState<Locale>(() => {
    const initial = readStoredLocale();
    currentLocaleState = initial;
    return initial;
  });

  useEffect(() => {
    currentLocaleState = locale;
    applyLocaleToDocument(locale);
    try {
      window.localStorage.setItem(LOCALE_STORAGE_KEY, locale);
    } catch {
      // Ignore storage access errors
    }
  }, [locale]);

  const setLocale = useCallback((next: Locale) => {
    currentLocaleState = next;
    applyLocaleToDocument(next);
    setLocaleState(next);
  }, []);

  const toggleLocale = useCallback(() => {
    setLocaleState((prev) => {
      const next: Locale = prev === 'en' ? 'ar' : 'en';
      currentLocaleState = next;
      applyLocaleToDocument(next);
      return next;
    });
  }, []);

  const value = useMemo<I18nContextValue>(
    () => ({
      locale,
      dir: locale === 'ar' ? 'rtl' : 'ltr',
      isRtl: locale === 'ar',
      t: DICTIONARIES[locale],
      setLocale,
      toggleLocale,
      formatMessage,
    }),
    [locale, setLocale, toggleLocale],
  );

  return <I18nContext.Provider value={value}>{children}</I18nContext.Provider>;
}

export function useI18n(): I18nContextValue {
  return useContext(I18nContext);
}
