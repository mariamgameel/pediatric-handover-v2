import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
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
import { useI18n } from '@/i18n/I18nContext';
import { emailSchema } from '@/lib/validation';
import { AuthLayout } from './AuthLayout';

const forgotPasswordSchema = z.object({
  email: emailSchema,
});

type ForgotPasswordFormValues = z.infer<typeof forgotPasswordSchema>;

export function ForgotPasswordPage() {
  const navigate = useNavigate();
  const { t } = useI18n();
  const [formError, setFormError] = useState<string | null>(null);
  const [submittedEmail, setSubmittedEmail] = useState<string | null>(null);
  const [sentMessage, setSentMessage] = useState<string | null>(null);
  const cooldown = useRateLimitCooldown();

  const {
    register,
    handleSubmit,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<ForgotPasswordFormValues>({
    resolver: zodResolver(forgotPasswordSchema),
    defaultValues: { email: '' },
  });

  const onSubmit = async (values: ForgotPasswordFormValues) => {
    setFormError(null);
    const normalizedEmail = values.email.trim().toLowerCase();

    try {
      const response = await authApi.forgotPassword({ email: normalizedEmail });
      setSubmittedEmail(normalizedEmail);
      setSentMessage(response.message ?? t.auth.forgotPassword.sentDefaultMessage);
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }
        if (error.status === 422 && error.code === 'validation_failed') {
          const mapped = applyServerValidationErrors(error, setError, ['email']);
          if (mapped) return;
        }
      }
      setFormError(getErrorMessage(error));
    }
  };

  return (
    <AuthLayout
      title={t.auth.forgotPassword.title}
      subtitle={t.auth.forgotPassword.subtitle}
      footer={
        <Link
          to="/login"
          className="font-semibold text-clinical-700 hover:text-clinical-800 hover:underline dark:text-clinical-400 dark:hover:text-clinical-300"
        >
          {t.auth.forgotPassword.backToLogin}
        </Link>
      }
    >
      {submittedEmail ? (
        <div className="space-y-4">
          <Alert variant="success" title={t.auth.forgotPassword.sentTitle}>
            <p>{sentMessage}</p>
            <p className="mt-1 text-xs opacity-90">{t.auth.forgotPassword.sentHint}</p>
          </Alert>

          <Button
            fullWidth
            onClick={() => {
              navigate('/reset-password', {
                state: { email: submittedEmail },
              });
            }}
          >
            {t.auth.forgotPassword.proceedToReset}
          </Button>
        </div>
      ) : (
        <div className="space-y-4">
          <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />
          {formError && <Alert variant="error">{formError}</Alert>}

          <form onSubmit={handleSubmit(onSubmit)} className="space-y-4" noValidate>
            <FormField
              label={t.auth.forgotPassword.emailLabel}
              type="email"
              dir="ltr"
              placeholder={t.auth.forgotPassword.emailPlaceholder}
              autoComplete="email"
              required
              error={errors.email?.message}
              {...register('email')}
            />

            <Button
              type="submit"
              fullWidth
              isLoading={isSubmitting}
              loadingText={t.auth.forgotPassword.submitting}
              disabled={cooldown.isLocked}
            >
              {t.auth.forgotPassword.submit}
            </Button>
          </form>
        </div>
      )}
    </AuthLayout>
  );
}
