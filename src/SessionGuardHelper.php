<?php

declare(strict_types=1);

namespace Olgun\PagePerformance;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Authenticates in-process measurement/parity requests against the configured
 * session guard (`page-performance.guard`, default `web`) and resets resolved
 * guards between requests so token-guard API routes never poison later pages.
 */
final readonly class SessionGuardHelper
{
    public static function guardName(): string
    {
        return config()->string('page-performance.guard', 'web');
    }

    public static function authenticate(Request $request, Authenticatable $actor): void
    {
        $guardName = self::guardName();
        $guard = Auth::guard($guardName);
        $guard->setUser($actor);

        $session = resolve(SessionManager::class)->driver();
        throw_unless(
            $session instanceof Session,
            RuntimeException::class,
            'The session driver is not a session, so an authenticated page cannot be measured.',
        );

        if (! method_exists($guard, 'getName') || ! is_string($sessionKey = $guard->getName()) || $sessionKey === '') {
            throw new RuntimeException(sprintf(
                'The configured guard [%s] is not a session guard. Set page-performance.guard to your session guard.',
                $guardName,
            ));
        }

        $session->setId(Str::random(40));
        $session->start();
        $session->put($sessionKey, $actor->getAuthIdentifier());
        $request->setLaravelSession($session);
    }

    public static function reset(?string $defaultGuard): void
    {
        if ($defaultGuard !== null) {
            Auth::shouldUse($defaultGuard);
        }

        Auth::forgetGuards();
    }

    public static function resolveActor(string $identifier): ?Authenticatable
    {
        $guard = self::guardName();
        $provider = Auth::createUserProvider(config()->string('auth.guards.'.$guard.'.provider', 'users'));

        $user = $provider?->retrieveByCredentials(['email' => $identifier]);

        if (! $user instanceof Authenticatable && ctype_digit($identifier)) {
            $user = $provider?->retrieveById($identifier);
        }

        return $user instanceof Authenticatable ? $user : null;
    }
}
