import { env } from './env';

export interface GoogleCredentialResponse {
  credential?: string;
}

interface GoogleAccountsIdApi {
  initialize: (config: {
    client_id: string;
    callback: (response: GoogleCredentialResponse) => void;
    auto_select?: boolean;
    cancel_on_tap_outside?: boolean;
  }) => void;
  renderButton: (
    parent: HTMLElement,
    options: {
      theme?: 'outline' | 'filled_blue' | 'filled_black';
      size?: 'large' | 'medium' | 'small';
      text?: 'signin_with' | 'signup_with' | 'continue_with' | 'signin';
      width?: number | string;
      shape?: 'rectangular' | 'pill' | 'circle' | 'square';
    },
  ) => void;
}

declare global {
  interface Window {
    google?: {
      accounts?: {
        id?: GoogleAccountsIdApi;
      };
    };
  }
}

let scriptLoadPromise: Promise<GoogleAccountsIdApi> | null = null;

export function loadGoogleIdentityServices(): Promise<GoogleAccountsIdApi> {
  if (!env.isGoogleAuthEnabled) {
    return Promise.reject(new Error('Google authentication is disabled.'));
  }

  if (window.google?.accounts?.id) {
    return Promise.resolve(window.google.accounts.id);
  }

  if (scriptLoadPromise) {
    return scriptLoadPromise;
  }

  scriptLoadPromise = new Promise<GoogleAccountsIdApi>((resolve, reject) => {
    const existing = document.querySelector<HTMLScriptElement>(
      'script[data-google-gsi="true"]',
    );

    const handleReady = () => {
      const api = window.google?.accounts?.id;
      if (api) {
        resolve(api);
      } else {
        scriptLoadPromise = null;
        reject(new Error('Google Identity Services did not initialize.'));
      }
    };

    const handleError = () => {
      scriptLoadPromise = null;
      reject(new Error('Failed to load Google Identity Services script.'));
    };

    if (existing) {
      existing.addEventListener('load', handleReady, { once: true });
      existing.addEventListener('error', handleError, { once: true });
      return;
    }

    const script = document.createElement('script');
    script.src = 'https://accounts.google.com/gsi/client';
    script.async = true;
    script.defer = true;
    script.dataset.googleGsi = 'true';
    script.addEventListener('load', handleReady, { once: true });
    script.addEventListener('error', handleError, { once: true });
    document.head.appendChild(script);
  });

  return scriptLoadPromise;
}
