<?php

namespace IanHobbs\CloudflareTools\Panel;

use Closure;
use IanHobbs\CloudflareTools\ApiException;
use IanHobbs\CloudflareTools\Options;
use Kirby\Cms\App;
use Kirby\Cms\User;
use Kirby\Exception\Exception;
use Kirby\Exception\InvalidArgumentException;
use Kirby\Exception\PermissionException;
use Throwable;

/**
 * Who may do what in the Cloudflare area, and how failures reach the Panel.
 *
 * The permissions are Kirby role permissions, set per role in its user
 * blueprint (site/blueprints/users/editor.yml):
 *
 *   permissions:
 *     access:
 *       cloudflare-tools: true          # see the area at all
 *     ianhobbs.cloudflare-tools:
 *       purge: true
 *       settings: false
 *
 * Admins may always do everything.
 */
final class Guard
{
    public const AREA = 'cloudflare-tools';

    /** Defaults for roles that don't say; registered as the plugin's permissions */
    public const PERMISSIONS = [
        'analytics' => true,
        'purge'     => true,
        'settings'  => false,
        'security'  => false,
        'dns'       => false,
    ];

    public static function can(string $action, User|null $user = null): bool
    {
        $user ??= App::instance()->user();

        if ($user === null || self::hasArea($user) === false) {
            return false;
        }

        return $user->role()->permissions()->for(Options::PREFIX, $action);
    }

    /**
     * Whether the user's role may open the Panel and this area. Kirby 6
     * removed `Panel::hasAccess($user, $area)`; its replacement,
     * `$kirby->panel()->access()->area()`, only checks the logged-in user,
     * so this reads the role's `access` permissions the same way for any
     * user. An area the role doesn't mention is allowed.
     */
    public static function hasArea(User $user): bool
    {
        $access = $user->role()->permissions()->toArray()['access'] ?? [];

        return ($access['panel'] ?? true) === true
            && ($access[self::AREA] ?? true) === true;
    }

    /** @return array<string, bool> every action for the current user */
    public static function all(User|null $user = null): array
    {
        $result = [];

        foreach (array_keys(self::PERMISSIONS) as $action) {
            $result[$action] = self::can($action, $user);
        }

        return $result;
    }

    /** Licence keys are for admins only, whatever the plugin permissions say */
    public static function requireAdmin(): void
    {
        if (App::instance()->user()?->isAdmin() !== true) {
            throw new PermissionException(message: 'Only admins can manage the Cloudflare Tools licence');
        }
    }

    public static function require(string $action): void
    {
        if (self::can($action) === false) {
            throw new PermissionException(message: 'Your role may not use Cloudflare › ' . $action);
        }
    }

    /**
     * Runs a Panel request: checks area access and the permission, then
     * turns plugin and Cloudflare errors into Kirby exceptions, whose
     * messages the Panel shows (it hides other exceptions' messages outside
     * debug mode).
     */
    public static function run(string|null $action, Closure $callback): mixed
    {
        // reads need no plugin permission, but always the area itself
        $user = App::instance()->user();

        if ($user === null || self::hasArea($user) === false) {
            throw new PermissionException(message: 'Your role may not use the Cloudflare area');
        }

        if ($action !== null) {
            self::require($action);
        }

        try {
            return $callback();
        } catch (Exception $e) {
            throw $e;
        } catch (ApiException $e) {
            // always 424 (Failed Dependency), whatever the remote service said:
            // - Cloudflare's 401 would make the Panel think the Kirby session
            //   had expired and log the user out
            // - a 502 or 504 from a site behind Cloudflare's proxy is replaced
            //   by Cloudflare's own HTML error page; the Panel then gives up on
            //   the request and opens its URL as a page (raw JSON, or "Invalid
            //   CSRF token" since Kirby 5.6.4) instead of showing this message
            throw new Exception(
                message: $e->getMessage(),
                httpCode: 424,
                previous: $e,
                translate: false
            );
        } catch (\InvalidArgumentException $e) {
            throw new InvalidArgumentException(message: $e->getMessage(), previous: $e, translate: false);
        } catch (Throwable $e) {
            throw new Exception(message: 'Cloudflare request failed: ' . $e->getMessage(), httpCode: 500, previous: $e, translate: false);
        }
    }
}
