# Changelog

All notable changes to `reviews-for-laravel` are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 2.0.1 - 2026-12-16

### Fixed

- Force-deleting a review also deletes its trashed photos (rows and files); clearing the bucket
  had skipped them.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.

## 1.2.0 - 2026-10-18

### Added

- `ReviewAuthorResource` and `ReviewableResource`: `ReviewResource` renders a review's `author` and
  `reviewable` through them. Each wraps the related model and renders `{id, type}` by default.
- Config keys `reviews.resources.author` and `reviews.resources.reviewable` (defaults: the two classes
  above). Swap either for your own `JsonResource` subclass to add a name, an avatar or a title. A blank
  value takes the default. Anything that is not a concrete `JsonResource` subclass throws
  `InvalidConfigurationException` naming the key.
- `ReviewResource::authorOf($review, $request)` / `reviewableOf($review, $request)` return those two
  rendered references. The published `reviews-resources` stubs use them.

### Changed

- `author.type` and `reviewable.type` in `ReviewResource` (and the published stub) are now the related
  model's class basename (`User`), never its class name (`App\Models\User`). That holds with or without a
  morph map. To change the shape, swap the resource through `reviews.resources.*`.
- `author` / `reviewable` are built from the related models: a related row that no longer exists renders
  `null`. Both keys are always present.
- `ReviewCollection` loads the authors and subjects of its reviews, and of their already-loaded responses,
  in one query per morph type. A single `ReviewResource` does the same for its loaded responses. When you
  render reviews yourself (`new ReviewResource($review)`, `ReviewResource::collection()`), eager-load
  `author` and `reviewable` to avoid a query per review.
- Maintenance: dev: testing `^1.6`.
- Maintenance: CI runs the PostgreSQL and MySQL test legs on tmpfs.

## 1.1.1 - 2026-10-11

### Changed

- Maintenance: requires the latest roundly packages — package-toolkit `^1.3.0`, enums `^1.1.0`, media-library `^1.1.2`; dev: testing `^1.2.1`.

## 1.1.0 - 2026-10-06

### Added

- A publish-only migration, `cascade_review_responses_on_delete`, switches `parent_id` on the configured
  reviews table to cascade on delete, so a review deleted in the database (bypassing Eloquent) takes its
  owner responses with it. It works on installs that already ran `create_reviews_table` (MySQL, PostgreSQL
  and SQLite, rows kept). Upgrading: `php artisan vendor:publish --tag="reviews-migrations"`, then
  `php artisan migrate`.

### Changed

- `Reviews::update()` fires `ReviewVerified` (with the new state) when the update really changes the
  `verified` flag, like `verify()` / `unverify()`; `Reviews::fake()` records it as verified / unverified.
- Force-deleting a review purges its photos whatever `reviews.photos.enabled` says, so photos stored while
  the feature was on no longer outlive their review once it is switched off.
- `recountReviews()` writes only the two cached counter columns, like the vote tallies: it no longer
  bumps the reviewable's `updated_at` or saves its other unsaved changes.
- Requires `roundly-consulting/media-library-for-laravel` `^1.1.1`.

### Fixed

- Force-deleting a review force-deletes its owner responses (live and soft-deleted) through Eloquent,
  instead of leaving them behind as top-level approved reviews that counted towards the subject.
- The cached `reviews_count` / `reviews_avg` no longer lose a concurrent approved review: the recount
  runs in a transaction under the subject's row lock and counts with locking reads, and inside a
  transaction the subject is locked before the review row is written.
- Inside a host transaction under REPEATABLE READ (MySQL's default), the `one_per_author` re-check and
  the helpful / unhelpful tallies no longer miss a review or vote committed meanwhile: both are locking
  reads now.
- `WordListModerator` matches banned entries that contain a space or punctuation (`rip off`, `f*ck`) as
  consecutive words; an entry with no word in it is ignored.
- Creating a review with a `reviews.model` on its own connection runs the write and its photos in a
  transaction on that connection (media-library's nested inside), so a refused photo no longer leaves the
  review behind.
- A review with no rating needs content that is more than whitespace, on create and after an update.
- A freshly created review or response carries its column defaults in memory (pending, unverified, zero
  tallies): `ReviewResource` no longer returns `null` tallies, and `unverify()` on a fresh response no
  longer fires `ReviewVerified` (or throws under `Reviews::fake()`).
- `Reviews::for($subject)->summary()`, `photoCount()` and `reviewsWithPhotos()` no longer fail on a
  subject with more approved reviews than the database allows placeholders (32 766 on SQLite, 65 535 on
  PostgreSQL and MySQL).
- The review and vote factories build the configured `reviews.model` / `reviews.vote_model`, and a
  factory vote's parent review lands in the table the votes foreign key points at.
- The `create_reviews_table` migration creates the configured `reviews.model` table, with `parent_id`
  referencing that same table, and leaves a table that already exists alone. Hosts that already ran it
  keep their copy.
- A refused later photo no longer leaves the earlier photos' files (originals and variants) on disk:
  media-library 1.1.1 deletes the files an add wrote when the create transaction rolls back.

## 1.0.3 - 2026-10-05

### Changed

- Documentation: the README hero image uses an absolute URL, so it also renders on Packagist and other sites.

### Fixed

- The `messages.photos.too_many` plural line also covers a count of 0, so it never renders with a leading space.

## 1.0.2 - 2026-10-04

### Fixed

- The `InvalidReviewException::tooManyPhotos()` and `photosDisabled()` messages are now translated
  (`reviews::messages.photos.*`, English and Slovak), and the photo limit uses proper plural forms
  instead of "photo(s)".

## 1.0.1 - 2026-10-04

### Changed

- Maintenance: `composer.json` `homepage` and `support.docs` now point to the documentation site.

### Fixed

- Slovak (`sk`) translations now ship alongside English for every language file.

## 1.0.0 - 2026-10-03

Initial public release.

### Added

- Polymorphic reviews: any model can review any other, via the `CanReview` and `HasReviews` traits.
- A fluent `Reviews` facade (`Reviews::for($product)->by($user)->rating(5)->content(...)->create()`)
  with star ratings in a configurable range, backed by an injectable `ReviewsManager` and one
  action per operation — facade, dependency injection and the raw action run the same code.
- `Reviews::for($subject)` scope: `by()`, `summary()`, `average()`, `count()`, `distribution()`,
  `photoCount()`, `reviewsWithPhotos()` and a listing `query()`; `Reviews::query()` for a
  swap-aware moderation queue; `Reviews::create(CreateReviewData)`.
- Review photos on `media-library-for-laravel`: `withPhoto()` / `withPhotos()` on the builder,
  responsive variants, a per-review limit and signed URLs for private photos.
- A moderation lifecycle (`Pending`, `Approved`, `Rejected`) with `Reviews::approve()` /
  `reject()` and optional re-moderation after edits.
- Pluggable auto-moderation through the `ReviewModerator` contract, with a bundled
  `WordListModerator`.
- Rating aggregates: `averageRating()`, `ratingDistribution()` and a `RatingSummary` DTO, plus
  optional cached counters with `MaintainsReviewAggregates` and `reviews:recount`.
- Verified-review flags with `Reviews::verify()` / `unverify()` (the `MarkReviewVerified`
  action and a `ReviewVerified` event), helpful / unhelpful votes (`Reviews::vote()`, `CanVoteOnReviews`) and
  owner responses (`Reviews::respond()`).
- Query scopes such as `approved()`, `minRating()`, `verified()`, `authoredBy()` and
  `mostHelpful()`.
- Events for every action: created, approved, rejected, updated, deleted, responded, voted,
  vote removed and verified.
- A publishable `ReviewResource`, a `Macroable` manager for custom verbs, and `Reviews::fake()`:
  a recording `ReviewsFake` that sees every mutation (including `$review->respond()`,
  `markVerified()` and the voting / reviewable traits) with an `assert*` / `assertNothing*` pair
  for create, approve, reject, update, delete, respond, vote, vote removal, verify and unverify.
