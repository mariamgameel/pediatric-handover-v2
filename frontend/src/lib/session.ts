const TOKEN_STORAGE_KEY = 'pedi_handover_auth_token';
const SESSION_NOTICE_KEY = 'pedi_handover_session_notice';

export type SessionNoticeType =
  | 'session_expired'
  | 'idle_locked'
  | 'signed_out'
  | 'signed_out_all'
  | 'signed_out_all_local_only'
  | 'password_reset_success';

export function getAuthToken(): string | null {
  try {
    return window.sessionStorage.getItem(TOKEN_STORAGE_KEY);
  } catch {
    return null;
  }
}

export function setAuthToken(token: string): void {
  try {
    window.sessionStorage.setItem(TOKEN_STORAGE_KEY, token);
  } catch {
    // Ignore storage errors in restricted browsing contexts
  }
}

export function clearAuthToken(): void {
  try {
    window.sessionStorage.removeItem(TOKEN_STORAGE_KEY);
  } catch {
    // Ignore storage errors
  }
}

export function setSessionNotice(notice: SessionNoticeType): void {
  try {
    window.sessionStorage.setItem(SESSION_NOTICE_KEY, notice);
  } catch {
    // Ignore storage errors
  }
}

export function consumeSessionNotice(): SessionNoticeType | null {
  try {
    const notice = window.sessionStorage.getItem(SESSION_NOTICE_KEY) as SessionNoticeType | null;
    if (notice) {
      window.sessionStorage.removeItem(SESSION_NOTICE_KEY);
    }
    return notice;
  } catch {
    return null;
  }
}
