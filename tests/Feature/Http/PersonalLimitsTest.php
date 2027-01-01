<?php

declare( strict_types=1 );

use ArtisanPackUI\PageSpeedInsights\Http\Controllers\MonitoredUrlController;
use ArtisanPackUI\PageSpeedInsights\Http\Controllers\QueueTestController;
use ArtisanPackUI\PageSpeedInsights\Http\Support\TestTicketStore;
use ArtisanPackUI\PageSpeedInsights\Jobs\RunPageSpeedTest;
use ArtisanPackUI\PageSpeedInsights\Livewire\ScoreCard;
use ArtisanPackUI\PageSpeedInsights\Livewire\UrlManager;
use ArtisanPackUI\PageSpeedInsights\Models\PageSpeedResult;
use ArtisanPackUI\PageSpeedInsights\Models\PageSpeedUrl;
use ArtisanPackUI\PageSpeedInsights\Support\ManualTests;
use ArtisanPackUI\PageSpeedInsights\Support\PersonalLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\HttpUser;

uses( RefreshDatabase::class );

beforeEach( function (): void {
    config()->set( 'app.url', 'https://example.com' );
    config()->set( 'pagespeed-insights.driver', 'config' );
    config()->set( 'pagespeed-insights.api_key', 'test-key' );

    Queue::fake();

    $this->actingAs( new HttpUser() );

    $this->startTest = fn ( string $path = '/page', string $strategy = 'mobile' ) => $this->postJson(
        '/pagespeed/test',
        [ 'url' => 'https://example.com' . $path, 'strategy' => $strategy ],
    );

    $this->addUrl = fn ( string $path ) => $this->postJson(
        '/pagespeed/urls',
        [ 'url' => 'https://example.com' . $path ],
    );
} );

/*
|--------------------------------------------------------------------------
| A test that is already waiting
|--------------------------------------------------------------------------
*/

it( 'queues one job however often the same test is asked for', function (): void {
    $ids = [];

    for ( $i = 0; $i < 50; $i++ ) {
        $ids[] = ( $this->startTest )()->assertAccepted()->json( 'id' );
    }

    expect( array_unique( $ids ) )->toHaveCount( 1 );

    Queue::assertPushed( RunPageSpeedTest::class, 1 );

    $this->getJson( '/pagespeed/results/' . $ids[ 0 ] )
        ->assertOk()
        ->assertJsonPath( 'status', TestTicketStore::STATUS_QUEUED );
} );

it( 'lets another person join the test that is waiting', function (): void {
    $first = ( $this->startTest )()->json( 'id' );

    $this->actingAs( new HttpUser( 2 ) );

    ( $this->startTest )()->assertAccepted()->assertJsonPath( 'id', $first );

    Queue::assertPushed( RunPageSpeedTest::class, 1 );
} );

it( 'treats the two form factors as two tests', function (): void {
    ( $this->startTest )( '/page', 'mobile' )->assertAccepted();
    ( $this->startTest )( '/page', 'desktop' )->assertAccepted();

    Queue::assertPushed( RunPageSpeedTest::class, 2 );
} );

it( 'queues a new test once the waiting one has reported back', function ( bool $failed ): void {
    $first = ( $this->startTest )()->json( 'id' );

    if ( $failed ) {
        PageSpeedResult::fromFailure( 'https://example.com/page', 'mobile', 'It broke.' )->save();
    } else {
        PageSpeedResult::factory()->create( [ 'url' => 'https://example.com/page', 'strategy' => 'mobile' ] );
    }

    expect( ( $this->startTest )()->assertAccepted()->json( 'id' ) )->not->toBe( $first );

    Queue::assertPushed( RunPageSpeedTest::class, 2 );
} )->with( [ 'with scores' => false, 'with a failure' => true ] );

it( 'queues a new test once the waiting one has timed out', function (): void {
    ( $this->startTest )();

    $this->travel( TestTicketStore::TIMEOUT_SECONDS + 1 )->seconds();

    ( $this->startTest )()->assertAccepted();

    Queue::assertPushed( RunPageSpeedTest::class, 2 );
} );

it( 'does not leave a test waiting that the queue would not take', function (): void {
    Queue::shouldReceive( 'connection' )->twice()->andThrow( new RuntimeException( 'No queue.' ) );

    ( $this->startTest )()->assertStatus( 503 );
    ( $this->startTest )()->assertStatus( 503 );
} );

it( 'never marks a test as waiting before the limit has been settled', function (): void {
    // Anybody could join it in between, and be handed the id of a run that is
    // refused a moment later.
    $tickets = app( TestTicketStore::class );
    $limiter = Mockery::mock( PersonalLimiter::class );
    $seen    = 'not asked';

    $limiter->shouldReceive( 'spend' )->once()->andReturnUsing( function () use ( $tickets, &$seen ): int {
        $seen = $tickets->waiting( 'https://example.com/page', 'mobile' );

        throw new RuntimeException( 'The limiter cache is down.' );
    } );

    expect( fn () => ( new ManualTests( $tickets, $limiter ) )->start( 'https://example.com/page', 'mobile' ) )
        ->toThrow( RuntimeException::class )
        ->and( $seen )->toBeNull()
        ->and( $tickets->waiting( 'https://example.com/page', 'mobile' ) )->toBeNull();
} );

it( 'joins a test somebody else queued between the look and the claim', function (): void {
    $tickets = app( TestTicketStore::class );
    $limiter = Mockery::mock( PersonalLimiter::class );
    $other   = null;

    $limiter->shouldReceive( 'spend' )->once()->andReturnUsing( function () use ( $tickets, &$other ): ?int {
        $other = $tickets->openOrJoin( 'https://example.com/page', 'mobile' )[ 'id' ];

        return null;
    } );

    $id = ( new ManualTests( $tickets, $limiter ) )->start( 'https://example.com/page', 'mobile' );

    expect( $id )->toBe( $other );

    Queue::assertNothingPushed();
} );

it( 'keeps the ticket of a run the queue refused for anybody who joined it', function (): void {
    $tickets = app( TestTicketStore::class );
    $id      = $tickets->openOrJoin( 'https://example.com/page', 'mobile' )[ 'id' ];

    $tickets->release( $id );

    expect( $tickets->waiting( 'https://example.com/page', 'mobile' ) )->toBeNull()
        ->and( $tickets->poll( $id ) )->not->toBeNull();
} );

/*
|--------------------------------------------------------------------------
| Tests per person
|--------------------------------------------------------------------------
*/

it( 'stops one person after their hourly share and says when they can go on', function (): void {
    for ( $i = 0; $i < 20; $i++ ) {
        ( $this->startTest )( "/?a={$i}" )->assertAccepted();
    }

    $this->travel( 10 )->minutes();

    $response = ( $this->startTest )( '/?a=20' )
        ->assertTooManyRequests()
        ->assertJsonPath( 'error', QueueTestController::ERROR_TOO_MANY_TESTS )
        ->assertHeader( 'Retry-After' );

    expect( (int) $response->headers->get( 'Retry-After' ) )->toBeGreaterThan( 2900 )->toBeLessThanOrEqual( 3000 )
        ->and( $response->json( 'message' ) )->toContain( 'Try again in 50 minutes' );

    Queue::assertPushed( RunPageSpeedTest::class, 20 );
} );

it( 'does not stop anybody else', function (): void {
    config()->set( 'pagespeed-insights.rate_limit.tests_per_user_per_hour', 1 );

    ( $this->startTest )( '/one' )->assertAccepted();
    ( $this->startTest )( '/two' )->assertTooManyRequests();

    $this->actingAs( new HttpUser( 2 ) );

    // The refused request must not have left "/two" marked as waiting.
    ( $this->startTest )( '/two' )->assertAccepted();

    Queue::assertPushed( RunPageSpeedTest::class, 2 );
} );

it( 'gives the share back after an hour, also to somebody who kept trying', function (): void {
    config()->set( 'pagespeed-insights.rate_limit.tests_per_user_per_hour', 1 );

    ( $this->startTest )( '/one' )->assertAccepted();

    $this->travel( 59 )->minutes();
    ( $this->startTest )( '/two' )->assertTooManyRequests();

    $this->travel( 2 )->minutes();
    ( $this->startTest )( '/two' )->assertAccepted();
} );

it( 'does not count joining a waiting test', function (): void {
    config()->set( 'pagespeed-insights.rate_limit.tests_per_user_per_hour', 2 );

    for ( $i = 0; $i < 10; $i++ ) {
        ( $this->startTest )( '/one' )->assertAccepted();
    }

    ( $this->startTest )( '/two' )->assertAccepted();
    ( $this->startTest )( '/one' )->assertAccepted();
    ( $this->startTest )( '/three' )->assertTooManyRequests();
} );

it( 'applies the default to a config file published before the limits existed', function (): void {
    config()->set( 'pagespeed-insights.rate_limit', [ 'per_minute' => 30 ] );

    for ( $i = 0; $i < 20; $i++ ) {
        ( $this->startTest )( "/{$i}" )->assertAccepted();
    }

    ( $this->startTest )( '/20' )->assertTooManyRequests();
} );

it( 'has no limit when it is set to 0', function (): void {
    config()->set( 'pagespeed-insights.rate_limit.tests_per_user_per_hour', 0 );

    for ( $i = 0; $i < 30; $i++ ) {
        ( $this->startTest )( "/{$i}" )->assertAccepted();
    }

    Queue::assertPushed( RunPageSpeedTest::class, 30 );
} );

/*
|--------------------------------------------------------------------------
| The score card shares both
|--------------------------------------------------------------------------
*/

it( 'joins a waiting test from a second score card', function (): void {
    ( $this->startTest )()->assertAccepted();

    foreach ( [ 1, 2 ] as $card ) {
        Livewire::test( ScoreCard::class, [ 'url' => 'https://example.com/page' ] )
            ->call( 'runTest' )
            ->assertSet( 'running', true )
            ->assertSet( 'actionMessage', null );
    }

    Queue::assertPushed( RunPageSpeedTest::class, 1 );
} );

it( 'counts the score card and the endpoint together', function (): void {
    config()->set( 'pagespeed-insights.rate_limit.tests_per_user_per_hour', 1 );

    ( $this->startTest )( '/one' )->assertAccepted();

    Livewire::test( ScoreCard::class, [ 'url' => 'https://example.com/two' ] )
        ->call( 'runTest' )
        ->assertSet( 'running', false )
        ->assertSee( 'The test could not be started' )
        ->assertSee( 'as many tests as one person can in an hour' );

    Queue::assertPushed( RunPageSpeedTest::class, 1 );
} );

/*
|--------------------------------------------------------------------------
| URLs per person
|--------------------------------------------------------------------------
*/

it( 'stops one person adding URLs after their hourly share', function (): void {
    for ( $i = 0; $i < 60; $i++ ) {
        ( $this->addUrl )( "/?a={$i}" )->assertCreated();
    }

    ( $this->addUrl )( '/?a=60' )
        ->assertTooManyRequests()
        ->assertJsonPath( 'error', MonitoredUrlController::ERROR_TOO_MANY_URLS )
        ->assertHeader( 'Retry-After' );

    expect( PageSpeedUrl::query()->count() )->toBe( 60 );
} );

it( 'does not count a URL that was refused for another reason', function (): void {
    config()->set( 'pagespeed-insights.rate_limit.url_additions_per_user_per_hour', 2 );

    ( $this->addUrl )( '/one' )->assertCreated();
    ( $this->addUrl )( '/one' )->assertStatus( 409 );
    ( $this->addUrl )( '/two' )->assertCreated();
    ( $this->addUrl )( '/three' )->assertTooManyRequests();
} );

it( 'counts the URL manager and the endpoint together', function (): void {
    config()->set( 'pagespeed-insights.rate_limit.url_additions_per_user_per_hour', 1 );

    ( $this->addUrl )( '/one' )->assertCreated();

    Livewire::test( UrlManager::class )
        ->set( 'newUrl', 'https://example.com/two' )
        ->call( 'add' )
        ->assertHasErrors( 'newUrl' )
        ->assertSee( 'as many URLs as one person can in an hour' );

    expect( PageSpeedUrl::query()->count() )->toBe( 1 );
} );
