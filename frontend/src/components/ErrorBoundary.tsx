import { Component, type ErrorInfo, type ReactNode } from 'react';
import { AlertTriangle, RefreshCw } from 'lucide-react';
import { getCurrentDictionary } from '@/i18n/I18nContext';

interface ErrorBoundaryProps {
  children: ReactNode;
}

interface ErrorBoundaryState {
  hasError: boolean;
}

/**
 * Top-level error boundary that never exposes raw error messages,
 * stack traces, or clinical data to the screen or console.
 */
export class ErrorBoundary extends Component<
  ErrorBoundaryProps,
  ErrorBoundaryState
> {
  state: ErrorBoundaryState = { hasError: false };

  static getDerivedStateFromError(): ErrorBoundaryState {
    return { hasError: true };
  }

  componentDidCatch(_error: Error, _info: ErrorInfo): void {
    // Intentionally do not log error details that could contain patient or session data.
  }

  handleReload = () => {
    window.location.reload();
  };

  render(): ReactNode {
    if (this.state.hasError) {
      const dict = getCurrentDictionary();
      return (
        <div className="flex min-h-screen flex-col items-center justify-center bg-slate-50 px-4 text-center dark:bg-slate-950">
          <div
            role="alert"
            className="max-w-md space-y-4 rounded-2xl border border-slate-200 bg-white p-8 shadow-sm dark:border-slate-800 dark:bg-slate-900"
          >
            <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-amber-100 text-amber-800 dark:bg-amber-950/70 dark:text-amber-300">
              <AlertTriangle className="h-6 w-6" aria-hidden="true" />
            </div>
            <h1 className="text-xl font-semibold text-slate-900 dark:text-slate-100">
              {dict.errorBoundary.title}
            </h1>
            <p className="text-sm leading-relaxed text-slate-600 dark:text-slate-400">
              {dict.errorBoundary.description}
            </p>
            <button
              type="button"
              onClick={this.handleReload}
              className="inline-flex min-h-[44px] items-center justify-center gap-2 rounded-lg bg-clinical-600 px-5 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-clinical-700 dark:bg-clinical-500 dark:text-slate-950 dark:hover:bg-clinical-400"
            >
              <RefreshCw className="h-4 w-4" aria-hidden="true" />
              <span>{dict.errorBoundary.reloadAction}</span>
            </button>
          </div>
        </div>
      );
    }

    return this.props.children;
  }
}
