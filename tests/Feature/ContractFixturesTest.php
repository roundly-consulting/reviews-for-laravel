<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;
use RoundlyConsulting\Reviews\DataTransferObjects\UpdateReviewData;
use RoundlyConsulting\Reviews\Events\ReviewApproved;
use RoundlyConsulting\Reviews\Events\ReviewCreated;
use RoundlyConsulting\Reviews\Events\ReviewDeleted;
use RoundlyConsulting\Reviews\Events\ReviewRejected;
use RoundlyConsulting\Reviews\Events\ReviewResponded;
use RoundlyConsulting\Reviews\Events\ReviewUpdated;
use RoundlyConsulting\Reviews\Events\ReviewVerified;
use RoundlyConsulting\Reviews\Events\ReviewVoted;
use RoundlyConsulting\Reviews\Events\ReviewVoteRemoved;
use RoundlyConsulting\Reviews\Exceptions\InvalidRatingException;
use RoundlyConsulting\Reviews\Exceptions\InvalidReviewException;
use RoundlyConsulting\Reviews\Facades\Reviews;
use RoundlyConsulting\Reviews\Http\Resources\ReviewResource;
use RoundlyConsulting\Reviews\Models\Review;
use RoundlyConsulting\Reviews\Models\ReviewVote;
use RoundlyConsulting\Reviews\Moderation\WordListModerator;
use RoundlyConsulting\Reviews\Observers\ReviewAggregateObserver;
use RoundlyConsulting\Reviews\Tests\Catalog;
use RoundlyConsulting\Reviews\Tests\Member;
use RoundlyConsulting\Reviews\Tests\Voter;

/*
 * The contract fixtures the Rust twin (reviews-for-rust-laravel) copies byte-identical: the reviews
 * tables' SQLite schema, the rating aggregates (averages, distributions, cached columns), the
 * moderation word list, the translated messages, and the rows, events, JSON resource and orderings
 * of a fixed scenario. Ids are relative to the scenario's first review, vote, member, voter and
 * catalog. Run with REVIEWS_WRITE_CONTRACT=1 to rewrite them. Only bigint keys on SQLite produce them.
 */

function reviewsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('REVIEWS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function reviewsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/** The message of the exception `$call` throws. */
function reviewsContractError(Closure $call): string
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    throw new LogicException('Expected the call to throw.');
}

beforeEach(function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite' || KeyType::fromConfig('reviews.key_type') !== KeyType::BigInt) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['reviews', 'review_votes'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    reviewsContract('schema.sqlite.json', reviewsContractJson($tables));
});

it('matches the aggregates contract fixture', function (): void {
    Storage::fake('public');
    config()->set('reviews.cache_aggregates', true);
    Review::observe(ReviewAggregateObserver::class);

    // Each set is one catalog's approved, top-level ratings; null is a text-only review. A pending,
    // a rejected review and an owner response ride along on every catalog and never count.
    $sets = [
        'none' => [],
        'text_only' => [null],
        'one' => [5],
        'thirds' => [5, 4, 4],
        'half' => [1, 2],
        'mixed' => [1, 2, 2, 5, 5, 5, 4],
        'sevenths' => [1, 1, 1, 1, 1, 1, 2],
        'with_text' => [3, null, 4],
    ];

    $aggregates = [];

    foreach ($sets as $name => $ratings) {
        $catalog = Catalog::query()->create();
        $first = null;

        foreach ($ratings as $rating) {
            $review = Reviews::for($catalog)->by(Member::query()->create())->rating($rating)->content('Approved')->approved()->create();
            $first ??= $review;
        }

        Reviews::for($catalog)->by(Member::query()->create())->rating(1)->content('Pending')->create();
        $rejected = Reviews::for($catalog)->by(Member::query()->create())->rating(1)->content('Rejected')->create();
        Reviews::reject($rejected, 'Spam');

        if ($first !== null) {
            Reviews::respond($first, Member::query()->create(), 'Thanks');
        }

        $stored = (array) DB::table('catalogs')->where('id', $catalog->getKey())->first();

        $aggregates[$name] = [
            'ratings' => $ratings,
            'summary' => $catalog->ratingSummary()->toArray(),
            'reviews_count' => $stored['reviews_count'],
            'reviews_avg' => $stored['reviews_avg'],
        ];
    }

    // Photos count on approved, top-level reviews only: 2 + 1 on two approved reviews, 1 on a
    // pending one.
    $catalog = Catalog::query()->create();
    $photo = static fn (string $name): UploadedFile => UploadedFile::fake()->image($name, 40, 30);
    Reviews::for($catalog)->by(Member::query()->create())->rating(5)->withPhoto($photo('a.jpg'))->withPhoto($photo('b.jpg'))->approved()->create();
    Reviews::for($catalog)->by(Member::query()->create())->rating(3)->withPhoto($photo('c.jpg'))->approved()->create();
    Reviews::for($catalog)->by(Member::query()->create())->rating(4)->approved()->create();
    Reviews::for($catalog)->by(Member::query()->create())->rating(1)->withPhoto($photo('d.jpg'))->create();

    $aggregates['photos'] = [
        'ratings' => [5, 3, 4],
        'summary' => $catalog->ratingSummary()->toArray(),
    ];

    reviewsContract('aggregates.json', reviewsContractJson($aggregates));
});

it('matches the moderation and messages contract fixture', function (): void {
    $moderator = new WordListModerator(['rip off', 'f*ck', 'idiót', '***', 'Дурак', '  spam  ']);

    $texts = [
        ['title' => null, 'content' => 'What a rip off'],
        ['title' => null, 'content' => 'ripoff'],
        ['title' => null, 'content' => 'trip offer'],
        ['title' => 'F*CK', 'content' => 'this'],
        ['title' => null, 'content' => 'You IDIÓT!'],
        ['title' => null, 'content' => 'idiot'],
        ['title' => null, 'content' => "Ty id\u{0069}\u{0301}ot"],
        ['title' => null, 'content' => "You idio\u{0301}t"],
        ['title' => null, 'content' => 'Ты дурак'],
        ['title' => 'Spam', 'content' => null],
        ['title' => null, 'content' => 'spammer'],
        ['title' => null, 'content' => '***'],
        ['title' => null, 'content' => '   '],
        ['title' => 'Great', 'content' => 'Loved it'],
    ];

    $moderation = [];

    foreach ($texts as $text) {
        $review = new Review(['title' => $text['title'], 'content' => $text['content']]);
        $outcome = $moderator->moderate($review);
        $moderation[] = [
            'title' => $text['title'],
            'content' => $text['content'],
            'decision' => $outcome->decision->value,
            'reason' => $outcome->reason,
        ];
    }

    $messages = [];

    foreach (['en', 'sk'] as $locale) {
        App::setLocale($locale);

        $messages[$locale] = [
            'out_of_range' => InvalidRatingException::outOfRange(6, 1, 5)->getMessage(),
            'empty' => InvalidReviewException::empty()->getMessage(),
            'duplicate' => InvalidReviewException::duplicate()->getMessage(),
            'banned_word' => (string) trans('reviews::messages.review.banned_word'),
            'too_many_1' => InvalidReviewException::tooManyPhotos(1)->getMessage(),
            'too_many_3' => InvalidReviewException::tooManyPhotos(3)->getMessage(),
            'too_many_5' => InvalidReviewException::tooManyPhotos(5)->getMessage(),
            'photos_disabled' => InvalidReviewException::photosDisabled()->getMessage(),
        ];
    }

    App::setLocale('en');

    reviewsContract('moderation.json', reviewsContractJson(['moderation' => $moderation, 'messages' => $messages]));
});

it('matches the wire contract fixture', function (): void {
    CarbonImmutable::setTestNow('2026-01-02 03:04:05');
    config()->set('reviews.one_per_author', true);

    $events = [];
    $record = static function (string $name, array $fields) use (&$events): void {
        $events[] = ['event' => $name, ...$fields];
    };

    Event::listen(ReviewCreated::class, static fn (ReviewCreated $e) => $record('ReviewCreated', ['review' => $e->review->id, 'status' => $e->review->status->value]));
    Event::listen(ReviewApproved::class, static fn (ReviewApproved $e) => $record('ReviewApproved', ['review' => $e->review->id]));
    Event::listen(ReviewRejected::class, static fn (ReviewRejected $e) => $record('ReviewRejected', ['review' => $e->review->id, 'reason' => $e->reason]));
    Event::listen(ReviewUpdated::class, static fn (ReviewUpdated $e) => $record('ReviewUpdated', ['review' => $e->review->id, 'status' => $e->review->status->value]));
    Event::listen(ReviewVerified::class, static fn (ReviewVerified $e) => $record('ReviewVerified', ['review' => $e->review->id, 'verified' => $e->verified]));
    Event::listen(ReviewResponded::class, static fn (ReviewResponded $e) => $record('ReviewResponded', ['parent' => $e->parent->id, 'response' => $e->response->id]));
    Event::listen(ReviewVoted::class, static fn (ReviewVoted $e) => $record('ReviewVoted', ['review' => $e->review->id, 'vote' => $e->vote->id, 'helpful' => $e->vote->helpful]));
    Event::listen(ReviewVoteRemoved::class, static fn (ReviewVoteRemoved $e) => $record('ReviewVoteRemoved', ['review' => $e->review->id, 'voter' => $e->voter->getKey()]));
    Event::listen(ReviewDeleted::class, static fn (ReviewDeleted $e) => $record('ReviewDeleted', ['review' => $e->review->id]));

    $catalog = Catalog::query()->create();
    $alice = Member::query()->create();
    $bob = Member::query()->create();
    $carol = Member::query()->create();
    $owner = Member::query()->create();
    $voters = [Voter::query()->create(), Voter::query()->create(), Voter::query()->create()];

    $first = Reviews::for($catalog)->by($alice)->rating(4)->title('Solid')->content('Works well')->meta(['source' => 'web'])->create();
    CarbonImmutable::setTestNow('2026-01-02 03:05:05');
    $second = Reviews::for($catalog)->by($bob)->rating(2)->content('Meh')->approved()->verified()->create();
    CarbonImmutable::setTestNow('2026-01-02 03:06:05');
    $third = Reviews::for($catalog)->by($carol)->content('No stars, just words')->create();

    $errors = [
        'duplicate' => reviewsContractError(static fn () => Reviews::for($catalog)->by($alice)->rating(5)->create()),
        'out_of_range' => reviewsContractError(static fn () => Reviews::for($catalog)->by($owner)->rating(9)->create()),
        'empty' => reviewsContractError(static fn () => Reviews::for($catalog)->by($owner)->content('   ')->create()),
    ];

    CarbonImmutable::setTestNow('2026-01-02 04:00:00');
    Reviews::approve($first);
    Reviews::update($first, new UpdateReviewData(content: 'Works well, still'));
    Reviews::approve($first);
    Reviews::reject($third, 'Off topic');
    Reviews::approve($third);
    Reviews::verify($first);
    Reviews::verify($first);
    Reviews::unverify($second);
    Reviews::update($second, new UpdateReviewData(verified: true));

    CarbonImmutable::setTestNow('2026-01-02 05:00:00');
    $response = Reviews::respond($first, $owner, 'Thank you!', 'Owner');

    Reviews::vote($first, $voters[0]);
    Reviews::vote($first, $voters[1]);
    Reviews::vote($first, $voters[2], helpful: false);
    Reviews::vote($second, $voters[0], helpful: false);
    Reviews::vote($second, $voters[1], helpful: false);
    Reviews::vote($first, $voters[2]);
    Reviews::removeVote($first, $voters[1]);
    $removedNothing = Reviews::removeVote($first, $voters[1]);

    $doomed = Reviews::for($catalog)->by($owner)->rating(1)->content('Gone')->create();
    Reviews::delete($doomed);

    $base = [
        'review' => (int) $first->id,
        'vote' => (int) ReviewVote::query()->min('id'),
        'member' => (int) $alice->id,
        'voter' => (int) $voters[0]->id,
        'catalog' => (int) $catalog->id,
    ];

    $relative = static fn (?int $id, string $kind): ?int => $id === null ? null : $id - $base[$kind] + 1;

    $events = array_map(static function (array $event) use ($relative): array {
        foreach (['review', 'parent', 'response'] as $key) {
            if (array_key_exists($key, $event)) {
                $event[$key] = $relative($event[$key], 'review');
            }
        }

        if (array_key_exists('vote', $event)) {
            $event['vote'] = $relative($event['vote'], 'vote');
        }

        if (array_key_exists('voter', $event)) {
            $event['voter'] = $relative($event['voter'], 'voter');
        }

        return $event;
    }, $events);

    $reviews = Review::withTrashed()->orderBy('id')->get()->map(static fn (Review $review): array => [
        'id' => $relative($review->id, 'review'),
        'parent_id' => $relative($review->parent_id, 'review'),
        'reviewable' => $relative($review->reviewable_id, 'catalog'),
        'author' => $relative($review->author_id, 'member'),
        'rating' => $review->rating,
        'status' => $review->status->value,
        'verified' => $review->verified,
        'title' => $review->title,
        'content' => $review->content,
        'meta' => $review->meta?->all(),
        'helpful_count' => $review->helpful_count,
        'unhelpful_count' => $review->unhelpful_count,
        'approved_at' => $review->approved_at?->toIso8601String(),
        'created_at' => $review->created_at?->toIso8601String(),
        'updated_at' => $review->updated_at?->toIso8601String(),
        'deleted_at' => $review->deleted_at?->toIso8601String(),
    ])->all();

    $votes = ReviewVote::query()->orderBy('id')->get()->map(static fn (ReviewVote $vote): array => [
        'id' => $relative($vote->id, 'vote'),
        'review' => $relative($vote->review_id, 'review'),
        'voter' => $relative($vote->voter_id, 'voter'),
        'helpful' => $vote->helpful,
    ])->all();

    $relativeResource = static function (array $resource) use (&$relativeResource, $relative): array {
        $resource['id'] = $relative($resource['id'], 'review');
        $resource['parent_id'] = $relative($resource['parent_id'], 'review');
        $resource['author']['id'] = $relative($resource['author']['id'], 'member');
        $resource['reviewable']['id'] = $relative($resource['reviewable']['id'], 'catalog');

        if (array_key_exists('responses', $resource)) {
            $resource['responses'] = array_map($relativeResource, $resource['responses']);
        }

        return $resource;
    };

    $request = Request::create('/');
    $loaded = Review::query()->with('responses')->findOrFail($first->id);
    $resource = json_decode((string) json_encode((new ReviewResource($loaded))->resolve($request)), true);
    $plain = json_decode((string) json_encode((new ReviewResource(Review::query()->findOrFail($second->id)))->resolve($request)), true);

    $ids = static fn (Collection $reviews): array => $reviews
        ->map(static fn (Model $review): ?int => $relative((int) $review->getKey(), 'review'))->all();

    reviewsContract('wire.json', reviewsContractJson([
        'statuses' => ['pending', 'approved', 'rejected'],
        'errors' => $errors,
        'remove_vote_without_a_vote' => $removedNothing,
        'events' => $events,
        'reviews' => $reviews,
        'votes' => $votes,
        'resource' => $relativeResource($resource),
        'resource_without_responses' => $relativeResource($plain),
        'orderings' => [
            'latest_first' => $ids(Reviews::for($catalog)->query()->latestFirst()->orderBy('id')->get()),
            'most_helpful' => $ids(Reviews::for($catalog)->query()->mostHelpful()->orderBy('id')->get()),
            'approved' => $ids(Reviews::for($catalog)->query()->approved()->orderBy('id')->get()),
            'responses' => $ids(Reviews::query()->responses()->orderBy('id')->get()),
        ],
        'summary' => $catalog->ratingSummary()->toArray(),
    ]));

    CarbonImmutable::setTestNow();
});
