<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ClinicalUpdate;
use Illuminate\Http\Request;

/**
 * Evaluates client capability headers for reading observation-only clinical updates
 * (`content = null`) without fabricating clinical text or silently omitting observations.
 */
final class ClientCapabilities
{
    public const OBSERVATION_ONLY_UPDATES = 'observation-only-updates';

    public static function supportsObservationOnlyUpdates(Request $request): bool
    {
        $raw = $request->header('X-Client-Capabilities');
        if (! is_string($raw) || trim($raw) === '') {
            return false;
        }

        $tokens = array_map(
            static fn (string $token): string => strtolower(trim($token)),
            explode(',', $raw)
        );

        return in_array(self::OBSERVATION_ONLY_UPDATES, $tokens, true);
    }

    public static function declaresLegacyTextOnlyClient(Request $request): bool
    {
        $schemaVersion = $request->header('X-Client-Schema-Version');
        if (is_string($schemaVersion) && trim($schemaVersion) === '1') {
            return true;
        }

        $raw = $request->header('X-Client-Capabilities');
        if (is_string($raw) && trim($raw) !== '') {
            $tokens = array_map(
                static fn (string $token): string => strtolower(trim($token)),
                explode(',', $raw)
            );
            if (in_array('text-only', $tokens, true)) {
                return true;
            }
        }

        return false;
    }

    public static function mustBlockObservationOnlyRead(Request $request): bool
    {
        if (self::supportsObservationOnlyUpdates($request)) {
            return false;
        }

        if (self::declaresLegacyTextOnlyClient($request)) {
            return true;
        }

        return (bool) config('hospital.enforce_observation_only_client_capability', false);
    }

    /**
     * @param  iterable<int, ClinicalUpdate>  $updates
     */
    public static function containsObservationOnlyUpdate(iterable $updates): bool
    {
        foreach ($updates as $update) {
            if ($update->content === null) {
                return true;
            }

            if ($update->relationLoaded('corrections')) {
                foreach ($update->corrections as $correction) {
                    if ($correction->content === null) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
