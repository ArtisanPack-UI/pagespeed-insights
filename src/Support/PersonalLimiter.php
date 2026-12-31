<?php

/**
 * Per-person limits on what spends API quota.
 *
 * @package    ArtisanPack_UI
 * @subpackage PageSpeedInsights
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.0.1
 */

declare( strict_types=1 );

namespace ArtisanPackUI\PageSpeedInsights\Support;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;

/**
 * Counts what one person has asked for in the last hour.
 *
 * The job middleware caps how fast the application spends quota, not how much
 * of it one person can spend: 30 requests a minute is still 43,200 a day. This
 * is the other half. It is counted per person rather than per application so
 * that somebody who uses up their share does not stop everybody else.
 *
 * A signed-in user is counted by their id. Without one, which takes an
 * application that removed `auth` from the route middleware, the address the
 * request came from is counted instead.
 *
 * @package    ArtisanPack_UI
 * @subpackage PageSpeedInsights
 *
 * @since 1.0.1
 */
class PersonalLimiter
{
    /**
     * Starting a test by hand.
     *
     * @since 1.0.1
     *
     * @var string
     */
    public const ACTION_TEST = 'tests_per_user_per_hour';

    /**
     * Adding a URL to the monitored set.
     *
     * @since 1.0.1
     *
     * @var string
     */
    public const ACTION_ADD_URL = 'url_additions_per_user_per_hour';

    /**
     * The limits used when config carries no usable value.
     *
     * Read as fallbacks as well as shipped in the config file, because Laravel
     * merges package config one level deep: an application that published its
     * config before these keys existed has a `rate_limit` array without them.
     *
     * @since 1.0.1
     *
     * @var array<string, int>
     */
    public const DEFAULTS = [
        self::ACTION_TEST    => 20,
        self::ACTION_ADD_URL => 60,
    ];

    /**
     * The window the limits are measured over, in seconds.
     *
     * @since 1.0.1
     *
     * @var int
     */
    public const WINDOW_SECONDS = 3600;

    /**
     * The cache key prefix the counts are held under.
     *
     * @since 1.0.1
     *
     * @var string
     */
    public const KEY_PREFIX = 'artisanpack-ui:pagespeed-insights:';

    /**
     * Build the limiter.
     *
     * @since 1.0.1
     *
     * @param  RateLimiter  $limiter  The shared counter.
     * @param  AuthFactory  $auth  Says who is asking.
     * @param  Request  $request  Where they are asking from.
     * @param  ConfigRepository  $config  Reads the limits.
     */
    public function __construct(
        protected RateLimiter $limiter,
        protected AuthFactory $auth,
        protected Request $request,
        protected ConfigRepository $config,
    ) {
    }

    /**
     * Count one use of an action against the person making the request.
     *
     * Counted first and compared afterwards, rather than checked and then
     * counted, so that requests arriving at the same moment cannot all pass a
     * check that none of them has been counted in yet.
     *
     * @since 1.0.1
     *
     * @param  string  $action  One of the ACTION_* constants.
     *
     * @return int|null Null when the action may go ahead, or the seconds until it may.
     */
    public function spend( string $action ): ?int
    {
        $limit = $this->limit( $action );

        if ( $limit <= 0 ) {
            return null;
        }

        $key = self::KEY_PREFIX . $action . ':' . $this->person();

        if ( $this->limiter->hit( $key, self::WINDOW_SECONDS ) <= $limit ) {
            return null;
        }

        return max( 1, $this->limiter->availableIn( $key ) );
    }

    /**
     * The configured limit for an action.
     *
     * @since 1.0.1
     *
     * @param  string  $action  One of the ACTION_* constants.
     *
     * @return int Uses allowed an hour; zero or less means no limit.
     */
    public function limit( string $action ): int
    {
        $fallback   = self::DEFAULTS[ $action ] ?? 0;
        $configured = $this->config->get( 'pagespeed-insights.rate_limit.' . $action, $fallback );

        return is_numeric( $configured ) ? (int) $configured : $fallback;
    }

    /**
     * The person making the request, as a cache key.
     *
     * The class is part of it because two guards can hand out the same id to
     * two different people.
     *
     * @since 1.0.1
     *
     * @return string The hashed identity.
     */
    protected function person(): string
    {
        $user = $this->auth->guard()->user();

        return sha1( null === $user
            ? 'ip|' . $this->request->ip()
            : $user::class . '|' . $user->getAuthIdentifier() );
    }
}
