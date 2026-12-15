import {
  forwardRef,
  useId,
  useState,
  type InputHTMLAttributes,
} from 'react';
import { Eye, EyeOff } from 'lucide-react';
import { useI18n } from '@/i18n/I18nContext';

export interface FormFieldProps extends InputHTMLAttributes<HTMLInputElement> {
  label: string;
  error?: string;
  hint?: string;
  allowPasswordToggle?: boolean;
}

export const FormField = forwardRef<HTMLInputElement, FormFieldProps>(
  (
    {
      id,
      label,
      error,
      hint,
      type = 'text',
      allowPasswordToggle = false,
      className = '',
      required,
      ...props
    },
    ref,
  ) => {
    const generatedId = useId();
    const { t } = useI18n();
    const inputId = id ?? generatedId;
    const errorId = `${inputId}-error`;
    const hintId = `${inputId}-hint`;
    const [showPassword, setShowPassword] = useState(false);

    const isPasswordToggleable = allowPasswordToggle && type === 'password';
    const effectiveType = isPasswordToggleable && showPassword ? 'text' : type;

    const describedBy = [
      hint ? hintId : null,
      error ? errorId : null,
    ]
      .filter(Boolean)
      .join(' ');

    return (
      <div className="space-y-1.5">
        <label
          htmlFor={inputId}
          className="block text-sm font-medium text-slate-800 dark:text-slate-200"
        >
          {label}
          {required && (
            <span className="ms-1 text-red-600 dark:text-red-400" aria-hidden="true">
              *
            </span>
          )}
        </label>

        <div className="relative">
          <input
            ref={ref}
            id={inputId}
            type={effectiveType}
            required={required}
            aria-invalid={error ? 'true' : 'false'}
            aria-describedby={describedBy || undefined}
            className={[
              'block w-full min-h-[44px] rounded-lg border bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400',
              'transition-colors focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none',
              'disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-500',
              'dark:bg-slate-900 dark:text-slate-100 dark:placeholder:text-slate-500 dark:focus:border-clinical-400 dark:focus:ring-clinical-400/20 dark:disabled:bg-slate-800',
              error
                ? 'border-red-500 dark:border-red-400'
                : 'border-slate-300 dark:border-slate-700',
              isPasswordToggleable ? 'pe-11' : '',
              className,
            ]
              .filter(Boolean)
              .join(' ')}
            {...props}
          />

          {isPasswordToggleable && (
            <button
              type="button"
              onClick={() => setShowPassword((prev) => !prev)}
              aria-label={
                showPassword
                  ? t.auth.login.hidePassword
                  : t.auth.login.showPassword
              }
              className="absolute inset-y-0 end-0 flex items-center pe-3 text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200"
            >
              {showPassword ? (
                <EyeOff className="h-4 w-4" aria-hidden="true" />
              ) : (
                <Eye className="h-4 w-4" aria-hidden="true" />
              )}
            </button>
          )}
        </div>

        {hint && !error && (
          <p id={hintId} className="text-xs text-slate-600 dark:text-slate-400">
            {hint}
          </p>
        )}

        {error && (
          <p
            id={errorId}
            role="alert"
            className="text-xs font-medium text-red-600 dark:text-red-400"
          >
            {error}
          </p>
        )}
      </div>
    );
  },
);

FormField.displayName = 'FormField';
