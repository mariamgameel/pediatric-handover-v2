import { useCallback, useEffect, useState } from 'react';

export function useRateLimitCooldown() {
  const [secondsRemaining, setSecondsRemaining] = useState(0);

  useEffect(() => {
    if (secondsRemaining <= 0) {
      return;
    }

    const timer = window.setInterval(() => {
      setSecondsRemaining((prev) => (prev <= 1 ? 0 : prev - 1));
    }, 1000);

    return () => {
      window.clearInterval(timer);
    };
  }, [secondsRemaining > 0]);

  const startCooldown = useCallback((seconds: number | null | undefined) => {
    if (seconds && seconds > 0) {
      setSecondsRemaining(Math.ceil(seconds));
    }
  }, []);

  const resetCooldown = useCallback(() => {
    setSecondsRemaining(0);
  }, []);

  return {
    secondsRemaining,
    isLocked: secondsRemaining > 0,
    startCooldown,
    resetCooldown,
  };
}
