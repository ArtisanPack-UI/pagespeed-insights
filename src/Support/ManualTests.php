<?php

/**
 * Starts the tests people ask for.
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

use ArtisanPackUI\PageSpeedInsights\Exceptions\TooManyTestsException;
use ArtisanPackUI\PageSpeedInsights\Http\Support\TestTicketStore;
use ArtisanPackUI\PageSpeedInsights\Jobs\RunPageSpeedTest;
use Throwable;

/**
 * The one way a person starts a run, over HTTP or from the score card.
 *
 * Every run spends quota that belongs to the whole application, so two things
 * are settled before a job is queued: whether the same test is already waiting,
 * and whether this person has any of their hourly share left. They are asked in
 * that order because joining a test that is already waiting costs nothing.
 *
 * Scheduled runs and the console do not come through here. Nobody's button
 * press decides how many of those there are.
 *
 * @package    ArtisanPack_UI
 * @subpackage PageSpeedInsights
 *
 * @since 1.0.1
 */
class ManualTests
{
    /**
     * Build the service.
     *
     * @since 1.0.1
     *
     * @param  TestTicketStore  $tickets  Issues the id a run is polled with.
     * @param  PersonalLimiter  $limiter  Counts what each person has started.
     */
    public function __construct(
        protected TestTicketStore $tickets,
        protected PersonalLimiter $limiter,
    ) {
    }

    /**
     * Queue a run, or join the one already waiting for the same test.
     *
     * @since 1.0.1
     *
     * @param  string  $url  The canonical URL to test.
     * @param  string  $strategy  The form factor to test.
     *
     * @throws TooManyTestsException When this person has used their hourly share.
     * @throws Throwable When the queue would not take the job.
     *
     * @return string The ticket id to poll the run with.
     */
    public function start( string $url, string $strategy ): string
    {
        $waiting = $this->tickets->waiting( $url, $strategy );

        if ( null !== $waiting ) {
            return $waiting;
        }

        // Settled before the test is marked as waiting, so that nobody can join
        // a run that is about to be refused.
        $retryAfter = $this->limiter->spend( PersonalLimiter::ACTION_TEST );

        if ( null !== $retryAfter ) {
            throw new TooManyTestsException( $retryAfter );
        }

        // The ticket is opened before the job is dispatched so that its record
        // of the newest existing result cannot miss a run that finished between
        // the two — a synchronous queue driver stores the row inside
        // `dispatch()`, and a ticket opened afterwards would treat that row as
        // pre-existing history and wait for a second one that never comes.
        [ 'id' => $id, 'joined' => $joined ] = $this->tickets->openOrJoin( $url, $strategy );

        if ( $joined ) {
            // Somebody else queued the same test since the first look.
            return $id;
        }

        try {
            RunPageSpeedTest::dispatch( $url, $strategy );
        } catch ( Throwable $exception ) {
            // The share is not handed back. A synchronous queue runs the test
            // inside `dispatch()`, so an exception here does not mean that
            // Google was never asked.
            $this->tickets->release( $id );

            throw $exception;
        }

        return $id;
    }
}
