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
import { getCurrentDictionary, useI18n } from '@/i18n/I18nContext';
import { env } from '@/lib/env';
import {
  doctorIdSchema,
  emailSchema,
  fullNameSchema,
  optionalPhoneSchema,
  passwordSchema,
} from '@/lib/validation';
import { useAuth } from './AuthContext';
import { AuthLayout } from './AuthLayout';
import {
  GoogleDoctorIdForm,
  type GoogleDoctorIdStepData,
} from './GoogleDoctorIdForm';
import { GoogleSignInButton } from './GoogleSignInButton';

const registerSchema = z
  .object({
    doctor_id: doctorIdSchema,
    full_name: fullNameSchema,
    email: emailSchema,
    phone_number: optionalPhoneSchema,
    password: passwordSchema,
    password_confirmation: z
      .string()
      .min(1, { error: () => getCurrentDictionary().validation.required }),
  })
  .refine((data) => data.password === data.password_confirmation, {
    error: () => getCurrentDictionary().validation.passwordConfirmMismatch,
    path: ['password_confirmation'],
  });

type RegisterFormValues = z.infer<typeof registerSchema>;

export function RegisterPage() {
  const { establishSession } = useAuth();
  const { t } = useI18n();
  const navigate = useNavigate();

  const [formError, setFormError] = useState<string | null>(null);
  const [isGoogleSubmitting, setIsGoogleSubmitting] = useState(false);
  const [pendingGoogle, setPendingGoogle] = useState<GoogleDoctorIdStepData | null>(
    null,
  );
  const cooldown = useRateLimitCooldown();

  const {
    register,
    handleSubmit,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<RegisterFormValues>({
    resolver: zodResolver(registerSchema),
    defaultValues: {
      doctor_id: '',
      full_name: '',
      email: '',
      phone_number: '',
      password: '',
      password_confirmation: '',
    },
  });

  const onSubmit = async (values: RegisterFormValues) => {
    setFormError(null);

    try {
      const response = await authApi.register({
        doctor_id: values.doctor_id.trim(),
        full_name: values.full_name.trim(),
        email: values.email.trim().toLowerCase(),
        phone_number: values.phone_number?.trim() || null,
        password: values.password,
        password_confirmation: values.password_confirmation,
        device_name: t.auth.deviceName,
      });

      navigate('/pending-approval', {
        replace: true,
        state: {
          email: response.data.doctor?.email ?? values.email.trim().toLowerCase(),
          message: response.message,
        },
      });
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }

        if (error.status === 422 && error.code === 'validation_failed') {
          const mapped = applyServerValidationErrors(error, setError, [
            'doctor_id',
            'full_name',
            'email',
            'phone_number',
            'password',
            'password_confirmation',
          ]);
          if (mapped) return;
        }
      }

      setFormError(getErrorMessage(error));
    }
  };

  const handleGoogleCredential = async (idToken: string) => {
    setFormError(null);
    setIsGoogleSubmitting(true);

    try {
      const response = await authApi.googleAuth({
        id_token: idToken,
        device_name: t.auth.deviceName,
      });

      if (response.status === 202 || !authApi.isLoginResponseData(response.data)) {
        navigate('/pending-approval', {
          replace: true,
          state: {
            email: response.data.doctor?.email,
            message: response.message,
          },
        });
        return;
      }

      establishSession(response.data.token, response.data.doctor);
      navigate('/activity', { replace: true });
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 403 && error.code === 'account_pending_approval') {
          navigate('/pending-approval', {
            replace: true,
            state: { message: error.message },
          });
          return;
        }

        if (error.status === 422 && error.code === 'doctor_id_required') {
          setPendingGoogle({
            idToken,
            email: typeof error.meta?.email === 'string' ? error.meta.email : '',
            name: typeof error.meta?.name === 'string' ? error.meta.name : '',
          });
          return;
        }

        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }
      }

      setFormError(getErrorMessage(error));
    } finally {
      setIsGoogleSubmitting(false);
    }
  };

  if (pendingGoogle) {
    return (
      <AuthLayout
        title={t.auth.google.doctorIdStepTitle}
        subtitle={t.auth.google.doctorIdStepSubtitle}
      >
        <GoogleDoctorIdForm
          pendingGoogle={pendingGoogle}
          onSuccessPending={(email, message) => {
            navigate('/pending-approval', {
              replace: true,
              state: { email, message },
            });
          }}
          onCancel={() => {
            setPendingGoogle(null);
            setFormError(null);
          }}
        />
      </AuthLayout>
    );
  }

  return (
    <AuthLayout
      title={t.auth.register.title}
      subtitle={t.auth.register.subtitle}
      footer={
        <p>
          {t.auth.register.alreadyHaveAccountPrompt}{' '}
          <Link
            to="/login"
            className="font-semibold text-clinical-700 hover:text-clinical-800 hover:underline dark:text-clinical-400 dark:hover:text-clinical-300"
          >
            {t.auth.register.loginLink}
          </Link>
        </p>
      }
    >
      <div className="space-y-4">
        <Alert variant="info">{t.auth.register.approvalNotice}</Alert>

        <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />
        {formError && <Alert variant="error">{formError}</Alert>}

        <form onSubmit={handleSubmit(onSubmit)} className="space-y-4" noValidate>
          <FormField
            label={t.auth.register.doctorIdLabel}
            dir="ltr"
            placeholder={t.auth.register.doctorIdPlaceholder}
            hint={t.auth.register.doctorIdHint}
            autoComplete="off"
            required
            error={errors.doctor_id?.message}
            {...register('doctor_id')}
          />

          <FormField
            label={t.auth.register.fullNameLabel}
            placeholder={t.auth.register.fullNamePlaceholder}
            autoComplete="name"
            required
            error={errors.full_name?.message}
            {...register('full_name')}
          />

          <FormField
            label={t.auth.register.emailLabel}
            type="email"
            dir="ltr"
            placeholder={t.auth.register.emailPlaceholder}
            autoComplete="email"
            required
            error={errors.email?.message}
            {...register('email')}
          />

          <FormField
            label={t.auth.register.phoneLabel}
            type="tel"
            dir="ltr"
            placeholder={t.auth.register.phonePlaceholder}
            autoComplete="tel"
            error={errors.phone_number?.message}
            {...register('phone_number')}
          />

          <FormField
            label={t.auth.register.passwordLabel}
            type="password"
            hint={t.auth.register.passwordHint}
            autoComplete="new-password"
            allowPasswordToggle
            required
            error={errors.password?.message}
            {...register('password')}
          />

          <FormField
            label={t.auth.register.passwordConfirmLabel}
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
            loadingText={t.auth.register.submitting}
            disabled={cooldown.isLocked || isGoogleSubmitting}
          >
            {t.auth.register.submit}
          </Button>
        </form>

        {env.isGoogleAuthEnabled && (
          <>
            <div className="relative py-1">
              <div className="absolute inset-0 flex items-center" aria-hidden="true">
                <div className="w-full border-t border-slate-200 dark:border-slate-700" />
              </div>
              <div className="relative flex justify-center text-xs uppercase">
                <span className="bg-white px-3 text-slate-500 dark:bg-slate-900 dark:text-slate-400">
                  {t.auth.login.orDivider}
                </span>
              </div>
            </div>

            <GoogleSignInButton
              mode="signup"
              disabled={isSubmitting || isGoogleSubmitting || cooldown.isLocked}
              onCredential={(token) => void handleGoogleCredential(token)}
            />
          </>
        )}
      </div>
    </AuthLayout>
  );
}
