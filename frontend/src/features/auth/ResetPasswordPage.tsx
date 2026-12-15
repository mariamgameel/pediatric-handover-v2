import { useState } from 'react';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import * as authApi from '@/api/auth';
import {
  applyServerValidationErrors,
  getErrorMessage,
  isApiClientError,
} from '@/api/errors';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { FormField } from '@/components/FormField';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { en } from '@/i18n/en';
import { setSessionNotice } from '@/lib/session';
import { emailSchema, passwordSchema, resetCodeSchema } from '@/lib/validation';
import { AuthLayout } from './AuthLayout';

const resetPasswordSchema = z
  .object({
    email: emailSchema,
    code: resetCodeSchema,
    password: passwordSchema,
    password_confirmation: z.string().min(1, en.validation.required),
  })
  .refine((data) => data.password === data.password_confirmation, {
    message: en.validation.passwordConfirmMismatch,
    path: ['password_confirmation'],
  });

type ResetPasswordFormValues = z.infer<typeof resetPasswordSchema>;

interface ResetLocationState {
  email?: string;
}

export function ResetPasswordPage() {
  const navigate = useNavigate();
  const location = useLocation();
  const state = location.state as ResetLocationState | null;

  const [formError, setFormError] = useState<string | null>(null);
  const cooldown = useRateLimitCooldown();

  const {
    register,
    handleSubmit,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<ResetPasswordFormValues>({
    resolver: zodResolver(resetPasswordSchema),
    defaultValues: {
      email: state?.email ?? '',
      code: '',
      password: '',
      password_confirmation: '',
    },
  });

  const onSubmit = async (values: ResetPasswordFormValues) => {
    setFormError(null);

    try {
      await authApi.resetPassword({
        email: values.email.trim().toLowerCase(),
        code: values.code.trim(),
        password: values.password,
        password_confirmation: values.password_confirmation,
      });

      setSessionNotice('password_reset_success');
      navigate('/login', { replace: true });
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }
        if (error.status === 422 && error.code === 'validation_failed') {
          const mapped = applyServerValidationErrors(error, setError, [
            'email',
            'code',
            'password',
            'password_confirmation',
          ]);
          if (mapped) return;
        }
      }
      setFormError(getErrorMessage(error));
    }
  };

  return (
    <AuthLayout
      title={en.auth.resetPassword.title}
      subtitle={en.auth.resetPassword.subtitle}
      footer={
        <div className="flex flex-wrap items-center justify-center gap-x-4 gap-y-2">
          <Link
            to="/forgot-password"
            className="font-medium text-clinical-700 hover:underline dark:text-clinical-400"
          >
            {en.auth.resetPassword.requestNewCodeLink}
          </Link>
          <span aria-hidden="true" className="text-slate-300 dark:text-slate-700">
            ·
          </span>
          <Link
            to="/login"
            className="font-semibold text-clinical-700 hover:underline dark:text-clinical-400"
          >
            {en.auth.resetPassword.backToLogin}
          </Link>
        </div>
      }
    >
      <div className="space-y-4">
        <Alert variant="info">{en.auth.resetPassword.codeHintBanner}</Alert>

        <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />
        {formError && <Alert variant="error">{formError}</Alert>}

        <form onSubmit={handleSubmit(onSubmit)} className="space-y-4" noValidate>
          <FormField
            label={en.auth.resetPassword.emailLabel}
            type="email"
            placeholder={en.auth.resetPassword.emailPlaceholder}
            autoComplete="email"
            required
            error={errors.email?.message}
            {...register('email')}
          />

          <FormField
            label={en.auth.resetPassword.codeLabel}
            type="text"
            inputMode="numeric"
            maxLength={6}
            placeholder={en.auth.resetPassword.codePlaceholder}
            autoComplete="one-time-code"
            className="font-mono tracking-[0.25em]"
            required
            error={errors.code?.message}
            {...register('code')}
          />

          <FormField
            label={en.auth.resetPassword.passwordLabel}
            type="password"
            hint={en.auth.resetPassword.passwordHint}
            autoComplete="new-password"
            allowPasswordToggle
            required
            error={errors.password?.message}
            {...register('password')}
          />

          <FormField
            label={en.auth.resetPassword.passwordConfirmLabel}
            type="password"
            autoComplete="new-password"
            allowPasswordToggle
            required
            error={errors.password_confirmation?.message}
            {...register('password_confirmation')}
          />

          <Button
            type="submit"
            fullWidth
            isLoading={isSubmitting}
            loadingText={en.auth.resetPassword.submitting}
            disabled={cooldown.isLocked}
          >
            {en.auth.resetPassword.submit}
          </Button>
        </form>
      </div>
    </AuthLayout>
  );
}
