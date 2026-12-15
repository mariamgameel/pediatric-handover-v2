/**
 * Generates a unique Idempotency-Key matching backend rules:
 * 8–64 chars of [A-Za-z0-9_-].
 */
export function generateIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }

  const randomPart = Array.from({ length: 24 }, () =>
    Math.floor(Math.random() * 36).toString(36),
  ).join('');
  return `upd_${Date.now().toString(36)}_${randomPart}`;
}
