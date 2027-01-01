<?php

/**
 * Personal test limit exception.
 *
 * @package    ArtisanPack_UI
 * @subpackage PageSpeedInsights
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.0.1
 */

declare( strict_types=1 );

namespace ArtisanPackUI\PageSpeedInsights\Exceptions;

use RuntimeException;

/**
 * One person has started as many tests as they may for now.
 *
 * Not a {@see QuotaExceededException}, which is Google refusing the whole
 * application. Nothing was sent to Google here, and everybody else can still
 * start tests.
 *
 * @package    ArtisanPack_UI
 * @subpackage PageSpeedInsights
 *
 * @since 1.0.1
 */
class TooManyTestsException extends RuntimeException
{
    /**
     * Build the exception.
     *
     * @since 1.0.1
     *
     * @param  int  $retryAfter  Seconds until another test may be started.
     */
    public function __construct( public readonly int $retryAfter )
    {
        $minutes = (int) ceil( $retryAfter / 60 );

        parent::__construct( trans_choice(
            'You have started as many tests as one person can in an hour. Try again in :count minute.|You have started as many tests as one person can in an hour. Try again in :count minutes.',
            $minutes,
            [ 'count' => $minutes ],
        ) );
    }
}
