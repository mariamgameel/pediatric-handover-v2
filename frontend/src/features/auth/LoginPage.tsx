import { useEffect, useState } from 'react';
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
import { Alert, type AlertVariant } from '@/components/Alert';
import { Button } from '@/components/Button';
import { FormField } from '@/components/FormField';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { getCurrentDictionary, useI18n } from '@/i18n/I18nContext';
import { env } from '@/lib/env';
import { consumeSessionNotice, type SessionNoticeType } from '@/lib/session';
import { emailSchema } from '@/lib/validation';
import { useAuth } from './AuthContext';
import { AuthLayout } from './AuthLayout';
import {
  GoogleDoctorIdForm,
  type GoogleDoctorIdStepData,
} from './GoogleDoctorIdForm';
import { GoogleSignInButton } from './GoogleSignInButton';

const loginSchema = z.object({
  email: emailSchema,
  password: z.string().min(1, { error: () => getCurrentDictionary().validation.required }),
});

type LoginFormValues = z.infer<typeof loginSchema>;

interface LoginLocationState {
  from?: string;
}

export function LoginPage() {
  const { establishSession } = useAuth();
  const { t } = useI18n();
  const navigate = useNavigate();

  const sessionNoticeConfig: Record<
    SessionNoticeType,
    { variant: AlertVariant; text: string }
  > = {
    session_expired: { variant: 'warning', text: t.session.expired },
    idle_locked: { variant: 'warning', text: t.session.idleLocked },
    signed_out: { variant: 'info', text: t.session.signedOut },
    signed_out_all: { variant: 'info', text: t.session.signedOutAll },
    signed_out_all_local_only: {
      variant: 'warning',
      text: t.session.signedOutAllLocalOnly,
    },
    password_reset_success: {
      variant: 'success',
      text: t.session.passwordResetSuccess,
    },
  };
  const location = useLocation();
  const state = location.state as LoginLocationState | null;
  const redirectTarget =
    state?.from &&
    /^\/(?!\/)[^\s\\]*$/.test(state.from) &&
    !state.from.startsWith('/login')
      ? state.from
      : '/activity';

  const [sessionNotice, setSessionNotice] = useState<SessionNoticeType | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const [isGoogleSubmitting, setIsGoogleSubmitting] = useState(false);
  const [pendingGoogle, setPendingGoogle] = useState<GoogleDoctorIdStepData | null>(
    null,
  );
  const cooldown = useRateLimitCooldown();

  useEffect(() => {
    const notice = consumeSessionNotice();
    if (notice) {
      setSessionNotice(notice);
    }
  }, []);

  const {
    register,
    handleSubmit,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<LoginFormValues>({
    resolver: zodResolver(loginSchema),
    defaultValues: { email: '', password: '' },
  });

  const onSubmit = async (values: LoginFormValues) => {
    setFormError(null);
    setSessionNotice(null);

    try {
      const response = await authApi.login({
        email: values.email.trim().toLowerCase(),
        password: values.password,
        device_name: t.auth.deviceName,
      });

      establishSession(response.data.token, response.data.doctor);
      navigate(redirectTarget, { replace: true });
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 403 && error.code === 'account_pending_approval') {
          navigate('/pending-approval', {
            replace: true,
            state: {
              email: values.email.trim().toLowerCase(),
              message: error.message,
            },
          });
          return;
        }

        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }

        if (error.status === 422 && error.code === 'validation_failed') {
          const mapped = applyServerValidationErrors(error, setError, [
            'email',
            'password',
          ]);
          if (mapped) return;
        }
      }

      setFormError(getErrorMessage(error));
    }
  };

  const handleGoogleCredential = async (idToken: string) => {
    setFormError(null);
    setSessionNotice(null);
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
      navigate(redirectTarget, { replace: true });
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
          const metaEmail =
            typeof error.meta?.email === 'string' ? error.meta.email : '';
          const metaName =
            typeof error.meta?.name === 'string' ? error.meta.name : '';
          setPendingGoogle({
            idToken,
            email: metaEmail,
            name: metaName,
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

  const noticeConfig = sessionNotice ? sessionNoticeConfig[sessionNotice] : null;

  return (
    <AuthLayout
      title={t.auth.login.title}
      subtitle={t.auth.login.subtitle}
      footer={
        <p>
          {t.auth.login.noAccountPrompt}{' '}
          <Link
            to="/register"
            className="font-semibold text-clinical-700 hover:text-clinical-800 hover:underline dark:text-clinical-400 dark:hover:text-clinical-300"
          >
            {t.auth.login.registerLink}
          </Link>
        </p>
      }
    >
      <div className="space-y-4">
        {noticeConfig && (
          <Alert variant={noticeConfig.variant}>{noticeConfig.text}</Alert>
        )}

        <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />

        {formError && <Alert variant="error">{formError}</Alert>}

        <form onSubmit={handleSubmit(onSubmit)} className="space-y-4" noValidate>
          <FormField
            label={t.auth.login.emailLabel}
            type="email"
            dir="ltr"
            placeholder={t.auth.login.emailPlaceholder}
            autoComplete="email"
            required
            error={errors.email?.message}
            {...register('email')}
          />

          <div className="space-y-1.5">
            <FormField
              label={t.auth.login.passwordLabel}
              type="password"
              placeholder={t.auth.login.passwordPlaceholder}
              autoComplete="current-password"
              allowPasswordToggle
              required
              error={errors.password?.message}
              {...register('password')}
            />
            <div className="flex justify-end">
              <Link
                to="/forgot-password"
                className="text-xs font-medium text-clinical-700 hover:text-clinical-800 hover:underline dark:text-clinical-400 dark:hover:text-clinical-300"
              >
                {t.auth.login.forgotPasswordLink}
              </Link>
            </div>
          </div>

          <Button
            type="submit"
            fullWidth
            isLoading={isSubmitting}
            loadingText={t.auth.login.submitting}
            disabled={cooldown.isLocked || isGoogleSubmitting}
          >
            {t.auth.login.submit}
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
              mode="signin"
              disabled={isSubmitting || isGoogleSubmitting || cooldown.isLocked}
              onCredential={(token) => void handleGoogleCredential(token)}
            />
          </>
        )}
      </div>
    </AuthLayout>
  );
}
