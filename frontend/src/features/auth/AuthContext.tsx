import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
  type ReactNode,
} from 'react';
import { useNavigate } from 'react-router-dom';
import { useQueryClient } from '@tanstack/react-query';
import * as authApi from '@/api/auth';
import { registerUnauthorizedHandler } from '@/api/client';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import { queryKeys } from '@/api/queryKeys';
import type { Doctor } from '@/api/types';
import { useIdleLock } from '@/hooks/useIdleLock';
import {
  clearAuthToken,
  getAuthToken,
  setAuthToken,
  setSessionNotice,
  type SessionNoticeType,
} from '@/lib/session';

export interface AuthContextValue {
  doctor: Doctor | null;
  isAuthenticated: boolean;
  isBootstrapping: boolean;
  bootstrapError: string | null;
  retryBootstrap: () => void;
  establishSession: (token: string, doctor: Doctor) => void;
  setDoctor: (doctor: Doctor) => void;
  refreshDoctor: () => Promise<Doctor | null>;
  signOut: () => Promise<void>;
  signOutAll: () => Promise<void>;
}

const AuthContext = createContext<AuthContextValue | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient();
  const navigate = useNavigate();

  const [doctor, setDoctorState] = useState<Doctor | null>(null);
  const [isBootstrapping, setIsBootstrapping] = useState<boolean>(() => Boolean(getAuthToken()));
  const [bootstrapError, setBootstrapError] = useState<string | null>(null);
  const [bootstrapAttempt, setBootstrapAttempt] = useState(0);

  const isHandlingUnauthorizedRef = useRef(false);

  const clearLocalSession = useCallback(
    (notice?: SessionNoticeType, redirectTo: string = '/login') => {
      clearAuthToken();
      queryClient.clear();
      setDoctorState(null);
      setBootstrapError(null);
      if (notice) {
        setSessionNotice(notice);
      }
      navigate(redirectTo, { replace: true });
    },
    [navigate, queryClient],
  );

  const handleUnauthorized = useCallback(() => {
    if (isHandlingUnauthorizedRef.current) {
      return;
    }
    isHandlingUnauthorizedRef.current = true;
    clearLocalSession('session_expired', '/login');
    window.setTimeout(() => {
      isHandlingUnauthorizedRef.current = false;
    }, 0);
  }, [clearLocalSession]);

  useEffect(() => {
    registerUnauthorizedHandler(handleUnauthorized);
    return () => {
      registerUnauthorizedHandler(null);
    };
  }, [handleUnauthorized]);

  const handleIdleLock = useCallback(() => {
    if (!getAuthToken()) {
      return;
    }
    // Best-effort server token revocation before clearing sessionStorage.
    // apiRequest reads the Bearer token synchronously before yielding to fetch.
    void authApi.logout().catch(() => {
      // Always proceed with local lock even if offline.
    });
    clearLocalSession('idle_locked', '/login');
  }, [clearLocalSession]);

  useIdleLock(Boolean(doctor), handleIdleLock);

  const clearLocalSessionRef = useRef(clearLocalSession);
  clearLocalSessionRef.current = clearLocalSession;

  useEffect(() => {
    const token = getAuthToken();
    if (!token) {
      setIsBootstrapping(false);
      setBootstrapError(null);
      return;
    }

    let cancelled = false;
    setIsBootstrapping(true);
    setBootstrapError(null);

    authApi
      .getMe()
      .then((res) => {
        if (cancelled) return;
        setDoctorState(res.data.doctor);
        queryClient.setQueryData(queryKeys.auth.me(), res.data.doctor);
        setIsBootstrapping(false);
      })
      .catch((error: unknown) => {
        if (cancelled) return;
        if (error instanceof DOMException && error.name === 'AbortError') return;

        if (isApiClientError(error)) {
          if (error.status === 401 && error.code === 'unauthenticated') {
            setIsBootstrapping(false);
            return;
          }
          if (error.status === 403 && error.code === 'account_pending_approval') {
            clearLocalSessionRef.current(undefined, '/pending-approval');
            setIsBootstrapping(false);
            return;
          }
        }

        setBootstrapError(getErrorMessage(error));
        setIsBootstrapping(false);
      });

    return () => {
      cancelled = true;
    };
  }, [bootstrapAttempt, queryClient]);

  const retryBootstrap = useCallback(() => {
    setBootstrapAttempt((prev) => prev + 1);
  }, []);

  const establishSession = useCallback(
    (token: string, nextDoctor: Doctor) => {
      setAuthToken(token);
      setDoctorState(nextDoctor);
      setBootstrapError(null);
      setIsBootstrapping(false);
      queryClient.setQueryData(queryKeys.auth.me(), nextDoctor);
    },
    [queryClient],
  );

  const setDoctor = useCallback(
    (nextDoctor: Doctor) => {
      setDoctorState(nextDoctor);
      queryClient.setQueryData(queryKeys.auth.me(), nextDoctor);
    },
    [queryClient],
  );

  const refreshDoctor = useCallback(async (): Promise<Doctor | null> => {
    const res = await authApi.getMe();
    setDoctorState(res.data.doctor);
    queryClient.setQueryData(queryKeys.auth.me(), res.data.doctor);
    return res.data.doctor;
  }, [queryClient]);

  const signOut = useCallback(async () => {
    try {
      await authApi.logout();
    } catch {
      // Even if network/token fails, always clear local session
    } finally {
      clearLocalSession('signed_out', '/login');
    }
  }, [clearLocalSession]);

  const signOutAll = useCallback(async () => {
    let revokedOnServer = false;
    try {
      await authApi.logoutAll();
      revokedOnServer = true;
    } catch {
      // Even if network/token fails, always clear local session and warn the user.
    } finally {
      clearLocalSession(
        revokedOnServer ? 'signed_out_all' : 'signed_out_all_local_only',
        '/login',
      );
    }
  }, [clearLocalSession]);

  const value = useMemo<AuthContextValue>(
    () => ({
      doctor,
      isAuthenticated: Boolean(doctor),
      isBootstrapping,
      bootstrapError,
      retryBootstrap,
      establishSession,
      setDoctor,
      refreshDoctor,
      signOut,
      signOutAll,
    }),
    [
      doctor,
      isBootstrapping,
      bootstrapError,
      retryBootstrap,
      establishSession,
      setDoctor,
      refreshDoctor,
      signOut,
      signOutAll,
    ],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthContextValue {
  const ctx = useContext(AuthContext);
  if (!ctx) {
    throw new Error('useAuth must be used within AuthProvider');
  }
  return ctx;
}
