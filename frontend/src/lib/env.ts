const rawApiBase = (import.meta.env.VITE_API_BASE_URL ?? '/api/v1').trim();
const rawTimezone = (import.meta.env.VITE_HOSPITAL_TIMEZONE ?? 'Africa/Cairo').trim();
const rawGoogleClientId = (import.meta.env.VITE_GOOGLE_CLIENT_ID ?? '').trim();

export const env = {
  apiBaseUrl: rawApiBase.endsWith('/') ? rawApiBase.slice(0, -1) : rawApiBase,
  hospitalTimezone: rawTimezone || 'Africa/Cairo',
  googleClientId: rawGoogleClientId,
  isGoogleAuthEnabled: rawGoogleClientId.length > 0,
} as const;
