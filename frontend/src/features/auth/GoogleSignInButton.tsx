import { useEffect, useRef, useState } from 'react';
import { Alert } from '@/components/Alert';
import { useI18n } from '@/i18n/I18nContext';
import { env } from '@/lib/env';
import { loadGoogleIdentityServices } from '@/lib/googleIdentity';

export interface GoogleSignInButtonProps {
  mode: 'signin' | 'signup';
  disabled?: boolean;
  onCredential: (idToken: string) => void;
}

export function GoogleSignInButton({
  mode,
  disabled = false,
  onCredential,
}: GoogleSignInButtonProps) {
  const containerRef = useRef<HTMLDivElement | null>(null);
  const callbackRef = useRef(onCredential);
  callbackRef.current = onCredential;

  const [loadError, setLoadError] = useState(false);
  const { t } = useI18n();

  useEffect(() => {
    if (!env.isGoogleAuthEnabled) {
      return;
    }

    let cancelled = false;

    loadGoogleIdentityServices()
      .then((api) => {
        if (cancelled || !containerRef.current) return;

        api.initialize({
          client_id: env.googleClientId,
          callback: (response) => {
            if (response.credential) {
              callbackRef.current(response.credential);
            }
          },
          auto_select: false,
        });

        containerRef.current.replaceChildren();
        api.renderButton(containerRef.current, {
          theme: 'outline',
          size: 'large',
          text: mode === 'signup' ? 'signup_with' : 'continue_with',
          shape: 'rectangular',
          width: containerRef.current.offsetWidth || 320,
        });
      })
      .catch(() => {
        if (!cancelled) {
          setLoadError(true);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [mode]);

  if (!env.isGoogleAuthEnabled) {
    return null;
  }

  return (
    <div className="space-y-2">
      {loadError ? (
        <Alert variant="warning">{t.auth.google.sdkError}</Alert>
      ) : (
        <div
          className={disabled ? 'pointer-events-none opacity-60' : undefined}
          aria-disabled={disabled || undefined}
        >
          <div ref={containerRef} className="flex min-h-[44px] w-full justify-center" />
        </div>
      )}
    </div>
  );
}
