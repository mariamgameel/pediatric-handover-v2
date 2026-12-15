import { useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import {
  CheckCircle2,
  KeyRound,
  Link2,
  Lock,
  LogOut,
  Shield,
  Smartphone,
  UserCircle,
} from 'lucide-react';
import {
  applyServerValidationErrors,
  getErrorMessage,
  isApiClientError,
} from '@/api/errors';
import * as profileApi from '@/api/profile';
import type { Doctor } from '@/api/types';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { FormField } from '@/components/FormField';
import { Modal } from '@/components/Modal';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { Skeleton } from '@/components/StateViews';
import { useToast } from '@/components/ToastProvider';
import { useAuth } from '@/features/auth/AuthContext';
import { GoogleSignInButton } from '@/features/auth/GoogleSignInButton';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { getCurrentDictionary, useI18n } from '@/i18n/I18nContext';
import { formatHospitalDateTime } from '@/lib/datetime';
import { env } from '@/lib/env';
import {
  emailSchema,
  fullNameSchema,
  passwordSchema,
  profilePhoneSchema,
} from '@/lib/validation';

const accountInfoSchema = z.object({
  full_name: fullNameSchema,
  phone_number: profilePhoneSchema,
  email: emailSchema,
  current_password: z
    .string()
    .max(72, { error: () => getCurrentDictionary().validation.passwordMax })
    .optional(),
});

type AccountInfoFormValues = z.infer<typeof accountInfoSchema>;

const changePasswordSchema = z
  .object({
    current_password: z
      .string()
      .min(1, { error: () => getCurrentDictionary().validation.required })
      .max(72, { error: () => getCurrentDictionary().validation.passwordMax }),
    password: passwordSchema,
    password_confirmation: z
      .string()
      .min(1, { error: () => getCurrentDictionary().validation.required }),
  })
  .refine((data) => data.password === data.password_confirmation, {
    error: () => getCurrentDictionary().validation.passwordConfirmMismatch,
    path: ['password_confirmation'],
  })
  .refine((data) => data.password !== data.current_password, {
    error: () => getCurrentDictionary().validation.passwordMustDiffer,
    path: ['password'],
  });

type ChangePasswordFormValues = z.infer<typeof changePasswordSchema>;

function AccountInfoSection({
  doctor,
  onDoctorUpdated,
}: {
  doctor: Doctor;
  onDoctorUpdated: (next: Doctor) => void;
}) {
  const { t } = useI18n();
  const { showToast } = useToast();
  const [formError, setFormError] = useState<string | null>(null);
  const cooldown = useRateLimitCooldown();

  const {
    register,
    handleSubmit,
    watch,
    reset,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<AccountInfoFormValues>({
    resolver: zodResolver(accountInfoSchema),
    defaultValues: {
      full_name: doctor.full_name,
      phone_number: doctor.phone_number ?? '',
      email: doctor.email,
      current_password: '',
    },
  });

  useEffect(() => {
    reset({
      full_name: doctor.full_name,
      phone_number: doctor.phone_number ?? '',
      email: doctor.email,
      current_password: '',
    });
  }, [doctor.full_name, doctor.phone_number, doctor.email, reset]);

  const watchedFullName = watch('full_name') ?? '';
  const watchedPhone = watch('phone_number') ?? '';
  const watchedEmail = watch('email') ?? '';

  const normalizedName = watchedFullName.trim();
  const normalizedPhone = watchedPhone.trim();
  const initialPhone = (doctor.phone_number ?? '').trim();
  const normalizedEmail = watchedEmail.trim().toLowerCase();
  const initialEmail = doctor.email.trim().toLowerCase();

  const nameChanged = normalizedName !== doctor.full_name;
  const phoneChanged = normalizedPhone !== initialPhone;
  const emailChanged = !doctor.is_google_linked && normalizedEmail !== initialEmail;
  const hasAnyChange = nameChanged || phoneChanged || emailChanged;

  const requiresCurrentPasswordForEmail =
    emailChanged && doctor.has_password && !doctor.is_google_linked;

  const onSubmit = async (values: AccountInfoFormValues) => {
    setFormError(null);

    if (!hasAnyChange) {
      return;
    }

    if (
      requiresCurrentPasswordForEmail &&
      (!values.current_password || values.current_password.length === 0)
    ) {
      setError('current_password', {
        type: 'manual',
        message: t.validation.currentPasswordRequiredForEmail,
      });
      return;
    }

    const payload: profileApi.UpdateProfilePayload = {};
    if (nameChanged) {
      payload.full_name = values.full_name.trim();
    }
    if (phoneChanged) {
      payload.phone_number = values.phone_number?.trim() || null;
    }
    if (emailChanged) {
      payload.email = values.email.trim().toLowerCase();
      if (requiresCurrentPasswordForEmail && values.current_password) {
        payload.current_password = values.current_password;
      }
    }

    try {
      const response = await profileApi.updateProfile(payload);
      onDoctorUpdated(response.data.doctor);
      reset({
        full_name: response.data.doctor.full_name,
        phone_number: response.data.doctor.phone_number ?? '',
        email: response.data.doctor.email,
        current_password: '',
      });
      showToast(t.profile.profileSavedToast, 'success');
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }
        if (error.status === 422 && error.code === 'validation_failed') {
          const mapped = applyServerValidationErrors(error, setError, [
            'full_name',
            'phone_number',
            'email',
            'current_password',
          ]);
          if (mapped) return;
        }
      }
      setFormError(getErrorMessage(error));
    }
  };

  return (
    <section
      aria-labelledby="profile-account-heading"
      className="rounded-xl border border-slate-200 bg-white p-5 shadow-2xs sm:p-6 dark:border-slate-800 dark:bg-slate-900"
    >
      <div className="mb-5 flex items-center gap-2.5">
        <UserCircle
          className="h-5 w-5 text-clinical-600 dark:text-clinical-400"
          aria-hidden="true"
        />
        <h2
          id="profile-account-heading"
          className="text-lg font-semibold text-slate-900 dark:text-slate-100"
        >
          {t.profile.accountSectionTitle}
        </h2>
      </div>

      {/* Read-only hospital identity metadata */}
      <dl className="mb-5 grid grid-cols-1 gap-3 rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm sm:grid-cols-3 dark:border-slate-800 dark:bg-slate-800/40">
        <div>
          <dt className="text-xs font-medium text-slate-500 dark:text-slate-400">
            {t.profile.hospitalIdLabel}
          </dt>
          <dd className="mt-1 flex flex-wrap items-center gap-2">
            <bdi
              dir="ltr"
              className="font-mono font-semibold text-slate-900 dark:text-slate-100"
            >
              {doctor.doctor_id}
            </bdi>
            {doctor.is_admin && (
              <span className="rounded-full bg-clinical-100 px-2 py-0.5 text-[11px] font-semibold text-clinical-800 dark:bg-clinical-900 dark:text-clinical-200">
                {t.nav.adminBadge}
              </span>
            )}
          </dd>
        </div>

        <div>
          <dt className="text-xs font-medium text-slate-500 dark:text-slate-400">
            {t.profile.approvedAtLabel}
          </dt>
          <dd className="mt-1 text-slate-800 dark:text-slate-200">
            {formatHospitalDateTime(doctor.approved_at)}
          </dd>
        </div>

        <div>
          <dt className="text-xs font-medium text-slate-500 dark:text-slate-400">
            {t.profile.lastLoginLabel}
          </dt>
          <dd className="mt-1 text-slate-800 dark:text-slate-200">
            {doctor.last_login_at
              ? formatHospitalDateTime(doctor.last_login_at)
              : t.profile.neverLoggedIn}
          </dd>
        </div>
      </dl>

      <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} className="mb-4" />
      {formError && (
        <Alert variant="error" className="mb-4">
          {formError}
        </Alert>
      )}

      <form onSubmit={handleSubmit(onSubmit)} className="space-y-4" noValidate>
        <FormField
          label={t.profile.fullNameLabel}
          autoComplete="name"
          required
          error={errors.full_name?.message}
          {...register('full_name')}
        />

        <FormField
          label={t.profile.phoneLabel}
          type="tel"
          dir="ltr"
          placeholder={t.profile.phonePlaceholder}
          autoComplete="tel"
          error={errors.phone_number?.message}
          {...register('phone_number')}
        />

        <div className="space-y-1.5">
          <FormField
            label={t.profile.emailLabel}
            type="email"
            dir="ltr"
            autoComplete="email"
            readOnly={doctor.is_google_linked}
            disabled={doctor.is_google_linked}
            required={!doctor.is_google_linked}
            hint={
              doctor.is_google_linked ? t.profile.emailLockedNote : undefined
            }
            error={errors.email?.message}
            {...register('email')}
          />
          {doctor.is_google_linked && (
            <p className="flex items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400">
              <Lock className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
              <span>{t.profile.emailLockedNote}</span>
            </p>
          )}
        </div>

        {requiresCurrentPasswordForEmail && (
          <div className="rounded-lg border border-clinical-200 bg-clinical-50/50 p-4 dark:border-clinical-800 dark:bg-clinical-950/30">
            <FormField
              label={t.profile.currentPasswordForEmailLabel}
              type="password"
              placeholder={t.profile.currentPasswordPlaceholder}
              autoComplete="current-password"
              allowPasswordToggle
              required
              error={errors.current_password?.message}
              {...register('current_password')}
            />
          </div>
        )}

        <div className="pt-1">
          <Button
            type="submit"
            isLoading={isSubmitting}
            loadingText={t.profile.savingProfile}
            disabled={!hasAnyChange || cooldown.isLocked}
          >
            {t.profile.saveProfile}
          </Button>
        </div>
      </form>
    </section>
  );
}

function ChangePasswordSection({ doctor }: { doctor: Doctor }) {
  const { t } = useI18n();
  const { showToast } = useToast();
  const [formError, setFormError] = useState<string | null>(null);
  const cooldown = useRateLimitCooldown();

  const {
    register,
    handleSubmit,
    reset,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<ChangePasswordFormValues>({
    resolver: zodResolver(changePasswordSchema),
    defaultValues: {
      current_password: '',
      password: '',
      password_confirmation: '',
    },
  });

  const onSubmit = async (values: ChangePasswordFormValues) => {
    setFormError(null);

    try {
      await profileApi.changePassword({
        current_password: values.current_password,
        password: values.password,
        password_confirmation: values.password_confirmation,
      });

      reset({
        current_password: '',
        password: '',
        password_confirmation: '',
      });
      showToast(t.profile.passwordChangedToast, 'success');
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }
        if (error.status === 422 && error.code === 'validation_failed') {
          const mapped = applyServerValidationErrors(error, setError, [
            'current_password',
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
    <section
      aria-labelledby="profile-password-heading"
      className="rounded-xl border border-slate-200 bg-white p-5 shadow-2xs sm:p-6 dark:border-slate-800 dark:bg-slate-900"
    >
      <div className="mb-2 flex items-center gap-2.5">
        <KeyRound
          className="h-5 w-5 text-clinical-600 dark:text-clinical-400"
          aria-hidden="true"
        />
        <h2
          id="profile-password-heading"
          className="text-lg font-semibold text-slate-900 dark:text-slate-100"
        >
          {t.profile.passwordSectionTitle}
        </h2>
      </div>

      {!doctor.has_password ? (
        <Alert variant="info" className="mt-3">
          {t.profile.googleOnlyPasswordNote}
        </Alert>
      ) : (
        <>
          <p className="mb-5 text-sm text-slate-600 dark:text-slate-400">
            {t.profile.passwordSectionSubtitle}
          </p>

          <RateLimitBanner
            secondsRemaining={cooldown.secondsRemaining}
            className="mb-4"
          />
          {formError && (
            <Alert variant="error" className="mb-4">
              {formError}
            </Alert>
          )}

          <form onSubmit={handleSubmit(onSubmit)} className="space-y-4" noValidate>
            <FormField
              label={t.profile.currentPasswordLabel}
              type="password"
              autoComplete="current-password"
              allowPasswordToggle
              required
              error={errors.current_password?.message}
              {...register('current_password')}
            />

            <FormField
              label={t.profile.newPasswordLabel}
              type="password"
              hint={t.auth.register.passwordHint}
              autoComplete="new-password"
              allowPasswordToggle
              required
              error={errors.password?.message}
              {...register('password')}
            />

            <FormField
              label={t.profile.confirmNewPasswordLabel}
              type="password"
              autoComplete="new-password"
              allowPasswordToggle
              required
              error={errors.password_confirmation?.message}
              {...register('password_confirmation')}
            />

            <div className="pt-1">
              <Button
                type="submit"
                isLoading={isSubmitting}
                loadingText={t.profile.updatingPassword}
                disabled={cooldown.isLocked}
              >
                {t.profile.updatePassword}
              </Button>
            </div>
          </form>
        </>
      )}
    </section>
  );
}

function LinkGoogleSection({
  doctor,
  onDoctorUpdated,
}: {
  doctor: Doctor;
  onDoctorUpdated: (next: Doctor) => void;
}) {
  const { t } = useI18n();
  const { showToast } = useToast();
  const [currentPassword, setCurrentPassword] = useState('');
  const [passwordError, setPasswordError] = useState<string | null>(null);
  const [linkError, setLinkError] = useState<string | null>(null);
  const [isLinking, setIsLinking] = useState(false);
  const cooldown = useRateLimitCooldown();

  if (!env.isGoogleAuthEnabled) {
    return null;
  }

  // Only show if already linked (status view) OR eligible to link (!is_google_linked && has_password)
  if (!doctor.is_google_linked && !doctor.has_password) {
    return null;
  }

  const handleGoogleCredential = async (idToken: string) => {
    setPasswordError(null);
    setLinkError(null);

    if (!currentPassword) {
      setPasswordError(t.validation.required);
      return;
    }

    setIsLinking(true);
    try {
      const response = await profileApi.linkGoogle({
        id_token: idToken,
        current_password: currentPassword,
      });
      setCurrentPassword('');
      onDoctorUpdated(response.data.doctor);
      showToast(t.profile.googleLinkedToast, 'success');
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }
        if (error.status === 422 && error.code === 'validation_failed') {
          const pwErr = error.fieldErrors.current_password?.[0];
          const tokenErr =
            error.fieldErrors.id_token?.[0] ?? error.fieldErrors.email?.[0];
          if (pwErr) {
            setPasswordError(pwErr);
            return;
          }
          if (tokenErr) {
            setLinkError(tokenErr);
            return;
          }
        }
      }
      setLinkError(getErrorMessage(error));
    } finally {
      setIsLinking(false);
    }
  };

  return (
    <section
      aria-labelledby="profile-google-heading"
      className="rounded-xl border border-slate-200 bg-white p-5 shadow-2xs sm:p-6 dark:border-slate-800 dark:bg-slate-900"
    >
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <div className="flex items-center gap-2.5">
          <Link2
            className="h-5 w-5 text-clinical-600 dark:text-clinical-400"
            aria-hidden="true"
          />
          <h2
            id="profile-google-heading"
            className="text-lg font-semibold text-slate-900 dark:text-slate-100"
          >
            {t.profile.googleSectionTitle}
          </h2>
        </div>

        {doctor.is_google_linked && (
          <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-900 dark:bg-emerald-950/70 dark:text-emerald-200">
            <CheckCircle2 className="h-3.5 w-3.5" aria-hidden="true" />
            <span>{t.profile.googleLinkedBadge}</span>
          </span>
        )}
      </div>

      {doctor.is_google_linked ? (
        <p className="text-sm text-slate-600 dark:text-slate-400">
          {t.profile.googleLinkedDescription}
        </p>
      ) : (
        <div className="space-y-4">
          <p className="text-sm text-slate-600 dark:text-slate-400">
            {t.profile.googleLinkDescription}
          </p>

          <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />
          {linkError && <Alert variant="error">{linkError}</Alert>}

          <FormField
            label={t.profile.googleLinkPasswordLabel}
            type="password"
            value={currentPassword}
            onChange={(e) => {
              setCurrentPassword(e.target.value);
              if (passwordError) setPasswordError(null);
            }}
            hint={t.profile.googleLinkPasswordHint}
            autoComplete="current-password"
            allowPasswordToggle
            required
            disabled={isLinking}
            error={passwordError ?? undefined}
          />

          {currentPassword.length > 0 ? (
            <div className="max-w-sm">
              <GoogleSignInButton
                mode="signin"
                disabled={isLinking || cooldown.isLocked}
                onCredential={(token) => void handleGoogleCredential(token)}
              />
              {isLinking && (
                <p className="mt-2 text-xs text-slate-500 dark:text-slate-400">
                  {t.profile.googleLinking}
                </p>
              )}
            </div>
          ) : (
            <p className="text-xs text-slate-500 dark:text-slate-400">
              {t.profile.googleLinkEnterPasswordPrompt}
            </p>
          )}
        </div>
      )}
    </section>
  );
}

function SessionsSection() {
  const { t } = useI18n();
  const { signOut, signOutAll } = useAuth();
  const [confirmLogoutAllOpen, setConfirmLogoutAllOpen] = useState(false);
  const [isLoggingOut, setIsLoggingOut] = useState(false);
  const [isLoggingOutAll, setIsLoggingOutAll] = useState(false);

  const handleLogout = async () => {
    setIsLoggingOut(true);
    try {
      await signOut();
    } finally {
      setIsLoggingOut(false);
    }
  };

  const handleLogoutAll = async () => {
    setIsLoggingOutAll(true);
    try {
      await signOutAll();
    } finally {
      setIsLoggingOutAll(false);
      setConfirmLogoutAllOpen(false);
    }
  };

  return (
    <section
      aria-labelledby="profile-sessions-heading"
      className="rounded-xl border border-slate-200 bg-white p-5 shadow-2xs sm:p-6 dark:border-slate-800 dark:bg-slate-900"
    >
      <div className="mb-2 flex items-center gap-2.5">
        <Shield
          className="h-5 w-5 text-clinical-600 dark:text-clinical-400"
          aria-hidden="true"
        />
        <h2
          id="profile-sessions-heading"
          className="text-lg font-semibold text-slate-900 dark:text-slate-100"
        >
          {t.profile.sessionsSectionTitle}
        </h2>
      </div>

      <p className="mb-5 text-sm text-slate-600 dark:text-slate-400">
        {t.profile.sessionsSectionSubtitle}
      </p>

      <div className="flex flex-wrap gap-3">
        <Button
          variant="secondary"
          onClick={() => void handleLogout()}
          isLoading={isLoggingOut}
          loadingText={t.profile.loggingOut}
          disabled={isLoggingOutAll}
          leftIcon={<LogOut className="h-4 w-4 rtl:rotate-180" aria-hidden="true" />}
        >
          {t.profile.logoutCurrent}
        </Button>

        <Button
          variant="danger"
          onClick={() => setConfirmLogoutAllOpen(true)}
          disabled={isLoggingOut || isLoggingOutAll}
          leftIcon={<Smartphone className="h-4 w-4" aria-hidden="true" />}
        >
          {t.profile.logoutAll}
        </Button>
      </div>

      <Modal
        open={confirmLogoutAllOpen}
        onClose={() => setConfirmLogoutAllOpen(false)}
        title={t.profile.logoutAllConfirmTitle}
        description={t.profile.logoutAllConfirmDescription}
        preventClose={isLoggingOutAll}
      >
        <div className="flex flex-wrap justify-end gap-3 pt-2">
          <Button
            variant="secondary"
            onClick={() => setConfirmLogoutAllOpen(false)}
            disabled={isLoggingOutAll}
          >
            {t.app.cancel}
          </Button>
          <Button
            variant="danger"
            onClick={() => void handleLogoutAll()}
            isLoading={isLoggingOutAll}
            loadingText={t.profile.loggingOut}
          >
            {t.profile.logoutAllConfirmAction}
          </Button>
        </div>
      </Modal>
    </section>
  );
}

export function ProfilePage() {
  const { t } = useI18n();
  const { doctor, setDoctor } = useAuth();

  if (!doctor) {
    return (
      <div className="space-y-4">
        <Skeleton className="h-8 w-48" />
        <Skeleton className="h-64 w-full rounded-xl" />
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div className="space-y-1">
        <h1 className="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
          {t.profile.title}
        </h1>
        <p className="text-sm text-slate-600 dark:text-slate-400">
          {t.profile.subtitle}
        </p>
      </div>

      <AccountInfoSection doctor={doctor} onDoctorUpdated={setDoctor} />
      <ChangePasswordSection doctor={doctor} />
      <LinkGoogleSection doctor={doctor} onDoctorUpdated={setDoctor} />
      <SessionsSection />
    </div>
  );
}
